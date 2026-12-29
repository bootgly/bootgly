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
use function class_exists;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function microtime;
use function min;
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
use function str_repeat;
use function stream_socket_pair;
use function strlen;
use function substr;
use function unpack;
use function usleep;
use Closure;
use Fiber;
use Generator;

use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Io\Poll\Context;


return new Test(
   description: 'HTTP/2 parked $Sink never stalls siblings or replenishes stream window early; ping-pong, $Sink false, credit wakeup, outputLimit, buffered $idleTimeout and Control Flood work',
   test: function () {
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      foreach ($Loops as $Loop) {
         $loopName = $Loop === Poll::class ? 'Poll' : 'Select';

         // # 1. Must-hold: parked $Sink on full stream window + sibling buffered call on SAME h2 connection
         //      + server proves 0 stream WINDOW_UPDATEs arrived while parked + cancel leaves conn window whole
         $L1 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         socket_set_option($L1, SOL_SOCKET, SO_REUSEADDR, 1);
         socket_bind($L1, '127.0.0.1', 0);
         socket_listen($L1, 4);
         socket_getsockname($L1, $addr1, $port1);

         $Pipe1 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $pid1 = pcntl_fork();
         if ($pid1 === 0) {
            fclose($Pipe1[0]);
            $Peer = @socket_accept($L1);
            $parkStreamUpdates = 0;
            if ($Peer !== false) {
               socket_set_nonblock($Peer);
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
               $buf = '';
               $prefaceDone = false;
               $HPACK = new HPACK;
               $connWin = 65_535;
               $parkSid = 0;
               $parkWin = 65_535;
               $parkRemaining = 0;
               $fastQueue = [];
               $deadline = microtime(true) + 5.0;
               $sendOut = '';

               while (microtime(true) < $deadline) {
                  $r = [$Peer];
                  $w = $sendOut !== '' ? [$Peer] : null;
                  $e = null;
                  if (@socket_select($r, $w, $e, 0, 10000) > 0) {
                     if ($r !== []) {
                        $c = @socket_read($Peer, 65536);
                        if ($c === '' || $c === false) {
                           break;
                        }
                        $buf .= $c;
                     }
                     if ($w !== null && $w !== [] && $sendOut !== '') {
                        $n = @socket_write($Peer, $sendOut);
                        if ($n !== false && $n > 0) {
                           $sendOut = substr($sendOut, $n);
                        }
                     }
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
                        $sendOut .= Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0);
                     }
                     else if ($type === HTTP2::FRAME_WINDOW_UPDATE && strlen($payload) === 4) {
                        $inc = unpack('N', $payload)[1] & 0x7fffffff;
                        if ($sid === 0) {
                           $connWin += $inc;
                        }
                        else if ($sid === $parkSid) {
                           $parkStreamUpdates++;
                           $parkWin += $inc;
                        }
                     }
                     else if ($type === HTTP2::FRAME_RST_STREAM && $sid === $parkSid) {
                        $parkSid = 0;
                        $parkRemaining = 0;
                     }
                     else if ($type === HTTP2::FRAME_HEADERS) {
                        $fields = $HPACK->decode($payload, 65536) ?? [];
                        $path = '';
                        foreach ($fields as [$k, $v]) {
                           if ($k === ':path') {
                              $path = $v;
                           }
                        }
                        if ($path === '/parked') {
                           $parkSid = $sid;
                           $parkRemaining = 131_072; // 128 KiB (> 65535 initial window)
                           $sendOut .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]));
                        }
                        else if ($path === '/sibling' || $path === '/after') {
                           $sendOut .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]));
                           $fastQueue[$sid] = str_repeat($path === '/sibling' ? 'S' : 'A', 65_536);
                        }
                     }
                  }

                  // Blast parked stream up to its stream window AND connection window
                  while ($parkSid > 0 && $parkRemaining > 0 && $parkWin > 0 && $connWin > 0) {
                     $send = min(16_384, $parkRemaining, $parkWin, $connWin);
                     $sendOut .= Frame::pack(HTTP2::FRAME_DATA, 0, $parkSid, str_repeat('P', $send));
                     $parkRemaining -= $send;
                     $parkWin -= $send;
                     $connWin -= $send;
                  }

                  // Send sibling / after bodies respecting connection window
                  foreach ($fastQueue as $sid => $rem) {
                     while ($rem !== '' && $connWin > 0) {
                        $send = min(16_384, strlen($rem), $connWin);
                        $chunk = substr($rem, 0, $send);
                        $rem = substr($rem, $send);
                        $connWin -= $send;
                        $sendOut .= Frame::pack(HTTP2::FRAME_DATA, $rem === '' ? HTTP2::FLAG_END_STREAM : 0, $sid, $chunk);
                     }
                     if ($rem === '') {
                        unset($fastQueue[$sid]);
                     }
                     else {
                        $fastQueue[$sid] = $rem;
                     }
                  }

                  if ($sendOut !== '') {
                     $n = @socket_write($Peer, $sendOut);
                     if ($n !== false && $n > 0) {
                        $sendOut = substr($sendOut, $n);
                     }
                  }
               }
               @socket_close($Peer);
            }
            @fwrite($Pipe1[1], (string) $parkStreamUpdates);
            @fclose($Pipe1[1]);
            @socket_close($L1);
            exit(0);
         }
         fclose($Pipe1[1]);
         socket_close($L1);

         try {
            $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections = $Host->Connections;
               $Host->react(new Poll($Connections));
            }
            $Event = $Host->Event;

            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $Client->react($Event);
            $Client->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
            $Client->configure(new Configs(host: '127.0.0.1', port: $port1, pool: ['max' => 1], enableHTTP2: true));
            $Client->timeout = 5;

            $siblingDoneWhileParked = false;
            $connWindowWholeAfterCancel = false;
            $afterOk = false;
            $RP = null;
            $RS = null;

            $Fiber = new Fiber(static function () use (
               $Client, $Event, &$siblingDoneWhileParked, &$connWindowWholeAfterCancel, &$afterOk, &$RP, &$RS
            ): void {
               Fiber::suspend();
               try {
                  $Client->batch();
                  $RP = $Client->on(RequestEvents::Receive, static function (string $chunk, Response $R) use (
                     $Client, &$RS, &$siblingDoneWhileParked
                  ): void {
                     // Park this Fiber until sibling buffered call finishes on the SAME connection!
                     $limit = microtime(true) + 2.0;
                     while (($RS->code !== 200 || strlen($RS->Body->raw) !== 65_536) && microtime(true) < $limit) {
                        Fiber::suspend(new Delay(0.01));
                     }
                     $siblingDoneWhileParked = ($RS->code === 200 && strlen($RS->Body->raw) === 65_536);
                     $Client->cancel($R);
                  })->request('GET', '/parked');
                  $RS = $Client->request('GET', '/sibling');
                  $Client->drain();

                  // Check connection window is 100% intact on the single h2 Session
                  foreach ($Client->Sessions as $Session) {
                     $connWindowWholeAfterCancel = ($Session->supply + $Session->pending) === $Session->Local->window;
                  }

                  // Follow-up 64 KiB call on the SAME connection completes at normal speed
                  $RAfter = $Client->request('GET', '/after');
                  $afterOk = ($RAfter->code === 200 && strlen($RAfter->Body->raw) === 65_536 && $Client->Pool->created === 1);
               }
               finally {
                  $Client->abort();
                  $Event->destroy();
               }
            });

            $Fiber->start();
            $Event->schedule($Fiber);
            $Event->loop();

            $parkStreamUpdatesStr = (string) @fread($Pipe1[0], 32);
            fclose($Pipe1[0]);

            yield assert(
               assertion: $siblingDoneWhileParked
                  && $parkStreamUpdatesStr === '0'
                  && $connWindowWholeAfterCancel
                  && $afterOk
                  && $RP?->code === 0
                  && $RP?->status === 'Cancelled',
               description: "HTTP/2 ({$loopName}): parked \$Sink sends 0 stream WINDOW_UPDATEs ({$parkStreamUpdatesStr}), never stalls sibling, and cancel keeps connection window whole"
            );
         }
         finally {
            posix_kill($pid1, SIGKILL);
            pcntl_waitpid($pid1, $st1);
         }

         // # 2. Must-hold: single-stream HTTP/2 bidirectional ping-pong + trailers + te: trailers
         $L2 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         socket_set_option($L2, SOL_SOCKET, SO_REUSEADDR, 1);
         socket_bind($L2, '127.0.0.1', 0);
         socket_listen($L2, 4);
         socket_getsockname($L2, $addr2, $port2);

         $pid2 = pcntl_fork();
         if ($pid2 === 0) {
            $Peer = @socket_accept($L2);
            if ($Peer !== false) {
               socket_set_nonblock($Peer);
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
               $buf = '';
               $prefaceDone = false;
               $HPACK = new HPACK;
               $sawTeTrailers = false;
               $headed = false;
               $rounds = 0;
               $deadline = microtime(true) + 4.0;
               while (microtime(true) < $deadline) {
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
                        foreach ($fields as [$k, $v]) {
                           if ($k === 'te' && $v === 'trailers') {
                              $sawTeTrailers = true;
                           }
                        }
                     }
                     else if ($type === HTTP2::FRAME_DATA && $sid === 1) {
                        if ($payload !== '') {
                           $rounds++;
                           $out = '';
                           if ($headed === false) {
                              $headed = true;
                              $out .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([[':status', '200'], ['content-type', 'application/octet-stream']]));
                           }
                           $out .= Frame::pack(HTTP2::FRAME_DATA, 0, 1, 'pong:' . $payload);
                           @socket_write($Peer, $out);
                        }
                        if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                           @socket_write($Peer, Frame::pack(
                              HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1,
                              HPACK::encode([
                                 ['x-rounds', (string) $rounds],
                                 ['x-te', $sawTeTrailers ? 'yes' : 'no'],
                                 ['grpc-status', '0'],
                              ])
                           ));
                           break 2;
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
            $Bidi = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections = $Bidi->Connections;
               $Poll = new Poll($Connections);
               Closure::bind(static function (TCP_Client_CLI $Target, Poll $Event): void {
                  $Target->Event = $Event;
               }, null, TCP_Client_CLI::class)($Bidi, $Poll);
            }
            $Bidi->configure(new Configs(host: '127.0.0.1', port: $port2, enableHTTP2: true));
            $Bidi->timeout = 5;

            $nextPing = 'ping-1';
            $step = 1;
            $pongs = [];
            $RBidi = $Bidi
               ->on(RequestEvents::Receive, static function (string $chunk) use (&$pongs, &$nextPing, &$step): void {
                  $pongs[] = $chunk;
                  $step++;
                  $nextPing = $step <= 3 ? "ping-{$step}" : null;
               }, key: 'bidi')
               ->on(RequestEvents::Send, static function () use (&$nextPing): null|string {
                  if ($nextPing === null) {
                     return null;
                  }
                  if ($nextPing === '') {
                     return ''; // Nothing yet — wait for peer pong!
                  }
                  $send = $nextPing;
                  $nextPing = '';
                  return $send;
               }, key: 'bidi')
               ->request('POST', '/bidi', ['TE' => 'trailers'], key: 'bidi');
            $Bidi->abort();

            yield assert(
               assertion: $RBidi->code === 200
                  && $RBidi->Body->raw === ''
                  && $pongs === ['pong:ping-1', 'pong:ping-2', 'pong:ping-3']
                  && $RBidi->trailers === ['x-rounds' => '3', 'x-te' => 'yes', 'grpc-status' => '0']
                  && $RBidi->Header->get('grpc-status') === null,
               description: "HTTP/2 ({$loopName}): single-stream bidirectional ping-pong completes with te: trailers and separate response trailers"
            );
         }
         finally {
            posix_kill($pid2, SIGKILL);
            pcntl_waitpid($pid2, $st2);
         }
      }

      // # 3. HTTP/2 $Sink returning false (mid-stream & eofPending+trailers), small-window $Source credit wakeup,
      //      buffered $idleTimeout progress vs stall, acknowledge() Control Flood, and end-to-end outputLimit cap
      $L3 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L3, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L3, '127.0.0.1', 0);
      socket_listen($L3, 8);
      socket_getsockname($L3, $addr3, $port3);

      $pid3 = pcntl_fork();
      if ($pid3 === 0) {
         $deadline = microtime(true) + 10.0;
         $accepted = 0;
         while (microtime(true) < $deadline && $accepted < 4) {
            $rL = [$L3];
            $wL = null;
            $eL = null;
            if (@socket_select($rL, $wL, $eL, 0, 50000) <= 0) {
               continue;
            }
            $Peer = @socket_accept($L3);
            if ($Peer === false) {
               continue;
            }
            $accepted++;
            socket_set_nonblock($Peer);
            $SrvSettings = new Settings;
            // Small initial window (1024) on conn #2 to exercise `$events['credited']`!
            if ($accepted === 2) {
               $SrvSettings->window = 1024;
            }
            else if ($accepted === 4) {
               // Big window for outputLimit cap check (conn #4 doesn't read upload body)
               $SrvSettings->window = 4_194_304;
               @socket_write(
                  $Peer,
                  Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $SrvSettings->pack())
                  . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 4_194_304))
               );
               usleep(400_000);
               @socket_close($Peer);
               continue;
            }
            @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $SrvSettings->pack()));
            $buf = '';
            $prefaceDone = false;
            $HPACK = new HPACK;
            $upBodies = [];
            $slowActive = null;
            $upCreditTimer = null;
            $cDeadline = microtime(true) + 6.0;
            while (microtime(true) < $cDeadline) {
               if ($slowActive !== null && microtime(true) >= $slowActive['next']) {
                  $slowActive['sent']++;
                  $last = $slowActive['sent'] >= 8;
                  @socket_write($Peer, Frame::pack(HTTP2::FRAME_DATA, $last ? HTTP2::FLAG_END_STREAM : 0, $slowActive['sid'], 'x'));
                  if ($last) {
                     $slowActive = null;
                  }
                  else {
                     $slowActive['next'] = microtime(true) + 0.035;
                  }
               }
               if ($upCreditTimer !== null && microtime(true) >= $upCreditTimer['next']) {
                  @socket_write(
                     $Peer,
                     Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 32_768))
                     . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $upCreditTimer['sid'], pack('N', 32_768))
                  );
                  $upCreditTimer['next'] = microtime(true) + 0.05;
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
                     if ($path === '/stop-mid') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200'], ['x-head', 'mid']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'first')
                        );
                     }
                     else if ($path === '/stop-eof') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200'], ['x-head', 'eof']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, 'only')
                           . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([['x-done', 'yes']]))
                        );
                     }
                     else if ($path === '/slow-progress') {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']])));
                        $slowActive = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.035];
                     }
                     else if ($path === '/small-win') {
                        $upBodies[$sid] = ['buf' => '', 'pace' => false];
                     }
                     else if ($path === '/slow-upload') {
                        $upBodies[$sid] = ['buf' => '', 'pace' => true];
                        $upCreditTimer = ['sid' => $sid, 'next' => microtime(true) + 0.05];
                     }
                     else if ($path === '/flood-ack') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('F', 16_384))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('F', 16_384))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('F', 16_384))
                        );
                     }
                     else if ($path === '/ok') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, "ok:{$sid}")
                        );
                     }
                  }
                  else if ($type === HTTP2::FRAME_DATA && isSet($upBodies[$sid])) {
                     $upBodies[$sid]['buf'] .= $payload;
                     if (strlen($payload) > 0 && $upBodies[$sid]['pace'] === false) {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', strlen($payload)))
                           . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $sid, pack('N', strlen($payload)))
                        );
                     }
                     if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                        if ($upCreditTimer !== null && $upCreditTimer['sid'] === $sid) {
                           $upCreditTimer = null;
                        }
                        $len = (string) strlen($upBodies[$sid]['buf']);
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $len)
                        );
                        unset($upBodies[$sid]);
                     }
                  }
               }
            }
            @socket_close($Peer);
         }
         @socket_close($L3);
         exit(0);
      }
      socket_close($L3);

      try {
         // Conn #1: $Sink return false mid-stream + eofPending with trailers + buffered $idleTimeout progress
         $C1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C1->configure(new Configs(host: '127.0.0.1', port: $port3, pool: ['max' => 1], enableHTTP2: true));
         $C1->timeout = 5;

         $C1->on(RequestEvents::Receive, static fn (): bool => false, key: 'stop');
         $RStopMid = $C1->request('GET', '/stop-mid', key: 'stop');
         $RStopEof = $C1->request('GET', '/stop-eof', key: 'stop');
         $C1->forget(key: 'stop');
         // Buffered (no Receive) slow progressing h2 stream passes 0.15s idleTimeout across 8 × 35 ms DATA frames!
         $C1->idleTimeout = 0.15;
         $RSlowProg = $C1->request('GET', '/slow-progress');
         // Buffered 160 KiB HTTP/2 upload paced by 50 ms WINDOW_UPDATEs passes 0.15s idleTimeout (proves WINDOW_UPDATE refreshes idle clock!)
         $RSlowUp = $C1->request('POST', '/slow-upload', [], str_repeat('U', 163_840));
         $C1->idleTimeout = 0;
         // Named key reuse across parallel batch() streams + forget() selective/one-shot clearing
         $sharedSeen = [];
         $soloSeen = '';
         $C1->on(RequestEvents::Receive, static function (string $c, Response $R) use (&$sharedSeen): void {
            $sharedSeen[] = $c;
         }, key: 'shared');
         $C1->on(RequestEvents::Receive, static function (string $c) use (&$soloSeen): void {
            $soloSeen .= $c;
         }, key: 'solo');
         $C1->batch();
         $RBatchShared1 = $C1->request('GET', '/ok', key: 'shared');
         $RBatchShared2 = $C1->request('GET', '/ok', key: 'shared');
         $RBatchSolo = $C1->request('GET', '/ok', key: 'solo');
         $RBatchBuf = $C1->request('GET', '/ok');
         $C1->drain();
         $C1->forget(key: 'shared')->forget(key: 'solo');
         // One-shot forget() removes armed Receive so follow-up request returns buffered body
         $forgottenOneShotFired = false;
         $C1->on(RequestEvents::Receive, static function () use (&$forgottenOneShotFired): void {
            $forgottenOneShotFired = true;
         });
         $C1->forget(RequestEvents::Receive);
         $ROkSame = $C1->request('GET', '/ok');
         $conn1Count = $C1->Pool->created;
         $C1->abort();

         // Conn #2: warmup GET settles peer SETTINGS(window=1024), then small-window Send & Generator uploads wake on `$events['credited']`
         $C2 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C2->configure(new Configs(host: '127.0.0.1', port: $port3, pool: ['max' => 1], enableHTTP2: true));
         $C2->timeout = 5;
         $C2->request('GET', '/ok');
         $upRemaining = 4096;
         $smallWinCalls = 0;
         $smallWinMaxBudget = 0;
         $RSmallWin = $C2->on(RequestEvents::Send, static function (int $budget) use (
            &$upRemaining, &$smallWinCalls, &$smallWinMaxBudget
         ): null|string {
            if ($upRemaining <= 0) {
               return null;
            }
            $smallWinCalls++;
            if ($budget > $smallWinMaxBudget) {
               $smallWinMaxBudget = $budget;
            }
            $take = min($budget, $upRemaining);
            $upRemaining -= $take;
            return str_repeat('W', $take);
         })->request('POST', '/small-win');
         // Single 4096-byte Generator yield sliced transparently across 1024-byte HTTP/2 windows
         $RSmallWinGen = $C2->request('POST', '/small-win', body: (static function (): Generator {
            yield str_repeat('G', 4096);
         })());
         // Selective forget(Receive, key:) preserves Send on the same key
         $selSendUsed = false;
         $C2->on(RequestEvents::Receive, static function (): void {}, key: 'sel');
         $C2->on(RequestEvents::Send, static function () use (&$selSendUsed): null|string {
            if ($selSendUsed) {
               return null;
            }
            $selSendUsed = true;
            return 'SEL';
         }, key: 'sel');
         $C2->forget(RequestEvents::Receive, key: 'sel');
         $RSelSend = $C2->request('POST', '/small-win', key: 'sel');
         $C2->forget(key: 'sel');
         $C2->abort();

         // Conn #3: $Session->acknowledge() Control Flood reports deterministic 'Control Flood' (not 'Connection Closed')
         $C3 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C3->configure(new Configs(host: '127.0.0.1', port: $port3, pool: ['max' => 1], enableHTTP2: true));
         $C3->timeout = 5;
         // 10B < 13B stream WINDOW_UPDATE -> trips Control Flood deterministically even after prior control frames drained!
         $C3->maxControlBytes = 10;
         $RFlood = $C3->on(RequestEvents::Receive, static function (): void {})->request('GET', '/flood-ack');
         $C3->abort();

         // Conn #4: end-to-end HTTP_Client_CLI HCLI-26 outputLimit cap on 4 MiB upload against non-reading peer
         $C4 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4->configure(new Configs(host: '127.0.0.1', port: $port3, pool: ['max' => 1], enableHTTP2: true));
         $C4->timeout = 0.25;
         $peakOut = 0;
         $C4->Event->defer(microtime(true) + 0.08, static function () use ($C4, &$peakOut): void {
            foreach ($C4->Connections->Connections as $Conn) {
               $len = strlen($Conn->output);
               if ($len > $peakOut) {
                  $peakOut = $len;
               }
            }
         });
         $RBigUp = $C4->request('POST', '/big-up', [], str_repeat('B', 4_194_304));
         $C4->abort();

         yield assert(
            assertion: $RStopMid->code === 200
               && $RStopMid->Header->get('x-head') === 'mid'
               && $RStopEof->code === 200
               && $RStopEof->trailers === ['x-done' => 'yes']
               && $RSlowProg->code === 200
               && $RSlowProg->Body->raw === 'xxxxxxxx'
               && $RSlowUp->code === 200
               && $RSlowUp->Body->raw === '163840'
               && $ROkSame->code === 200
               && $ROkSame->Body->raw !== ''
               && $forgottenOneShotFired === false
               && count($sharedSeen) === 2
               && $RBatchShared1->code === 200
               && $RBatchShared1->Body->raw === ''
               && $RBatchShared2->code === 200
               && $RBatchShared2->Body->raw === ''
               && $RBatchSolo->code === 200
               && $soloSeen !== ''
               && $RBatchBuf->code === 200
               && $RBatchBuf->Body->raw !== ''
               && $RSmallWinGen->code === 200
               && $RSmallWinGen->Body->raw === '4096'
               && $RSelSend->code === 200
               && $RSelSend->Body->raw === '3'
               && $conn1Count === 1
               && $RSmallWin->code === 200
               && $RSmallWin->Body->raw === '4096'
               && $smallWinCalls >= 4
               && $smallWinMaxBudget <= 1024
               && $RFlood->code === 0
               && $RFlood->status === 'Control Flood'
               && $RBigUp->code === 0
               && $RBigUp->status === 'Timeout'
               && $peakOut > 0
               && $peakOut <= 262_144 + 65_536,
            description: "HTTP/2 \$Sink false (mid/eof+trailers), buffered download/upload \$idleTimeout, small-window credit wakeup (calls={$smallWinCalls}, maxB={$smallWinMaxBudget}), Control Flood ({$RFlood->status}) and outputLimit ({$peakOut}B) all pass"
         );
      }
      finally {
         posix_kill($pid3, SIGKILL);
         pcntl_waitpid($pid3, $st3);
      }

      // # 4. Regression & contract suite:
      //      - H2 stream supply <= 0 pauses $idleTimeout while sibling $Sink suspends (T3-4)
      //      - E2E Control Flood before flush() on discarding 302 + PINGs (R3-B1)
      //      - Multiplexed sibling & peer PING do NOT reset hung stream's $idleTimeout (R3-B2)
      //      - Zero-data DATA & negative SETTINGS toggle do NOT bypass $idleTimeout (R3-B4)
      //      - H2 $Source Content-Length clamping & 0-window END_STREAM at 65,535 B (R3-B3, R3-B6)
      $L4 = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L4, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L4, '127.0.0.1', 0);
      socket_listen($L4, 8);
      socket_getsockname($L4, $addr4, $port4);

      $pid4 = pcntl_fork();
      if ($pid4 === 0) {
         $deadline4 = microtime(true) + 15.0;
         $accepted = 0;
         while (microtime(true) < $deadline4 && $accepted < 8) {
            $rL = [$L4];
            $wL = null;
            $eL = null;
            if (@socket_select($rL, $wL, $eL, 0, 50000) <= 0) {
               continue;
            }
            $Peer = @socket_accept($L4);
            if ($Peer === false) {
               continue;
            }
            $accepted++;
            socket_set_nonblock($Peer);
            @socket_set_option($Peer, SOL_TCP, 1, 1); // TCP_NODELAY
            if ($accepted !== 2) {
               $InitS = new Settings;
               if ($accepted === 7) {
                  $InitS->window = 0;
               }
               @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $InitS->pack()));
            }
            $buf = '';
            $prefaceDone = false;
            $HPACK = new HPACK;
            $bpASid = 0;
            $hungSid = 0;
            $activeTicker = null;
            $pingTicker = null;
            $emptyTicker = null;
            $toggleTicker = null;
            $oscEagerTicker = null;
            $oscWaitTicker = null;
            $upExact = [];
            $cDeadline = microtime(true) + 4.0;
            while (microtime(true) < $cDeadline) {
               $now = microtime(true);
               if ($activeTicker !== null && $now >= $activeTicker['next']) {
                  $activeTicker['sent']++;
                  $last = $activeTicker['sent'] >= 12;
                  $out = Frame::pack(HTTP2::FRAME_DATA, 0, $activeTicker['sid'], str_repeat('A', 16_384))
                     . Frame::pack(HTTP2::FRAME_DATA, $last ? HTTP2::FLAG_END_STREAM : 0, $activeTicker['sid'], str_repeat('A', 16_384));
                  if ($last && $hungSid > 0) {
                     // Post-ticker discriminator (~0.48s > 2.5 × 0.18s): if R3-B2 regressed, /hung returns 200 instead of Timeout!
                     $out .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $hungSid, 'bypassed');
                  }
                  @socket_write($Peer, $out);
                  if ($last) {
                     $activeTicker = null;
                  }
                  else {
                     $activeTicker['next'] = $now + 0.04;
                  }
               }
               if ($pingTicker !== null && $now >= $pingTicker['next']) {
                  $pingTicker['sent']++;
                  $out = Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678');
                  if ($pingTicker['sent'] >= 12) {
                     $out .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $pingTicker['sid'], 'bypassed');
                     $pingTicker = null;
                  }
                  else {
                     $pingTicker['next'] = $now + 0.04;
                  }
                  @socket_write($Peer, $out);
               }
               if ($emptyTicker !== null && $now >= $emptyTicker['next']) {
                  $emptyTicker['sent']++;
                  $out = (($emptyTicker['sent'] % 2) === 1)
                     ? Frame::pack(HTTP2::FRAME_DATA, 0, $emptyTicker['sid'], '')
                     : Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED, $emptyTicker['sid'], "\x03AAA");
                  if ($emptyTicker['sent'] >= 12) {
                     $out .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $emptyTicker['sid'], 'bypassed');
                     $emptyTicker = null;
                  }
                  else {
                     $emptyTicker['next'] = $now + 0.04;
                  }
                  @socket_write($Peer, $out);
               }
               if ($toggleTicker !== null && $now >= $toggleTicker['next']) {
                  $toggleTicker['sent']++;
                  $ST = new Settings;
                  $ST->window = ($toggleTicker['sent'] % 2) === 1 ? 1 : 0;
                  $out = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $ST->pack());
                  if ($toggleTicker['sent'] >= 12) {
                     $out .= Frame::pack(
                        HTTP2::FRAME_HEADERS,
                        HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                        $toggleTicker['sid'],
                        HPACK::encode([[':status', '200']])
                     );
                     $toggleTicker = null;
                  }
                  else {
                     $toggleTicker['next'] = $now + 0.04;
                  }
                  @socket_write($Peer, $out);
               }
               if ($oscEagerTicker !== null && $now >= $oscEagerTicker['next']) {
                  $oscEagerTicker['sent']++;
                  $SUp = new Settings;
                  $SUp->window = 1;
                  $SDn = new Settings;
                  $SDn->window = 0;
                  $out = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $SUp->pack())
                     . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $SDn->pack());
                  if ($oscEagerTicker['sent'] >= 12) {
                     $out .= Frame::pack(
                        HTTP2::FRAME_HEADERS,
                        HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                        $oscEagerTicker['sid'],
                        HPACK::encode([[':status', '200']])
                     );
                     $oscEagerTicker = null;
                  }
                  else {
                     $oscEagerTicker['next'] = $now + 0.04;
                  }
                  @socket_write($Peer, $out);
               }
               if ($oscWaitTicker !== null && $now >= $oscWaitTicker['next']) {
                  $oscWaitTicker['sent']++;
                  // Pack explicit SETTINGS_INITIAL_WINDOW_SIZE (Settings::pack() omits RFC default 65535!)
                  $win = ($oscWaitTicker['sent'] % 2) === 1 ? 0 : 65_535;
                  $out = Frame::pack(
                     HTTP2::FRAME_SETTINGS,
                     0,
                     0,
                     pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, $win)
                  );
                  if ($oscWaitTicker['sent'] >= 12) {
                     $out .= Frame::pack(
                        HTTP2::FRAME_HEADERS,
                        HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                        $oscWaitTicker['sid'],
                        HPACK::encode([[':status', '200']])
                     );
                     $oscWaitTicker = null;
                  }
                  else {
                     $oscWaitTicker['next'] = $now + 0.04;
                  }
                  @socket_write($Peer, $out);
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
                     if ($accepted !== 2) {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
                     }
                  }
                  else if ($type === HTTP2::FRAME_WINDOW_UPDATE && $bpASid > 0 && $sid === $bpASid) {
                     @socket_write($Peer, Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $bpASid, 'end'));
                     $bpASid = 0;
                  }
                  else if ($type === HTTP2::FRAME_HEADERS) {
                     $fields = $HPACK->decode($payload, 65536) ?? [];
                     $path = '';
                     foreach ($fields as [$k, $v]) {
                        if ($k === ':path') {
                           $path = $v;
                        }
                     }
                     if ($path === '/bp-b') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'b')
                        );
                     }
                     else if ($path === '/bp-a') {
                        $bpASid = $sid;
                        $out = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]));
                        $out .= Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_384));
                        $out .= Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_384));
                        $out .= Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_384));
                        $out .= Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('X', 16_383));
                        while ($out !== '' && microtime(true) < $cDeadline) {
                           $n = @socket_write($Peer, $out);
                           if ($n === false || $n === 0) {
                              usleep(1000);
                              continue;
                           }
                           $out = substr($out, $n);
                        }
                     }
                     else if ($path === '/flood-302') {
                        // Single write: SETTINGS + 4 PING + 302 + 32 KiB DATA -> 90B outbox + 13B acknowledge() = 103B > 100
                        $burst = Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack())
                           . str_repeat(Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678'), 4)
                           . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '302'], ['location', '/ok']]))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('D', 16_384))
                           . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('D', 16_384));
                        @socket_write($Peer, $burst);
                     }
                     else if ($path === '/hung') {
                        $hungSid = $sid;
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']])));
                     }
                     else if ($path === '/active') {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']])));
                        $activeTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/ping-hung') {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']])));
                        $pingTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/empty-data') {
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']])));
                        $emptyTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/settings-toggle') {
                        $S0 = new Settings;
                        $S0->window = 0;
                        @socket_write($Peer, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $S0->pack()));
                        $toggleTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/ok') {
                        @socket_write(
                           $Peer,
                           Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, 'ok')
                        );
                     }
                     else if ($path === '/osc-eager') {
                        $oscEagerTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/osc-wait') {
                        $oscWaitTicker = ['sid' => $sid, 'sent' => 0, 'next' => microtime(true) + 0.04];
                     }
                     else if ($path === '/exact-65535' || $path === '/cl-clamp') {
                        $upExact[$sid] = 0;
                        if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                           @socket_write(
                              $Peer,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, '0')
                           );
                           unset($upExact[$sid]);
                        }
                     }
                  }
                  else if ($type === HTTP2::FRAME_DATA && isSet($upExact[$sid])) {
                     $upExact[$sid] += strlen($payload);
                     if (($flags & HTTP2::FLAG_END_STREAM) !== 0) {
                        $out = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200']]))
                           . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, (string) $upExact[$sid]);
                        if ($upExact[$sid] > 0) {
                           $out .= Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', $upExact[$sid]));
                        }
                        @socket_write($Peer, $out);
                        unset($upExact[$sid]);
                     }
                  }
               }
            }
            @socket_close($Peer);
         }
         @socket_close($L4);
         exit(0);
      }
      socket_close($L4);

      try {
         // Conn #1 (T3-4): embedded Fiber batch where sibling B suspends 0.22s while A's H2 supply === 0 (idlePaused === false)
         $HostBp = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         $EventBp = $HostBp->Event;
         $EmbBp = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $EmbBp->react($EventBp);
         $EmbBp->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $EmbBp->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $EmbBp->timeout = 5;
         $RBpA = null;
         $RBpB = null;
         $bpAGot = 0;
         $FiberBp = new Fiber(static function () use ($EmbBp, $EventBp, &$RBpA, &$RBpB, &$bpAGot): void {
            Fiber::suspend();
            try {
               $EmbBp->batch();
               $RBpB = $EmbBp->on(RequestEvents::Receive, static function (): void {
                  Fiber::suspend(new Delay(0.22));
               })->request('GET', '/bp-b');
               $EmbBp->idleTimeout = 0.10;
               $RBpA = $EmbBp->on(RequestEvents::Receive, static function (string $c) use (&$bpAGot): void {
                  $bpAGot += strlen($c);
               })->request('GET', '/bp-a');
               $EmbBp->idleTimeout = 0;
               $EmbBp->drain();
            }
            finally {
               $EmbBp->abort();
               $EventBp->destroy();
            }
         });
         $FiberBp->start();
         $EventBp->schedule($FiberBp);
         $EventBp->loop();

         // Conn #2 (R3-B1): E2E Control Flood before flush() when discarding 302 + 4 PINGs exceed maxControlBytes=100
         $C4b = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4b->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4b->timeout = 2;
         $C4b->maxControlBytes = 100;
         $RFlood302 = $C4b->on(RequestEvents::Receive, static function (): void {})->request('GET', '/flood-302');
         $C4b->abort();

         // Conn #3 (R3-B2): active sibling stream + peer PINGs MUST NOT keep a hung stream alive past idleTimeout
         $C4c = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4c->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4c->timeout = 2;
         $C4c->batch();
         $C4c->idleTimeout = 0.18;
         $RHung = $C4c->request('GET', '/hung');
         $C4c->idleTimeout = 0;
         $activeBytes = 0;
         $RActive = $C4c->on(RequestEvents::Receive, static function (string $c) use (&$activeBytes): void {
            $activeBytes += strlen($c);
         })->request('GET', '/active');
         $C4c->drain();
         $C4c->idleTimeout = 0.18;
         $RPingHung = $C4c->request('GET', '/ping-hung');
         $C4c->abort();

         // Conn #4 (R3-B4a): empty & padded 0-data DATA frames MUST NOT bypass idleTimeout
         $C4d = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4d->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4d->timeout = 2;
         $C4d->idleTimeout = 0.18;
         $REmptyData = $C4d->on(RequestEvents::Receive, static function (): void {})->request('GET', '/empty-data');
         $C4d->abort();

         // Conn #5 (R3-B4b): SETTINGS(0 <-> 1) toggle while stream window is negative MUST NOT bypass idleTimeout
         $C4e = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4e->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4e->timeout = 2;
         $C4e->idleTimeout = 0.18;
         $RToggle = $C4e->request('POST', '/settings-toggle', [], str_repeat('T', 131_072));
         $C4e->abort();

         // Conn #6 (R3-B3 + R3-B6): H2 Send clamps $budget to declared Content-Length AND finishes END_STREAM at window=0
         $C4f = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4f->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4f->timeout = 2;
         $exactStep = 0;
         $RExact65535 = $C4f->on(RequestEvents::Send, static function (int $b) use (&$exactStep): null|string {
            if ($exactStep === 0) {
               $exactStep = 1;
               return str_repeat('A', $b);
            }
            return null;
         })->request('POST', '/exact-65535', ['Content-Length' => '65535']);
         $clampStep = 0;
         $clampBudget = 0;
         $RClClamp = $C4f->on(RequestEvents::Send, static function (int $b) use (
            &$clampStep, &$clampBudget
         ): null|string {
            if ($clampStep === 0) {
               $clampStep = 1;
               $clampBudget = $b;
               return str_repeat('Z', $b);
            }
            return null;
         })->request('POST', '/cl-clamp', ['Content-Length' => '10']);
         $C4f->abort();

         // Conn #7 (R4-B1a): coalesced SETTINGS(1)+SETTINGS(0) oscillation on eager Send MUST NOT bypass idleTimeout
         $C4g = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4g->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4g->timeout = 2;
         $C4g->request('GET', '/ok'); // Settle SETTINGS(window=0)
         $C4g->idleTimeout = 0.18;
         $ROscEager = $C4g->on(RequestEvents::Send, static fn (): string => 'data')->request('POST', '/osc-eager');
         $C4g->abort();

         // Conn #8 (R4-B1b + R5-B1): explicit SETTINGS(0) / SETTINGS(65535) oscillation on waiting Send('')
         // MUST NOT re-poll Send or stretch idleTimeout!
         $C4h = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $C4h->configure(new Configs(host: '127.0.0.1', port: $port4, pool: ['max' => 1], enableHTTP2: true));
         $C4h->timeout = 2;
         $C4h->idleTimeout = 0.18;
         $oscWaitCalls = 0;
         $ROscWait = $C4h->on(RequestEvents::Send, static function () use (&$oscWaitCalls): string {
            $oscWaitCalls++;
            usleep(5_000);
            return '';
         })->request('POST', '/osc-wait');
         $C4h->abort();

         yield assert(
            assertion: $RBpA?->code === 200
               && $bpAGot === 65_538
               && $RBpB?->code === 200
               && $RFlood302->code === 0
               && $RFlood302->status === 'Control Flood'
               && $RHung->code === 0
               && $RHung->status === 'Timeout'
               && $RActive->code === 200
               && $activeBytes === 393_216
               && $RPingHung->code === 0
               && $RPingHung->status === 'Timeout'
               && $REmptyData->code === 0
               && $REmptyData->status === 'Timeout'
               && $RToggle->code === 0
               && $RToggle->status === 'Timeout'
               && $ROscEager->code === 0
               && $ROscEager->status === 'Timeout'
               && $ROscWait->code === 0
               && $ROscWait->status === 'Timeout'
               && $oscWaitCalls === 1
               && $RExact65535->code === 200
               && $RExact65535->Body->raw === '65535'
               && $RClClamp->code === 200
               && $RClClamp->Body->raw === '10'
               && $clampBudget === 10,
            description: "HTTP/2 supply-exhausted idle pause, pre-flush Control Flood ({$RFlood302->status}), sibling/PING/empty-DATA/SETTINGS/oscillation (oscCalls={$oscWaitCalls}) idle isolation, and \$Source 0-window END_STREAM + CL clamping (budget={$clampBudget}) all pass"
         );
      }
      finally {
         posix_kill($pid4, SIGKILL);
         pcntl_waitpid($pid4, $st4);
      }
   }
);
