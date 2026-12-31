<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI\tests;


use const SIGKILL;
use function assert;
use function chr;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function gzencode;
use function is_array;
use function json_decode;
use function json_encode;
use function microtime;
use function ord;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function sha1;
use function str_repeat;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function substr;
use function unpack;
use ReflectionProperty;

use Bootgly\ABI\Data\Protobuf\Wire as ProtobufWire;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Health\CheckRequest;
use Bootgly\API\RPC\GRPC\Health\CheckResponse;
use Bootgly\API\RPC\GRPC\Health\CheckResponse\Statuses;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\RPC_Client_CLI;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Stream as RPCStream;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkSummary;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumRequest;


return new Test(
   description: 'RPC_Client_CLI h2c: Unary, Server/Client/Bidi streaming, Health, Metadata, gzip, backpressure, wire inspection & faults',
   test: function () {
      $tokenCalls = 0;
      $Client = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         Token: static function () use (&$tokenCalls): string {
            $tokenCalls++;

            return "tok-{$tokenCalls}";
         },
      );

      // # 1. Unary call() (D6 fast path) + open()->wait()
      $SumReq = new SumRequest;
      $SumReq->a = 17;
      $SumReq->b = 25;
      $UnaryReply = $Client->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);

      $SumReq2 = new SumRequest;
      $SumReq2->a = 100;
      $SumReq2->b = 234;
      $OpenReply = $Client->open('/rpc.TestService/GetSum', SumReply::class, $SumReq2)->wait();

      yield assert(
         assertion: $UnaryReply->Message->result === 42
            && $UnaryReply->Status->Code === Codes::Ok
            && $OpenReply->Message->result === 334
            && $OpenReply->Status->Code === Codes::Ok
            && $tokenCalls === 2,
         description: 'Unary call() D6 fast path and open()->wait() succeed and invoke $Token hook once per RPC'
      );

      // # 2. Multi-value ASCII & -bin outbound/initial/trailing metadata + per-message gzip both ways + explicit authorization override
      $Meta = (new Metadata)
         ->add('x-tag', 'one')
         ->add('x-tag', 'two')
         ->add('x-data-bin', "\x00\xAB\xCD")
         ->add('x-data-bin', "\xFF\x10\x20")
         ->set('x-want-gzip', '1');
      $EchoReq = new EchoRequest;
      $EchoReq->text = str_repeat('gzip-payload-', 40);
      $EchoReq->count = 7;

      $MetaReply = $Client->call(
         '/rpc.TestService/EchoMeta',
         $EchoReq,
         EchoReply::class,
         Metadata: $Meta,
         compress: true,
      );
      $decoded = json_decode($MetaReply->Message->text, true);

      // Explicit authorization in $Metadata must NOT be overwritten by $Token hook
      $beforeOverride = $tokenCalls;
      $AuthMeta = (new Metadata)->set('authorization', 'Custom explicit-cred');
      $OverrideReply = $Client->call('/rpc.TestService/EchoMeta', $EchoReq, EchoReply::class, Metadata: $AuthMeta);
      $overrideDecoded = json_decode($OverrideReply->Message->text, true);

      yield assert(
         assertion: $decoded['text'] === $EchoReq->text
            && $decoded['tags'] === ['one', 'two']
            && $decoded['bins'] === [2, '00abcd', 'ff1020']
            && $decoded['auth'] === 'Bearer tok-3'
            && $MetaReply->Headers->list('x-init') === ['first', 'second']
            && $MetaReply->Headers->list('x-init-bin') === ["\x00\x01\xFE\xFF", "\xDE\xAD\xBE\xEF"]
            && $MetaReply->Trailers->list('x-trail') === ['alpha', 'beta']
            && $MetaReply->Trailers->list('x-trail-bin') === ["\xAA\xBB\xCC", "\x11\x22\x33"]
            && $overrideDecoded['auth'] === 'Custom explicit-cred'
            && $tokenCalls === $beforeOverride,
         description: 'Multi-value ASCII/-bin metadata, gzip roundtrip, and $Token hook precedence work end-to-end'
      );

      // # 3. ServerStream (with gzip, initial headers, trailers, and mid-stream trailing error)
      $SsReq = new EchoRequest;
      $SsReq->text = 'item';
      $SsReq->count = 4;
      $SsMeta = (new Metadata)->set('x-want-gzip', '1');
      $SsCall = $Client->open('/rpc.TestService/ServerStream', EchoReply::class, $SsReq, $SsMeta);
      $ssItems = [];
      while (($Msg = $SsCall->receive()) !== null) {
         $ssItems[] = $Msg->text;
      }

      // ServerStream emitting 2 items then failing with NotFound + custom error trailer
      $SsErrReq = new EchoRequest;
      $SsErrReq->text = 'part';
      $SsErrReq->count = 2;
      $SsErrReq->errorCode = Codes::NotFound->value;
      $SsErrCall = $Client->open('/rpc.TestService/ServerStream', EchoReply::class, $SsErrReq);
      $ssErrItems = [];
      $ssErrStatus = null;
      try {
         while (($Msg = $SsErrCall->receive()) !== null) {
            $ssErrItems[] = $Msg->text;
         }
      }
      catch (Status $Status) {
         $ssErrStatus = $Status;
      }

      yield assert(
         assertion: $ssItems === ['item#1', 'item#2', 'item#3', 'item#4']
            && $SsCall->Headers->get('x-stream-kind') === 'server'
            && $SsCall->Trailers->get('x-stream-count') === '4'
            && $SsCall->completed === true
            && $ssErrItems === ['part#1', 'part#2']
            && $ssErrStatus !== null
            && $ssErrStatus->Code === Codes::NotFound
            && $ssErrStatus->Trailers->get('x-err-phase') === 'after-items',
         description: 'ServerStream delivers gzip items, initial/trailing metadata, and trailing errors after partial messages'
      );

      // # 4. ClientStream (normal accumulation + gzip) & BidiStream (ping-pong interleaving + gzip)
      $CsCall = $Client->open('/rpc.TestService/ClientStream', ChunkSummary::class, compress: true);
      $acc = '';
      foreach (['alpha-payload', 'beta-payload', 'gamma-payload'] as $i => $chunk) {
         $C = new ChunkRequest;
         $C->data = $chunk;
         $C->seq = $i + 1;
         $CsCall->send($C, compress: $i !== 1);
         $acc .= ($i + 1) . ":{$chunk}|";
      }
      $CsReply = $CsCall->wait();

      $BidiCall = $Client->open(
         '/rpc.TestService/BidiStream',
         EchoReply::class,
         Metadata: (new Metadata)->set('x-want-gzip', '1'),
         compress: true,
      );
      $pongs = [];
      foreach (['ping-1', 'ping-2', 'ping-3'] as $word) {
         $M = new EchoRequest;
         $M->text = $word;
         $BidiCall->send($M);
         $Got = $BidiCall->receive();
         $pongs[] = $Got?->text;
      }
      $BidiCall->finish();
      $bidiEof = $BidiCall->receive() === null;

      yield assert(
         assertion: $CsReply->Message->count === 3
            && $CsReply->Message->bytes === strlen('alpha-payloadbeta-payloadgamma-payload')
            && $CsReply->Message->digest === sha1($acc)
            && $CsReply->Headers->get('x-client-stream') === 'ok'
            && $CsReply->Trailers->get('x-chunks') === '3'
            && $pongs === ['pong:ping-1', 'pong:ping-2', 'pong:ping-3']
            && $bidiEof
            && $BidiCall->Headers->get('x-bidi') === 'ready'
            && $BidiCall->Trailers->get('x-bidi-total') === '3',
         description: 'ClientStream and ping-pong BidiStream roundtrip cleanly with per-message gzip'
      );

      // # 5. Early `:status: 200` Trailers-Only error aborts active ClientStream upload immediately WITHOUT hanging until EOF
      $t0 = microtime(true);
      $EarlyImm = $Client->open(
         '/rpc.TestService/ClientStream',
         ChunkSummary::class,
         Metadata: (new Metadata)->set('x-early-error', 'immediate'),
         timeout: 5,
      );
      $earlyImmStatus = null;
      try {
         $EarlyImm->receive();
      }
      catch (Status $Status) {
         $earlyImmStatus = $Status;
      }
      $earlyImmElapsed = microtime(true) - $t0;

      $t1 = microtime(true);
      $EarlyAfter = $Client->open(
         '/rpc.TestService/ClientStream',
         ChunkSummary::class,
         Metadata: (new Metadata)->set('x-early-error', 'after-first'),
         timeout: 5,
      );
      $FirstChunk = new ChunkRequest;
      $FirstChunk->data = 'trigger';
      $FirstChunk->seq = 1;
      $EarlyAfter->send($FirstChunk);
      $earlyAfterStatus = null;
      try {
         $EarlyAfter->receive();
      }
      catch (Status $Status) {
         $earlyAfterStatus = $Status;
      }
      $earlyAfterElapsed = microtime(true) - $t1;

      yield assert(
         assertion: $earlyImmStatus !== null
            && $earlyImmStatus->Code === Codes::PermissionDenied
            && $earlyImmStatus->detail === 'early-reject-immediate'
            && $earlyImmStatus->Trailers->get('x-early') === 'immediate'
            && $earlyImmStatus->Trailers->get('x-early-bin') === "\xCA\xFE"
            && $earlyImmElapsed < 1.5
            && $earlyAfterStatus !== null
            && $earlyAfterStatus->Code === Codes::InvalidArgument
            && $earlyAfterStatus->detail === 'early-reject-after-first'
            && $earlyAfterStatus->Trailers->get('x-early') === 'after-first'
            && $earlyAfterElapsed < 1.5,
         description: 'Early :status 200 Trailers-Only error aborts active ClientStream upload immediately without client EOF'
      );

      // # 6. grpc.health.v1.Health Check & Watch live transitions + UNIMPLEMENTED + Trailers-Only ErrorUnary
      $HReq1 = new CheckRequest;
      $HReq1->service = '';
      $HRes1 = $Client->call('/grpc.health.v1.Health/Check', $HReq1, CheckResponse::class);

      $HReq2 = new CheckRequest;
      $HReq2->service = 'app.Down';
      $HRes2 = $Client->call('/grpc.health.v1.Health/Check', $HReq2, CheckResponse::class);

      $HReq3 = new CheckRequest;
      $HReq3->service = 'app.Missing';
      $missingStatus = null;
      try {
         $Client->call('/grpc.health.v1.Health/Check', $HReq3, CheckResponse::class);
      }
      catch (Status $Status) {
         $missingStatus = $Status;
      }

      $WatchReq = new CheckRequest;
      $WatchReq->service = 'app.Live';
      Harness::control('/test/health', ['service' => 'app.Live', 'status' => Statuses::Serving->value]);
      $Watch = $Client->open('/grpc.health.v1.Health/Watch', CheckResponse::class, $WatchReq, timeout: 5);
      $w1 = $Watch->receive();
      Harness::control('/test/health', ['service' => 'app.Live', 'status' => Statuses::NotServing->value]);
      $w2 = $Watch->receive();
      $Watch->cancel();

      $unimplStatus = null;
      try {
         $Client->call('/rpc.UnknownService/Nope', $SumReq, SumReply::class);
      }
      catch (Status $Status) {
         $unimplStatus = $Status;
      }

      $ErrReq = new EchoRequest;
      $ErrReq->text = 'bad-input';
      $ErrReq->errorCode = Codes::FailedPrecondition->value;
      $errStatus = null;
      try {
         $Client->call('/rpc.TestService/ErrorUnary', $ErrReq, EchoReply::class);
      }
      catch (Status $Status) {
         $errStatus = $Status;
      }

      yield assert(
         assertion: $HRes1->Message->status === Statuses::Serving
            && $HRes2->Message->status === Statuses::NotServing
            && $missingStatus?->Code === Codes::NotFound
            && $w1?->status === Statuses::Serving
            && $w2?->status === Statuses::NotServing
            && $unimplStatus?->Code === Codes::Unimplemented
            && $errStatus?->Code === Codes::FailedPrecondition
            && $errStatus->detail === 'bad-input'
            && $errStatus->Trailers->list('x-err-tag') === ['one', 'two']
            && $errStatus->Trailers->get('x-err-bin') === "\x00\xFF\x10",
         description: 'Health Check/Watch live push, UNIMPLEMENTED, and Trailers-Only error metadata work cleanly'
      );

      $Client->close();

      // # 6b. R1-01 + T1 + PERF-L1: Multiplexed ServerStream HTTP/2 inbound backpressure
      //       Stream A sends 400 x 1 KiB messages (~402 KiB total, well above INBOUND_HIGH_WATER = 64 KiB)
      //       while Stream B drains FIRST — proving Stream A ACTUALLY PAUSES its HTTP/2 receive window
      //       (`inboundPaused === true` and `strlen($inbound)` stays bounded) instead of buffering everything,
      //       and that completed streams clear `$this->Ready` (breaking the `$this` closure cycle).
      $BpClient = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         timeout: 10,
         maxReceiveSize: 2048,
         maxConnections: 1,
      );
      $BpReqA = new EchoRequest;
      $BpReqA->text = str_repeat('M', 1000);
      $BpReqA->count = 400;
      $BpReqB = new EchoRequest;
      $BpReqB->text = 'sib';
      $BpReqB->count = 3;

      $StreamA = $BpClient->open('/rpc.TestService/ServerStream', EchoReply::class, $BpReqA);
      $StreamB = $BpClient->open('/rpc.TestService/ServerStream', EchoReply::class, $BpReqB);

      // Drain sibling Stream B completely FIRST while Stream A sits unread under per-stream flow control
      $sibItems = [];
      while (($Msg = $StreamB->receive()) !== null) {
         $sibItems[] = $Msg->text;
      }

      // Inspect Stream A BEFORE reading it: per-stream backpressure MUST have paused inbound buffering
      $PausedProp = new ReflectionProperty(RPCStream::class, 'inboundPaused');
      $InboundProp = new ReflectionProperty(RPCStream::class, 'inbound');
      $ReadyProp = new ReflectionProperty(RPCStream::class, 'Ready');
      $aPausedBeforeDrain = $PausedProp->getValue($StreamA) === true;
      $aInboundBytesBeforeDrain = strlen((string) $InboundProp->getValue($StreamA));
      $bReadyCleared = $ReadyProp->getValue($StreamB) === null;

      // Now drain ALL 400 messages from Stream A — must succeed with Codes::Ok (zero false ResourceExhausted!)
      $aCount = 0;
      $aFirst = '';
      $aLast = '';
      while (($Msg = $StreamA->receive()) !== null) {
         $aCount++;
         if ($aCount === 1) {
            $aFirst = $Msg->text;
         }
         $aLast = $Msg->text;
      }
      $aReadyCleared = $ReadyProp->getValue($StreamA) === null;
      $BpClient->close();

      // Also pin > 64 KiB single-message ServerStream (2 x 128 KiB messages -> `absorb()` `&& $this->peek()` lets
      // the first message finish across multiple DATA frames before applying per-stream pause)
      $LargeClient = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         timeout: 10,
         maxReceiveSize: 262_144,
         maxConnections: 1,
      );
      $LargeReq = new EchoRequest;
      $LargeReq->text = str_repeat('L', 131_072);
      $LargeReq->count = 2;
      $LargeStream = $LargeClient->open('/rpc.TestService/ServerStream', EchoReply::class, $LargeReq);
      $largeItems = [];
      while (($Msg = $LargeStream->receive()) !== null) {
         $largeItems[] = strlen($Msg->text);
      }
      $LargeClient->close();

      yield assert(
         assertion: $sibItems === ['sib#1', 'sib#2', 'sib#3']
            && $aPausedBeforeDrain === true
            && $aInboundBytesBeforeDrain >= 65_536
            && $aInboundBytesBeforeDrain < 262_144
            && $bReadyCleared === true
            && $aReadyCleared === true
            && $aCount === 400
            && $aFirst === (str_repeat('M', 1000) . '#1')
            && $aLast === (str_repeat('M', 1000) . '#400')
            && $StreamA->Status?->Code === Codes::Ok
            && $largeItems === [131_074, 131_074]
            && $LargeStream->Status?->Code === Codes::Ok,
         description: 'Multiplexed ServerStream actually pauses unread stream HTTP/2 receive window (T1), clears $Ready on settle (PERF-L1), and receives > 64 KiB single messages cleanly (R1-01)'
      );

      // # 7. Raw h2c wire-inspection & fault responder (R1-T2, R1-T3, R1-T4, R1-02, R1-05, R1-09, R1-17, R1-T8)
      $faultSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $fallbacksOk = false;
      $wireAndFaultsOk = false;
      if ($faultSrv !== false) {
         $name = (string) stream_socket_get_name($faultSrv, false);
         $faultPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($faultSrv, 5.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 5);
               @fread($conn, 24);
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $Hpack = new HPACK;
               $buf = '';
               $reqMeta = [];
               $reqBody = [];
               $clientRstCodes = [];
               $floodState = [];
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
                     else if ($type === HTTP2::FRAME_RST_STREAM && $sid > 0 && strlen($payload) === 4) {
                        $clientRstCodes[$sid] = unpack('Ncode', $payload)['code'];
                        unset($floodState[$sid]);
                     }
                     else if ($type === HTTP2::FRAME_WINDOW_UPDATE && $sid > 0 && isSet($floodState[$sid])) {
                        $kind = $floodState[$sid];
                        if ($kind === 'non200') {
                           // Send 2 more 16 KiB chunks after WINDOW_UPDATE (total 96 KiB > 64 KiB cap)
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('E', 16_000))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('E', 16_000))
                           );
                           unset($floodState[$sid]);
                        }
                        else if ($kind === 'wire') {
                           // Send 150 more 256-byte heavily padded frames (1B data + 254B pad) after WINDOW_UPDATE (> 82 KiB maxWireBytes)
                           $wireFrame = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED, $sid, chr(254) . 'A' . str_repeat("\x00", 254));
                           @fwrite($conn, str_repeat($wireFrame, 150));
                           unset($floodState[$sid]);
                        }
                     }
                     else if ($type === HTTP2::FRAME_HEADERS && $sid > 0) {
                        $pairs = $Hpack->decode($payload, 16384) ?? [];
                        $path = '';
                        $hdrs = [];
                        foreach ($pairs as [$k, $v]) {
                           if ($k === ':path') {
                              $path = $v;
                           }
                           else {
                              $hdrs[$k] = $v;
                           }
                        }
                        $reqMeta[$sid] = ['path' => $path, 'hdrs' => $hdrs];
                        $reqBody[$sid] = '';

                        if (substr($path, 0, 11) === '/fault/http') {
                           $code = substr($path, 11);
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                              $sid,
                              HPACK::encode([[':status', $code], ['content-type', 'text/plain']])
                           ));
                        }
                        else if ($path === '/fault/badct') {
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'text/html']])
                           ) . Frame::pack(
                              HTTP2::FRAME_DATA,
                              HTTP2::FLAG_END_STREAM,
                              $sid,
                              '<html>nope</html>'
                           ));
                        }
                        else if ($path === '/fault/truncated') {
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                           ) . Frame::pack(
                              HTTP2::FRAME_DATA,
                              0,
                              $sid,
                              "\x00" . pack('N', 10) . 'abc'
                           ) . Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                              $sid,
                              HPACK::encode([['grpc-status', '0']])
                           ));
                        }
                        else if ($path === '/fault/oversize') {
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                           ) . Frame::pack(
                              HTTP2::FRAME_DATA,
                              0,
                              $sid,
                              "\x00" . pack('N', 500) . str_repeat('X', 200)
                           ));
                        }
                        else if ($path === '/fault/non200-flood') {
                           // R1-02: HTTP 500 with > 64 KiB DATA respecting HTTP/2 flow control (64 KiB now + 32 KiB on WINDOW_UPDATE)
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '500'], ['content-type', 'text/plain']])
                           ));
                           for ($k = 0; $k < 4; $k++) {
                              @fwrite($conn, Frame::pack(HTTP2::FRAME_DATA, 0, $sid, str_repeat('E', 16_000)));
                           }
                           $floodState[$sid] = 'non200';
                        }
                        else if ($path === '/fault/padded-flood') {
                           // R1-15: 65 consecutive padded 0-data frames (16.6 KiB < 64 KiB window) -> Control Flood
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                           ));
                           $padFrame = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED, $sid, chr(255) . str_repeat("\x00", 255));
                           @fwrite($conn, str_repeat($padFrame, 65));
                        }
                        else if ($path === '/fault/wire-flood') {
                           // R1-02: 1-byte DATA + 254-byte padding frames (emptyData=0) exceeding call() maxWireBytes (~82 KiB)
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                           ));
                           $wireFrame = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED, $sid, chr(254) . 'A' . str_repeat("\x00", 254));
                           @fwrite($conn, str_repeat($wireFrame, 240));
                           $floodState[$sid] = 'wire';
                        }
                        else if ($path === '/fault/bad-init-ct') {
                           // R1-09: initial HEADERS only (NO DATA, NO END_STREAM) with invalid content-type
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'text/plain']])
                           ));
                        }
                        else if ($path === '/fault/dup-enc') {
                           // R1-09: initial HEADERS only with duplicate grpc-encoding
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc'], ['grpc-encoding', 'gzip'], ['grpc-encoding', 'identity']])
                           ));
                        }
                        else if ($path === '/fault/bad-init-bin') {
                           // R1-09: initial HEADERS only with invalid base64 -bin metadata
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS,
                              $sid,
                              HPACK::encode([[':status', '200'], ['content-type', 'application/grpc'], ['x-bad-bin', '!!!not-base64!!!']])
                           ));
                        }
                        else if ($path === '/fault/fake-trailers-only') {
                           // R1-17: grpc-status: 0 in initial HEADERS + non-empty DATA + END_STREAM (NO trailing HEADERS)
                           $Reply = new SumReply;
                           $Reply->result = 99;
                           $frame = Wire::pack(ProtobufWire::encode($Reply));
                           @fwrite(
                              $conn,
                              Frame::pack(
                                 HTTP2::FRAME_HEADERS,
                                 HTTP2::FLAG_END_HEADERS,
                                 $sid,
                                 HPACK::encode([[':status', '200'], ['content-type', 'application/grpc'], ['grpc-status', '0']])
                              )
                              . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sid, $frame)
                           );
                        }
                        else if ($path === '/fault/early-no-rst') {
                           // R1-T4 & R1-05: server sends ONLY :status 200 Trailers-Only (NO server RST_STREAM)
                           @fwrite($conn, Frame::pack(
                              HTTP2::FRAME_HEADERS,
                              HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                              $sid,
                              HPACK::encode([
                                 [':status', '200'],
                                 ['content-type', 'application/grpc'],
                                 ['grpc-status', '7'],
                                 ['grpc-message', 'early-no-server-rst'],
                              ])
                           ));
                        }
                        else if ($path === '/inspect/rst-check') {
                           $R = new EchoReply;
                           $R->text = (string) json_encode($clientRstCodes);
                           $frame = Wire::pack(ProtobufWire::encode($R));
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, $frame)
                              . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([['grpc-status', '0']]))
                           );
                        }
                     }
                     else if ($type === HTTP2::FRAME_DATA && $sid > 0 && isSet($reqMeta[$sid])) {
                        $reqBody[$sid] .= $payload;
                        if (($flags & HTTP2::FLAG_END_STREAM) !== 0 && $reqMeta[$sid]['path'] === '/inspect/wire') {
                           $body = $reqBody[$sid];
                           $lpmFlag = strlen($body) >= 1 ? ord($body[0]) : -1;
                           $hdrs = $reqMeta[$sid]['hdrs'];
                           $R = new EchoReply;
                           $R->text = (string) json_encode([
                              'enc' => $hdrs['grpc-encoding'] ?? '',
                              'to' => $hdrs['grpc-timeout'] ?? '',
                              'flag' => $lpmFlag,
                           ]);
                           $rawPb = ProtobufWire::encode($R);
                           $wantRespGzip = ($hdrs['x-resp-gzip'] ?? '') === '1';
                           $respFrame = $wantRespGzip
                              ? ("\x01" . pack('N', strlen((string) gzencode($rawPb))) . (string) gzencode($rawPb))
                              : ("\x00" . pack('N', strlen($rawPb)) . $rawPb);
                           $respHeaders = [[':status', '200'], ['content-type', 'application/grpc']];
                           if ($wantRespGzip || ($hdrs['x-resp-gzip'] ?? '') === 'uncomp') {
                              $respHeaders[] = ['grpc-encoding', 'gzip'];
                           }
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode($respHeaders))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, $respFrame)
                              . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([['grpc-status', '0']]))
                           );
                        }
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($faultSrv);
            exit(0);
         }
         fclose($faultSrv);

         if ($pid > 0) {
            try {
               $FaultClient = new RPC_Client_CLI(
                  URL: "http://127.0.0.1:{$faultPort}",
                  timeout: 3,
                  maxReceiveSize: 256,
                  maxSendSize: 64,
               );

               $expectedMap = [
                  400 => Codes::Internal,
                  401 => Codes::Unauthenticated,
                  403 => Codes::PermissionDenied,
                  404 => Codes::Unimplemented,
                  429 => Codes::Unavailable,
                  502 => Codes::Unavailable,
                  503 => Codes::Unavailable,
                  504 => Codes::Unavailable,
               ];
               $allMapped = true;
               foreach ($expectedMap as $httpCode => $expectedCode) {
                  $got = null;
                  try {
                     $FaultClient->call("/fault/http{$httpCode}", $SumReq, SumReply::class);
                  }
                  catch (Status $Status) {
                     $got = $Status->Code;
                  }
                  if ($got !== $expectedCode) {
                     $allMapped = false;
                     break;
                  }
               }
               $fallbacksOk = $allMapped;

               // R1-T2 & R1-T3: exact wire grpc-encoding, LPM compressed flag (0x01/0x00), and grpc-timeout emission/omission
               $W1 = $FaultClient->call(
                  '/inspect/wire',
                  $SumReq,
                  EchoReply::class,
                  Metadata: (new Metadata)->set('x-resp-gzip', '1'),
                  timeout: 1.5,
                  compress: true,
               );
               $w1Data = json_decode($W1->Message->text, true);

               $W2 = $FaultClient->call(
                  '/inspect/wire',
                  $SumReq,
                  EchoReply::class,
                  Metadata: (new Metadata)->set('x-resp-gzip', 'uncomp'),
                  timeout: 0,
                  compress: false,
               );
               $w2Data = json_decode($W2->Message->text, true);

               $wireInspectOk = is_array($w1Data)
                  && ($w1Data['enc'] ?? '') === 'gzip'
                  && ($w1Data['flag'] ?? -1) === 1
                  && ($w1Data['to'] ?? '') !== ''
                  && is_array($w2Data)
                  && ($w2Data['enc'] ?? null) === ''
                  && ($w2Data['flag'] ?? -1) === 0
                  && ($w2Data['to'] ?? null) === '';

               // Bad Content-Type, truncation, oversized receive/send
               $badCtCode = null;
               try {
                  $FaultClient->call('/fault/badct', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $badCtCode = $Status->Code;
               }
               $truncCode = null;
               try {
                  $FaultClient->open('/fault/truncated', SumReply::class, $SumReq)->receive();
               }
               catch (Status $Status) {
                  $truncCode = $Status->Code;
               }
               $oversizeRecvCode = null;
               try {
                  $FaultClient->open('/fault/oversize', SumReply::class, $SumReq)->receive();
               }
               catch (Status $Status) {
                  $oversizeRecvCode = $Status->Code;
               }
               $BigReq = new EchoRequest;
               $BigReq->text = str_repeat('B', 200);
               $oversizeSendCode = null;
               try {
                  $FaultClient->call('/fault/http200', $BigReq, EchoReply::class);
               }
               catch (Status $Status) {
                  $oversizeSendCode = $Status->Code;
               }

               // R1-02 & R1-15: non-200 >64 KiB DATA flood, padded 0-data Control Flood, and heavily padded maxWireBytes flood on call()
               $non200FloodCode = null;
               try {
                  $FaultClient->open('/fault/non200-flood', SumReply::class, $SumReq)->receive();
               }
               catch (Status $Status) {
                  $non200FloodCode = $Status->Code;
               }
               $paddedFloodCode = null;
               try {
                  $FaultClient->call('/fault/padded-flood', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $paddedFloodCode = $Status->Code;
               }
               $wireFloodCode = null;
               try {
                  $FaultClient->call('/fault/wire-flood', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $wireFloodCode = $Status->Code;
               }

               // R1-09: initial response HEADERS-only errors wake receive() immediately (< 1.0s on 3s timeout)
               $initFastFailOk = true;
               foreach ([
                  '/fault/bad-init-ct' => Codes::Unknown,
                  '/fault/dup-enc' => Codes::Internal,
                  '/fault/bad-init-bin' => Codes::Internal,
               ] as $path => $wantCode) {
                  $st0 = microtime(true);
                  $got = null;
                  try {
                     $FaultClient->open($path, SumReply::class, $SumReq, timeout: 3)->receive();
                  }
                  catch (Status $Status) {
                     $got = $Status->Code;
                  }
                  if ($got !== $wantCode || (microtime(true) - $st0) > 1.0) {
                     $initFastFailOk = false;
                     break;
                  }
               }

               // R1-17: forged grpc-status: 0 in initial HEADERS + DATA without trailing HEADERS rejected on BOTH call() and open()
               $fakeToCall = null;
               try {
                  $FaultClient->call('/fault/fake-trailers-only', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $fakeToCall = $Status->Code;
               }
               $fakeToOpen = null;
               try {
                  $FaultClient->open('/fault/fake-trailers-only', SumReply::class, $SumReq)->wait();
               }
               catch (Status $Status) {
                  $fakeToOpen = $Status->Code;
               }

               // R1-T4 & R1-05: early :status 200 Trailers-Only WITHOUT server RST_STREAM aborts mid-upload with client RST_STREAM(NO_ERROR)
               $EarlyNoRst = $FaultClient->open('/fault/early-no-rst', ChunkSummary::class, timeout: 3);
               $earlySendCode = null;
               try {
                  $EarlyNoRst->receive();
               }
               catch (Status $Status) {
                  $earlySendCode = $Status->Code;
               }
               // Subsequent send() on that early-errored stream must throw canonical Status (PermissionDenied), NOT LogicException!
               $postEarlySendCode = null;
               try {
                  $C = new ChunkRequest;
                  $C->data = 'after-early';
                  $EarlyNoRst->send($C);
               }
               catch (Status $Status) {
                  $postEarlySendCode = $Status->Code;
               }
               $RstReply = $FaultClient->call('/inspect/rst-check', $SumReq, EchoReply::class);
               $rstMap = json_decode($RstReply->Message->text, true);
               $sawNoErrRst = false;
               if (is_array($rstMap)) {
                  foreach ($rstMap as $code) {
                     if ($code === Errors::None->value) {
                        $sawNoErrRst = true;
                        break;
                     }
                  }
               }

               $wireAndFaultsOk = $wireInspectOk
                  && $badCtCode === Codes::Unknown
                  && $truncCode === Codes::Internal
                  && $oversizeRecvCode === Codes::ResourceExhausted
                  && $oversizeSendCode === Codes::ResourceExhausted
                  && $non200FloodCode === Codes::Unknown
                  && $paddedFloodCode === Codes::ResourceExhausted
                  && $wireFloodCode === Codes::ResourceExhausted
                  && $initFastFailOk
                  && $fakeToCall === Codes::Unknown
                  && $fakeToOpen === Codes::Unknown
                  && $earlySendCode === Codes::PermissionDenied
                  && $postEarlySendCode === Codes::PermissionDenied
                  && $sawNoErrRst;

               $FaultClient->close();
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $st);
            }
         }
      }

      yield assert(
         assertion: $fallbacksOk && $wireAndFaultsOk,
         description: 'HTTP->gRPC fallbacks, wire gzip/LPM/timeout inspection, non-200/padded floods, fast-fail headers, R1-17 & early RST_STREAM(NO_ERROR) work'
      );
   }
);
