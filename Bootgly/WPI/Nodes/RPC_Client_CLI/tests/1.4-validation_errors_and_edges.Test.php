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


use const PHP_INT_MAX;
use const SIGKILL;
use function assert;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function json_decode;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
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
use function usleep;
use ErrorException;
use InvalidArgumentException;
use LogicException;
use ReflectionMethod;
use ReflectionProperty;
use stdClass;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header as ClientHeader;
use Bootgly\WPI\Nodes\RPC_Client_CLI;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Stream;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkSummary;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumRequest;


return new Test(
   description: 'RPC_Client_CLI validation, error edges, resolveLiterals, close(), token/reserved stripping, R1-04/05/06/10 & unary framing',
   test: function () {
      $SumReq = new SumRequest;
      $SumReq->a = 3;
      $SumReq->b = 4;

      // # 1. Constructor validation branches + method & response-class validation branches
      $ctorCases = [
         static fn (): RPC_Client_CLI => new RPC_Client_CLI('ftp://127.0.0.1:8120'),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI('http:///no-host'),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI(Harness::URL_H2C, timeout: -1),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI(Harness::URL_H2C, connectTimeout: 0),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI(Harness::URL_H2C, maxReceiveSize: -1),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI(Harness::URL_H2C, maxSendSize: -1),
         static fn (): RPC_Client_CLI => new RPC_Client_CLI(Harness::URL_H2C, maxConnections: 0),
      ];
      $ctorAllRejected = true;
      foreach ($ctorCases as $case) {
         $caught = false;
         try {
            $case();
         }
         catch (InvalidArgumentException) {
            $caught = true;
         }
         if ($caught === false) {
            $ctorAllRejected = false;
            break;
         }
      }

      $ValClient = new RPC_Client_CLI(Harness::URL_H2C);
      $badMethods = [
         '',
         'NoSlash/Method',
         '/OnlyOne',
         '/Too/Many/Parts',
         '//EmptyService',
         '/EmptyMethod/',
         '/Bad Space/Method',
         '/Svc/Meth?q=1',
         '/Svc/Meth#frag',
         "/Svc/Ctrl\x07",
      ];
      $methodsAllRejected = true;
      foreach ($badMethods as $bad) {
         $c1 = false;
         $c2 = false;
         try {
            $ValClient->call($bad, $SumReq, SumReply::class);
         }
         catch (InvalidArgumentException) {
            $c1 = true;
         }
         try {
            $ValClient->open($bad, SumReply::class, $SumReq);
         }
         catch (InvalidArgumentException) {
            $c2 = true;
         }
         if ($c1 === false || $c2 === false) {
            $methodsAllRejected = false;
            break;
         }
      }

      $badRespRejected = false;
      try {
         /** @phpstan-ignore argument.type (intentional invalid response class) */
         $ValClient->call('/rpc.TestService/GetSum', $SumReq, stdClass::class);
      }
      catch (InvalidArgumentException) {
         $badRespRejected = true;
      }
      $ValClient->close();

      yield assert(
         assertion: $ctorAllRejected && $methodsAllRejected && $badRespRejected,
         description: 'Constructor, method-path, and response-class validation reject all malformed inputs with InvalidArgumentException'
      );

      // # 2. resolveLiterals: true invokes Resolution on literal IP + close() cancels all active open streams
      $literalCalls = [];
      $LitClient = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         Resolution: static function (string $host, mixed $Wait, mixed $limit, mixed $Event, int $port) use (&$literalCalls): array {
            $literalCalls[] = "{$host}:{$port}";

            return ['127.0.0.1'];
         },
         resolveLiterals: true,
      );
      $LitReply = $LitClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);

      // Open 3 live streams, then call $LitClient->close(): all 3 must become cancelled
      $SlowReq = new EchoRequest;
      $SlowReq->text = 'bulk-close';
      $SlowReq->delay = 1500;
      $sA = $LitClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $SlowReq, timeout: 5);
      $sB = $LitClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $SlowReq, timeout: 5);
      $sC = $LitClient->open('/rpc.TestService/ClientStream', ChunkSummary::class, timeout: 5);
      $LitClient->close();

      yield assert(
         assertion: $LitReply->Message->result === 7
            && $literalCalls === ['127.0.0.1:' . Harness::PORT_H2C]
            && $sA->cancelled === true
            && $sB->cancelled === true
            && $sC->cancelled === true,
         description: 'resolveLiterals=true invokes Resolution on literal IPs and close() cancels every active open stream'
      );

      // # 3. R1-06: $Token() validation rejects CTL/space/CRLF without echoing token + reserved grpc-* metadata stripped in prepare()
      $badTokens = [
         "tok\r\nInject: 1",
         ' leading',
         'trailing ',
         'has space',
         "ctrl\x01tok",
      ];
      $tokenChecksOk = true;
      foreach ($badTokens as $badTok) {
         $BadTokClient = new RPC_Client_CLI(
            URL: Harness::URL_H2C,
            Token: static fn (): string => $badTok,
         );
         $gotStatus = null;
         try {
            $BadTokClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
         }
         catch (Status $Status) {
            $gotStatus = $Status;
         }
         $BadTokClient->close();

         if (
            $gotStatus === null
            || $gotStatus->Code !== Codes::InvalidArgument
            || str_contains($gotStatus->detail, $badTok)
         ) {
            $tokenChecksOk = false;
            break;
         }
      }

      // Reserved `grpc-*` headers imported with `reserved: true` must be stripped by prepare()
      // (grpc-timeout: 1n would expire immediately if NOT stripped; x-tag must still reach EchoMeta!)
      $ReservedMeta = Metadata::import([
         'grpc-timeout' => '1n',
         'grpc-encoding' => 'bogus-codec',
         'x-tag' => 'survived',
      ], reserved: true);
      $ResClient = new RPC_Client_CLI(URL: Harness::URL_H2C, timeout: 5);
      $ResEcho = new EchoRequest;
      $ResEcho->text = 'reserved-strip';
      $ResReply = $ResClient->call('/rpc.TestService/EchoMeta', $ResEcho, EchoReply::class, Metadata: $ReservedMeta);
      $ResClient->close();

      yield assert(
         assertion: $tokenChecksOk
            && str_contains($ResReply->Message->text, '"survived"'),
         description: 'Invalid $Token values throw InvalidArgument without echoing secrets and reserved grpc-* metadata is stripped'
      );

      // # 4. R1-05: Stream::send() throws canonical Status after cancel/expire/dial-fail, LogicException on unary/after finish(),
      //      and ResourceExhausted on maxSendSize; finish() is idempotent
      $EdgeClient = new RPC_Client_CLI(URL: Harness::URL_H2C, maxSendSize: 32);

      // (a) send() on unary-opened stream -> LogicException
      $unaryStream = $EdgeClient->open('/rpc.TestService/GetSum', SumReply::class, $SumReq);
      $sendUnaryThrew = false;
      try {
         $unaryStream->send($SumReq);
      }
      catch (LogicException) {
         $sendUnaryThrew = true;
      }
      $unaryStream->wait();

      // (b) send() after explicit finish() -> LogicException; finish() idempotent
      $finStream = $EdgeClient->open('/rpc.TestService/ClientStream', ChunkSummary::class);
      $finStream->finish();
      $finStream->finish();
      $sendAfterFinishLogic = false;
      try {
         $Chunk = new ChunkRequest;
         $Chunk->data = 'late';
         $finStream->send($Chunk);
      }
      catch (LogicException) {
         $sendAfterFinishLogic = true;
      }
      $finReply = $finStream->wait();

      // (c) send() exceeding maxSendSize -> Status(Codes::ResourceExhausted)
      $bigStream = $EdgeClient->open('/rpc.TestService/ClientStream', ChunkSummary::class);
      $oversizeCode = null;
      try {
         $BigChunk = new ChunkRequest;
         $BigChunk->data = str_repeat('Z', 100);
         $bigStream->send($BigChunk);
      }
      catch (Status $Status) {
         $oversizeCode = $Status->Code;
      }
      $bigStream->cancel();

      // (d) send() after cancel() -> Status(Codes::Cancelled) (NOT LogicException!)
      $canStream = $EdgeClient->open('/rpc.TestService/ClientStream', ChunkSummary::class);
      $canStream->cancel();
      $sendAfterCancelCode = null;
      try {
         $C = new ChunkRequest;
         $C->data = 'x';
         $canStream->send($C);
      }
      catch (Status $Status) {
         $sendAfterCancelCode = $Status->Code;
      }

      // (e) send() after deadline expiry -> Status(Codes::DeadlineExceeded) (NOT LogicException!)
      $expStream = $EdgeClient->open('/rpc.TestService/ClientStream', ChunkSummary::class, timeout: 0.04);
      usleep(70_000);
      $sendAfterExpireCode = null;
      try {
         $C = new ChunkRequest;
         $C->data = 'x';
         $expStream->send($C);
      }
      catch (Status $Status) {
         $sendAfterExpireCode = $Status->Code;
      }
      $EdgeClient->close();

      // (f) send() after dial failure -> Status(Codes::Unavailable) (NOT LogicException!)
      $DeadClient = new RPC_Client_CLI(URL: 'http://127.0.0.1:1', timeout: 2, connectTimeout: 1);
      $deadStream = $DeadClient->open('/rpc.TestService/ClientStream', ChunkSummary::class);
      $sendAfterDialCode = null;
      try {
         $C = new ChunkRequest;
         $C->data = 'x';
         $deadStream->send($C);
      }
      catch (Status $Status) {
         $sendAfterDialCode = $Status->Code;
      }
      $DeadClient->close();

      yield assert(
         assertion: $sendUnaryThrew
            && $sendAfterFinishLogic
            && $finReply->Message->count === 0
            && $oversizeCode === Codes::ResourceExhausted
            && $sendAfterCancelCode === Codes::Cancelled
            && $sendAfterExpireCode === Codes::DeadlineExceeded
            && $sendAfterDialCode === Codes::Unavailable,
         description: 'Stream::send() enforces LogicException for misuse and canonical Status for cancel, expire, dial-fail, and maxSendSize'
      );

      // # 5. R1-04: Stream::expire() on already-completed wire reply preserves Codes::Ok reply instead of wiping it
      $RaceClient = new RPC_Client_CLI(URL: Harness::URL_H2C, timeout: 5);
      $RaceStream = $RaceClient->open('/rpc.TestService/GetSum', SumReply::class, $SumReq, timeout: 5);
      // Wait briefly so the tiny GetSum reply completes on the loopback socket before we read it
      usleep(40_000);
      // Drive one non-blocking service pass so the HTTP response finishes on the wire while Stream is not yet consumed
      $RaceClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
      // Now invoke private Stream::expire() simulating a deadline timer firing after wire completion
      $ExpireMethod = new ReflectionMethod(Stream::class, 'expire');
      $ExpireMethod->invoke($RaceStream);
      $RaceReply = $RaceStream->wait();
      $RaceClient->close();

      yield assert(
         assertion: $RaceReply->Status->Code === Codes::Ok && $RaceReply->Message->result === 7,
         description: 'Stream::expire() firing after wire completion preserves the Codes::Ok reply (R1-04)'
      );

      // # 6. R1-10: pre-connect RPC deadline expiry maps to Codes::DeadlineExceeded (both call() and open())
      //      Use a delayed Resolution callback that exceeds the short RPC timeout before dialing finishes
      $SlowResClient = new RPC_Client_CLI(
         URL: 'http://slow-dns.internal:' . Harness::PORT_H2C,
         timeout: 0.05,
         connectTimeout: 2,
         Resolution: static function (string $host, mixed $Wait, mixed $limit, mixed $Event, int $port): array {
            usleep(80_000);

            return [];
         },
      );
      $preDialCallCode = null;
      try {
         $SlowResClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class, timeout: 0.05);
      }
      catch (Status $Status) {
         $preDialCallCode = $Status->Code;
      }
      $preDialOpenCode = null;
      try {
         $SlowResClient->open('/rpc.TestService/GetSum', SumReply::class, $SumReq, timeout: 0.05)->wait();
      }
      catch (Status $Status) {
         $preDialOpenCode = $Status->Code;
      }
      $SlowResClient->close();

      // R2-05 (R3-T1): queued async promote() dial failing past $this->deadline reaches Stream::settle()
      //                and maps to Codes::DeadlineExceeded (NOT Codes::Unavailable)
      $asyncDialSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $asyncDialDeadlineOk = false;
      if ($asyncDialSrv !== false) {
         $name = (string) stream_socket_get_name($asyncDialSrv, false);
         $asyncPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($asyncDialSrv, 3.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 2);
               $pre = '';
               while (strlen($pre) < 24) {
                  $c = @fread($conn, 24 - strlen($pre));
                  if ($c === '' || $c === false) {
                     break;
                  }
                  $pre .= $c;
               }
               // Advertise MAX_CONCURRENT_STREAMS = 1, answer /rpc/Cap1 so client applies capacity=1, then close on /rpc/Hold
               $Settings = new Settings;
               $Settings->streams = 1;
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $Settings->pack()));
               $Hpack = new HPACK;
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
                        if ($path === '/rpc/Cap1') {
                           @fwrite(
                              $conn,
                              Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sid, HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']]))
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, Wire::pack(''))
                              . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([['grpc-status', '0']]))
                           );
                        }
                        else if ($path === '/rpc/Hold') {
                           usleep(35_000);
                           break 2;
                        }
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($asyncDialSrv);
            exit(0);
         }
         fclose($asyncDialSrv);

         if ($pid > 0) {
            try {
               $resAttempt = 0;
               $AsyncResClient = new RPC_Client_CLI(
                  URL: "http://async-dial.internal:{$asyncPort}",
                  timeout: 5,
                  connectTimeout: 2,
                  Resolution: static function (string $host, mixed $Wait, mixed $limit, mixed $Event, int $port) use (&$resAttempt): array {
                     $resAttempt++;
                     if ($resAttempt === 1) {
                        return ['127.0.0.1'];
                     }
                     // On queued promote() dial #2: block past S2's 100ms deadline (EINTR-safe loop), then return [] (Connection Failed)
                     $until = (int) hrtime(true) + 130_000_000;
                     while ((int) hrtime(true) < $until) {
                        usleep(10_000);
                     }

                     return [];
                  },
                  maxConnections: 1,
               );
               // Warm connection so peer SETTINGS(MAX_CONCURRENT_STREAMS=1) takes effect on Pool
               $AsyncResClient->call('/rpc/Cap1', $SumReq, SumReply::class);
               // S1 occupies the sole h2 connection slot; S2 queues behind S1 (does NOT fail in __construct())
               $S1 = $AsyncResClient->open('/rpc/Hold', SumReply::class, $SumReq, timeout: 5);
               $S2 = $AsyncResClient->open('/rpc/Queued', SumReply::class, $SumReq, timeout: 0.10);
               $s2Code = null;
               try {
                  $S2->wait();
               }
               catch (Status $Status) {
                  $s2Code = $Status->Code;
               }
               $S1->cancel();
               $AsyncResClient->close();
               $asyncDialDeadlineOk = $resAttempt >= 2 && $s2Code === Codes::DeadlineExceeded;
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $st);
            }
         }
      }

      yield assert(
         assertion: $preDialCallCode === Codes::DeadlineExceeded
            && $preDialOpenCode === Codes::DeadlineExceeded
            && $asyncDialDeadlineOk,
         description: 'Pre-connect RPC deadline expiry maps cleanly to Codes::DeadlineExceeded on call(), open(), and async queued promote() dial (R1-10 & R2-05)'
      );

      // # 7. Unary cardinality errors (0 messages on OK, 2 messages on OK) in both call() and open()->wait()
      $cardSrv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
      $cardOk = false;
      if ($cardSrv !== false) {
         $name = (string) stream_socket_get_name($cardSrv, false);
         $cardPort = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($cardSrv, 5.0);
            if ($conn !== false) {
               stream_set_blocking($conn, true);
               stream_set_timeout($conn, 5);
               @fread($conn, 24);
               @fwrite($conn, Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
               $Hpack = new HPACK;
               $buf = '';
               while (true) {
                  $c = @fread($conn, 8192);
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
                        if ($path === '/card/zero') {
                           @fwrite(
                              $conn,
                              Frame::pack(
                                 HTTP2::FRAME_HEADERS,
                                 HTTP2::FLAG_END_HEADERS,
                                 $sid,
                                 HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                              )
                              . Frame::pack(
                                 HTTP2::FRAME_HEADERS,
                                 HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                                 $sid,
                                 HPACK::encode([['grpc-status', '0']])
                              )
                           );
                        }
                        else if ($path === '/card/two') {
                           $oneFrame = Wire::pack('');
                           @fwrite(
                              $conn,
                              Frame::pack(
                                 HTTP2::FRAME_HEADERS,
                                 HTTP2::FLAG_END_HEADERS,
                                 $sid,
                                 HPACK::encode([[':status', '200'], ['content-type', 'application/grpc']])
                              )
                              . Frame::pack(HTTP2::FRAME_DATA, 0, $sid, $oneFrame . $oneFrame)
                              . Frame::pack(
                                 HTTP2::FRAME_HEADERS,
                                 HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
                                 $sid,
                                 HPACK::encode([['grpc-status', '0']])
                              )
                           );
                        }
                     }
                  }
               }
               @fclose($conn);
            }
            @fclose($cardSrv);
            exit(0);
         }
         fclose($cardSrv);

         if ($pid > 0) {
            try {
               $CardClient = new RPC_Client_CLI("http://127.0.0.1:{$cardPort}", timeout: 3);
               $zCall = null;
               try {
                  $CardClient->call('/card/zero', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $zCall = $Status->Code;
               }
               $zWait = null;
               try {
                  $CardClient->open('/card/zero', SumReply::class, $SumReq)->wait();
               }
               catch (Status $Status) {
                  $zWait = $Status->Code;
               }
               $tCall = null;
               try {
                  $CardClient->call('/card/two', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $tCall = $Status->Code;
               }
               $tWait = null;
               try {
                  $CardClient->open('/card/two', SumReply::class, $SumReq)->wait();
               }
               catch (Status $Status) {
                  $tWait = $Status->Code;
               }
               $CardClient->close();

               $cardOk = $zCall === Codes::Internal
                  && $zWait === Codes::Internal
                  && $tCall === Codes::Internal
                  && $tWait === Codes::Internal;
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $st);
            }
         }
      }

      yield assert(
         assertion: $cardOk,
         description: 'Unary 0-message and 2-message OK responses fail with Codes::Internal on both call() and open()->wait()'
      );

      // # 8. maxReceiveSize: PHP_INT_MAX overflow clamp & post-throw maxResponseBytes/maxWireBytes restoration on call()
      $ClampClient = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         timeout: 5,
         maxReceiveSize: PHP_INT_MAX,
      );
      $ClampReply = $ClampClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);

      // Trigger a throwing call() and verify underlying HTTP_Client_CLI limits are cleanly restored to 0
      $ErrReq = new EchoRequest;
      $ErrReq->text = 'restore-limits';
      $ErrReq->errorCode = Codes::PermissionDenied->value;
      $errCaught = false;
      try {
         $ClampClient->call('/rpc.TestService/ErrorUnary', $ErrReq, EchoReply::class);
      }
      catch (Status) {
         $errCaught = true;
      }
      $ClientProp = new ReflectionProperty(RPC_Client_CLI::class, 'Client');
      $InnerClient = $ClientProp->getValue($ClampClient);
      $limitsRestored = $InnerClient !== null
         && $InnerClient->maxResponseBytes === 0
         && $InnerClient->maxWireBytes === 0;
      $ClampClient->close();

      yield assert(
         assertion: $ClampReply->Message->result === 7
            && $errCaught
            && $limitsRestored,
         description: 'maxReceiveSize=PHP_INT_MAX clamps cleanly without overflow and call() restores maxResponseBytes/maxWireBytes after throwing'
      );

      // # 9. M2 (D33): Valid all-digit gRPC Metadata keys ('123', '456-bin') round-trip cleanly with zero PHP warnings
      $NumMeta = (new Metadata)
         ->set('123', 'abc')
         ->set('456-bin', "\x01\x02");
      $NumEcho = new EchoRequest;
      $NumEcho->text = 'numeric-meta';
      $NumClient = new RPC_Client_CLI(URL: Harness::URL_H2C, timeout: 5);
      $numWarnings = 0;
      set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$numWarnings): never {
         $numWarnings++;
         throw new ErrorException($message, 0, $severity, $file, $line);
      });
      $numCallDecoded = null;
      $numOpenDecoded = null;
      $headerApplyOk = false;
      try {
         $NumCallReply = $NumClient->call('/rpc.TestService/EchoMeta', $NumEcho, EchoReply::class, Metadata: $NumMeta);
         $numCallDecoded = json_decode($NumCallReply->Message->text, true);

         $NumOpenReply = $NumClient->open('/rpc.TestService/EchoMeta', EchoReply::class, $NumEcho, $NumMeta)->wait();
         $numOpenDecoded = json_decode($NumOpenReply->Message->text, true);

         $Hdr = new ClientHeader;
         $Hdr->apply(['123' => 'abc', '456-bin' => 'AQI=']);
         $headerApplyOk = $Hdr->get('123') === 'abc'
            && $Hdr->get('456-bin') === 'AQI='
            && str_contains($Hdr->build(), "123: abc\r\n");
      }
      finally {
         restore_error_handler();
         $NumClient->close();
      }

      yield assert(
         assertion: $numWarnings === 0
            && ($numCallDecoded['num'] ?? null) === 'abc'
            && ($numCallDecoded['numBin'] ?? null) === '0102'
            && ($numOpenDecoded['num'] ?? null) === 'abc'
            && ($numOpenDecoded['numBin'] ?? null) === '0102'
            && $headerApplyOk,
         description: 'M2: All-digit ASCII (123) and binary (456-bin) gRPC Metadata keys round-trip via call(), open(), and Header::apply() with zero PHP warnings'
      );
   }
);
