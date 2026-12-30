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


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use const SIGKILL;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function assert;
use function base64_encode;
use function count;
use function escapeshellarg;
use function fclose;
use function fwrite;
use function ob_get_clean;
use function ob_start;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function print_r;
use function proc_close;
use function proc_open;
use function rtrim;
use function sha1;
use function str_contains;
use function stream_context_create;
use function stream_get_contents;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strrpos;
use function substr;
use function var_dump;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs as HTTPConfigs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Guard;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request as HTTPRequest;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Raw\Header as HTTPReqHeader;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as HTTPResponse;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Raw\Header as HTTPResHeader;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session as HTTPSession;
use Bootgly\WPI\Nodes\RPC_Client_CLI;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\ChunkSummary;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\SumRequest;


return new Test(
   description: 'RPC_Client_CLI TLS ALPN h2, 20-way multiplexing on 1 connection, per-call deadline/cancel isolation, Guard/Resolution & redaction',
   test: function () {
      Harness::control('/test/reset');

      // # 1. TLS (ALPN h2) full 4 call cardinalities + metadata + gzip
      $TlsClient = new RPC_Client_CLI(
         URL: Harness::URL_TLS,
         secure: Harness::secure(),
      );

      $SumReq = new SumRequest;
      $SumReq->a = 11;
      $SumReq->b = 31;
      $tlsUnary = $TlsClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);

      $SsReq = new EchoRequest;
      $SsReq->text = 'tls';
      $SsReq->count = 3;
      $TlsSs = $TlsClient->open('/rpc.TestService/ServerStream', EchoReply::class, $SsReq);
      $tlsSsItems = [];
      while (($M = $TlsSs->receive()) !== null) {
         $tlsSsItems[] = $M->text;
      }

      $TlsCs = $TlsClient->open('/rpc.TestService/ClientStream', ChunkSummary::class, compress: true);
      $acc = '';
      foreach (['t1', 't2'] as $i => $d) {
         $C = new ChunkRequest;
         $C->data = $d;
         $C->seq = $i + 1;
         $TlsCs->send($C);
         $acc .= ($i + 1) . ":{$d}|";
      }
      $tlsCsReply = $TlsCs->wait();

      $TlsBidi = $TlsClient->open('/rpc.TestService/BidiStream', EchoReply::class);
      $tlsPongs = [];
      foreach (['a', 'b'] as $w) {
         $R = new EchoRequest;
         $R->text = $w;
         $TlsBidi->send($R);
         $tlsPongs[] = $TlsBidi->receive()?->text;
      }
      $TlsBidi->finish();
      $tlsBidiEof = $TlsBidi->receive() === null;

      yield assert(
         assertion: $tlsUnary->Message->result === 42
            && $tlsSsItems === ['tls#1', 'tls#2', 'tls#3']
            && $tlsCsReply->Message->count === 2
            && $tlsCsReply->Message->digest === sha1($acc)
            && $tlsPongs === ['pong:a', 'pong:b']
            && $tlsBidiEof,
         description: 'TLS ALPN h2 supports Unary, ServerStream, ClientStream, and BidiStream'
      );

      // # 2. 20 concurrent multiplexed streams over ONE HTTP/2 connection (both h2c and TLS h2)
      $H2cClient = new RPC_Client_CLI(URL: Harness::URL_H2C, maxConnections: 1);

      $h2cStreams = [];
      $h2cMeta = (new Metadata)->set('x-batch-id', 'mpx-h2c-20');
      for ($i = 0; $i < 20; $i++) {
         $Req = new EchoRequest;
         $Req->text = "h{$i}";
         $Req->delay = 30;
         $h2cStreams[$i] = $H2cClient->open('/rpc.TestService/ConnInfo', EchoReply::class, $Req, $h2cMeta);
      }
      $InlineSum = $H2cClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
      $h2cPorts = [];
      $h2cOk = true;
      foreach ($h2cStreams as $i => $Stream) {
         $Rep = $Stream->wait();
         if ($Rep->Message->text !== "h{$i}") {
            $h2cOk = false;
         }
         $h2cPorts[$Rep->Message->index] = true;
      }
      $PostSum = $H2cClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);

      $tlsStreams = [];
      $tlsMeta = (new Metadata)->set('x-batch-id', 'mpx-tls-20');
      for ($i = 0; $i < 20; $i++) {
         $Req = new EchoRequest;
         $Req->text = "s{$i}";
         $Req->delay = 30;
         $tlsStreams[$i] = $TlsClient->open('/rpc.TestService/ConnInfo', EchoReply::class, $Req, $tlsMeta);
      }
      $tlsPorts = [];
      $tlsOk = true;
      foreach ($tlsStreams as $i => $Stream) {
         $Rep = $Stream->wait();
         if ($Rep->Message->text !== "s{$i}") {
            $tlsOk = false;
         }
         $tlsPorts[$Rep->Message->index] = true;
      }

      $metrics = Harness::measure();

      yield assert(
         assertion: $h2cOk
            && $InlineSum->Message->result === 42
            && $PostSum->Message->result === 42
            && count($h2cPorts) === 1
            && ($metrics['batches']['mpx-h2c-20'] ?? 0) === 1
            && $tlsOk
            && count($tlsPorts) === 1
            && ($metrics['batches']['mpx-tls-20'] ?? 0) === 1,
         description: '20 concurrent multiplexed streams (plus interleaved unary call()) travel over exactly 1 HTTP/2 connection (h2c and TLS)'
      );

      // # 3. Per-call deadline (DEADLINE_EXCEEDED) & per-call cancel() (CANCELLED) leave sibling streams untouched
      //      AND propagate cancellation to server (slowCancelled === 2 && slowCompleted === 2), plus buffered unary call() timeout (R1-T3)
      Harness::control('/test/reset');

      $FastReq = new EchoRequest;
      $FastReq->text = 'sibling-ok';
      $FastReq->delay = 160;

      $SlowReq = new EchoRequest;
      $SlowReq->text = 'will-timeout';
      $SlowReq->delay = 1500;

      $CancelReq = new EchoRequest;
      $CancelReq->text = 'will-cancel';
      $CancelReq->delay = 1500;

      $SibA = $H2cClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $FastReq, timeout: 5);
      $Timed = $H2cClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $SlowReq, timeout: 0.08);
      $Cancelled = $H2cClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $CancelReq, timeout: 5);
      $SibB = $H2cClient->open('/rpc.TestService/SlowUnary', EchoReply::class, $FastReq, timeout: 5);

      $didCancel = $Cancelled->cancel();
      $secondCancel = $Cancelled->cancel();

      $timedCode = null;
      try {
         $Timed->wait();
      }
      catch (Status $Status) {
         $timedCode = $Status->Code;
      }

      $cancelCode = null;
      try {
         $Cancelled->receive();
      }
      catch (Status $Status) {
         $cancelCode = $Status->Code;
      }

      $sibAReply = $SibA->wait();
      $sibBReply = $SibB->wait();

      // Poll server-side cancellation metrics (both Timed and Cancelled propagated cancellation cleanly!)
      $cancelMetrics = Harness::poll(
         static fn (): array => Harness::measure(),
         static fn (array $m): bool => ($m['slowCancelled'] ?? 0) === 2 && ($m['slowCompleted'] ?? 0) === 2,
         timeout: 3.0,
      );

      // Also verify buffered unary call(..., timeout: 0.08) deadline expiry
      $bufferedTimeoutCode = null;
      try {
         $H2cClient->call('/rpc.TestService/SlowUnary', $SlowReq, EchoReply::class, timeout: 0.08);
      }
      catch (Status $Status) {
         $bufferedTimeoutCode = $Status->Code;
      }

      yield assert(
         assertion: $didCancel === true
            && $secondCancel === false
            && $timedCode === Codes::DeadlineExceeded
            && $cancelCode === Codes::Cancelled
            && $sibAReply->Message->text === 'done:sibling-ok'
            && $sibBReply->Message->text === 'done:sibling-ok'
            && ($cancelMetrics['slowCancelled'] ?? 0) === 2
            && ($cancelMetrics['slowCompleted'] ?? 0) === 2
            && $bufferedTimeoutCode === Codes::DeadlineExceeded,
         description: 'Per-call deadline/cancel isolate cleanly, propagate to server (2 cancelled, 2 completed), and buffered unary call() enforces deadline'
      );

      $H2cClient->close();
      $TlsClient->close();

      // # 4. Strict HTTP/2 enforcement: TLS HTTP/1.1-only server refused cleanly (never downgrades)
      $ctx = stream_context_create([
         'ssl' => [
            'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
            'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
            'verify_peer' => false,
            'alpn_protocols' => 'http/1.1',
         ],
      ]);
      $h1Srv = @stream_socket_server('ssl://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
      $alpnRefused = false;
      if ($h1Srv !== false) {
         $name = (string) stream_socket_get_name($h1Srv, false);
         $h1Port = (int) substr($name, (int) strrpos($name, ':') + 1);
         $pid = pcntl_fork();
         if ($pid === 0) {
            $conn = @stream_socket_accept($h1Srv, 3.0);
            if ($conn !== false) {
               @fwrite($conn, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK");
               @fclose($conn);
            }
            @fclose($h1Srv);
            exit(0);
         }
         fclose($h1Srv);

         if ($pid > 0) {
            try {
               $StrictClient = new RPC_Client_CLI(
                  URL: "https://127.0.0.1:{$h1Port}",
                  timeout: 3,
                  connectTimeout: 3,
                  secure: Harness::secure(),
               );
               $strictCode = null;
               try {
                  $StrictClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
               }
               catch (Status $Status) {
                  $strictCode = $Status->Code;
               }
               $StrictClient->close();

               $alpnRefused = $strictCode === Codes::Unavailable;
            }
            finally {
               posix_kill($pid, SIGKILL);
               pcntl_waitpid($pid, $st);
            }
         }
      }

      // # 5. Guard SSRF refusal + custom Resolution enforcement
      $GuardedClient = new RPC_Client_CLI(
         URL: Harness::URL_H2C,
         Guard: new Guard,
         timeout: 3,
      );
      $guardCode = null;
      try {
         $GuardedClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
      }
      catch (Status $Status) {
         $guardCode = $Status->Code;
      }
      $GuardedClient->close();

      $resolvedHosts = [];
      $CustomResClient = new RPC_Client_CLI(
         URL: 'http://rpc-alias.internal:' . Harness::PORT_H2C,
         Resolution: static function (string $host, mixed $Wait, mixed $limit, mixed $Event, int $port) use (&$resolvedHosts): array {
            $resolvedHosts[] = "{$host}:{$port}";

            return ['127.0.0.1'];
         },
      );
      $AliasReply = $CustomResClient->call('/rpc.TestService/GetSum', $SumReq, SumReply::class);
      $CustomResClient->close();

      yield assert(
         assertion: $alpnRefused
            && $guardCode === Codes::Unavailable
            && $AliasReply->Message->result === 42
            && $resolvedHosts === ['rpc-alias.internal:' . Harness::PORT_H2C],
         description: 'Strict TLS ALPN h2 refusal, Guard SSRF blocking, and custom Resolution enforcement work cleanly'
      );

      // # 6. R1-03 & R1-T5: Full Redactable / #[Secret] dump proof (var_dump, print_r, Dumper) across ALL 6 HTTP_Client_CLI
      //      classes + RPC_Client_CLI + Stream + Reply (asserting BOTH raw & base64 -bin, ASCII metadata & payloads absent!)
      //      + real subprocess zend.exception_ignore_args=0 trace redaction across call/open/decode/send/Request::__invoke/$Receive
      $urlSecret = 'URL_PASS_998877';
      $tokSecret = 'BEARER_SECRET_665544';
      $tlsPass = 'TLS_PASS_443322';
      $binSecret = 'BIN_RAW_SECRET_112233';
      $binB64 = base64_encode($binSecret);
      $binB64Unpadded = rtrim($binB64, '=');
      $asciiSecret = 'CUSTOM_ASCII_HEADER_554433';
      $payloadSecret = 'PROTO_PAYLOAD_SECRET_776655';

      $Dumper = new Dumper('plain');
      $Dumper->depth = 32;
      $Dumper->strings = 1_000_000;
      $Dumper->items = 10_000;
      $dumpAll = static function (object $Obj) use ($Dumper): string {
         ob_start();
         var_dump($Obj);
         $vd = (string) ob_get_clean();

         return $vd . "\n" . print_r($Obj, true) . "\n" . $Dumper->dump($Obj);
      };

      // (a) Populate all 6 HTTP_Client_CLI classes with -bin headers/trailers and verify zero leakage
      $HReqHdr = new HTTPReqHeader;
      $HReqHdr->set('x-secret-bin', $binB64Unpadded);
      $HReqHdr->build();
      $HResHdr = new HTTPResHeader;
      $HResHdr->define("content-type: application/grpc\r\nx-secret-bin: {$binB64Unpadded}");
      $HResHdr->build();
      $HReq = new HTTPRequest;
      $HReq('POST', '/svc/Call', ['x-secret-bin' => $binB64Unpadded]);
      $HRes = new HTTPResponse;
      $HRes->Header->define("content-type: application/grpc\r\nx-secret-bin: {$binB64Unpadded}");
      $HRes->attach(['x-trail-bin' => $binB64Unpadded]);
      $HSess = new HTTPSession;
      $HSess->open('POST', 'https', 'example.test', '/svc/Call', ['x-secret-bin' => $binB64Unpadded]);
      $HCli = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
      $HCli->configure(new HTTPConfigs(host: '127.0.0.1', port: 1, secure: ['passphrase' => $tlsPass]));

      $httpDumps = $dumpAll($HReqHdr)
         . $dumpAll($HResHdr)
         . $dumpAll($HReq)
         . $dumpAll($HRes)
         . $dumpAll($HSess)
         . $dumpAll($HCli);

      $httpBinSafe = str_contains($httpDumps, $binB64Unpadded) === false
         && str_contains($httpDumps, $binB64) === false
         && str_contains($httpDumps, $tlsPass) === false;

      // (b) Live RPC_Client_CLI + Stream + Reply populated with custom ASCII + -bin + payload bytes
      $SecretClient = new RPC_Client_CLI(
         URL: "https://alice:{$urlSecret}@127.0.0.1:" . Harness::PORT_TLS,
         Token: static fn (): string => $tokSecret,
         secure: Harness::secure() + ['passphrase' => $tlsPass],
      );
      $SecretEcho = new EchoRequest;
      $SecretEcho->text = $payloadSecret;
      $SecretMeta = (new Metadata)
         ->set('x-tag', $asciiSecret)
         ->set('x-data-bin', $binSecret)
         ->set('authorization', "Bearer {$tokSecret}");

      $SecretReply = $SecretClient->call('/rpc.TestService/EchoMeta', $SecretEcho, EchoReply::class, Metadata: $SecretMeta);
      $SecretStream = $SecretClient->open('/rpc.TestService/EchoMeta', EchoReply::class, $SecretEcho, $SecretMeta);
      $SecretStream->receive();

      $rpcDumps = $dumpAll($SecretClient) . $dumpAll($SecretStream) . $dumpAll($SecretReply);
      $SecretStream->cancel();
      $SecretClient->close();

      $rpcSecrets = [$urlSecret, $tokSecret, $tlsPass, $binSecret, $binB64, $binB64Unpadded, $asciiSecret, $payloadSecret];
      $rpcSafe = str_contains($SecretClient->URL, $urlSecret) === false;
      foreach ($rpcSecrets as $needle) {
         if (str_contains($rpcDumps, $needle)) {
            $rpcSafe = false;
            break;
         }
      }

      // (c) Real subprocess with zend.exception_ignore_args=0 verifying #[SensitiveParameter] across every entry/internal frame
      $script = <<<'PHP'
require 'autoboot.php';
require 'Bootgly/WPI/Nodes/RPC_Client_CLI/tests/fixtures.php';

use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request as HTTPRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoReply;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\EchoRequest;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;

$leaks = [];
$check = static function (Throwable $E, array $secrets) use (&$leaks): void {
   $dump = $E->getTraceAsString() . "\n" . print_r($E->getTrace(), true);
   foreach ($secrets as $s) {
      if (str_contains($dump, $s)) {
         $leaks[] = $s;
      }
   }
};

// 1. Constructor throw (bad scheme)
try {
   new RPC_Client_CLI(
      URL: 'ftp://u:SECRET_URL_ARG@127.0.0.1:8120',
      Token: static fn (): string => 'SECRET_TOK_ARG',
      secure: ['passphrase' => 'SECRET_TLS_ARG'],
   );
} catch (Throwable $E) {
   $check($E, ['SECRET_URL_ARG', 'SECRET_TLS_ARG']);
}

// 2. call() throw (invalid method)
$C = new RPC_Client_CLI(Harness::URL_H2C);
$Req = new EchoRequest;
$Req->text = 'SECRET_MSG_ARG';
$Meta = (new Metadata)->set('authorization', 'Bearer SECRET_META_ARG')->set('x-key-bin', 'SECRET_BIN_ARG');
try {
   $C->call('bad-method', $Req, EchoReply::class, $Meta);
} catch (Throwable $E) {
   $check($E, ['SECRET_MSG_ARG', 'SECRET_META_ARG', 'SECRET_BIN_ARG']);
}

// 3. call() -> decode() live server error throw carrying secret request/meta/error detail
$ErrReq = new EchoRequest;
$ErrReq->text = 'SECRET_DECODE_PAYLOAD';
$ErrReq->errorCode = Codes::PermissionDenied->value;
try {
   $C->call('/rpc.TestService/ErrorUnary', $ErrReq, EchoReply::class, $Meta);
} catch (Status $E) {
   $check($E, ['SECRET_META_ARG', 'SECRET_BIN_ARG', 'SECRET_DECODE_PAYLOAD']);
}

// 4. open() throw (invalid method)
try {
   $C->open('bad-method', EchoReply::class, $Req, $Meta);
} catch (Throwable $E) {
   $check($E, ['SECRET_MSG_ARG', 'SECRET_META_ARG', 'SECRET_BIN_ARG']);
}

// 5. Stream::receive() live error throw (via Stream::settle / inspect)
try {
   $Serr = $C->open('/rpc.TestService/ErrorUnary', EchoReply::class, $ErrReq, $Meta);
   $Serr->receive();
} catch (Status $E) {
   $check($E, ['SECRET_META_ARG', 'SECRET_BIN_ARG']);
}

// 6. Stream::send() throw (after finish)
$S = $C->open('/rpc.TestService/ClientStream', EchoReply::class);
$S->finish();
try {
   $S->send($Req);
} catch (Throwable $E) {
   $check($E, ['SECRET_MSG_ARG']);
}
$S->cancel();
$C->close();

// 7. HTTP Request::__invoke() throw carrying secret $body & $headers
try {
   $HR = new HTTPRequest;
   $HR('POST', '/ok', ['x-bad' => "val\r\ninject", 'authorization' => 'Bearer SECRET_HREQ_HDR'], 'SECRET_HREQ_BODY');
} catch (Throwable $E) {
   $check($E, ['SECRET_HREQ_HDR', 'SECRET_HREQ_BODY']);
}

echo $leaks === [] ? 'CLEAN' : 'LEAK:' . implode(',', $leaks);
PHP;

      $cmd = escapeshellarg(PHP_BINARY) . ' -d zend.exception_ignore_args=0 -r ' . escapeshellarg($script);
      $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, BOOTGLY_ROOT_DIR);
      $traceOut = '';
      if ($proc !== false) {
         $traceOut = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         proc_close($proc);
      }

      yield assert(
         assertion: $httpBinSafe && $rpcSafe && $traceOut === 'CLEAN',
         description: 'Redactable dumps (var_dump, print_r, Dumper) across all 9 classes and zend.exception_ignore_args=0 traces never leak credentials, -bin base64, or payloads'
      );
   }
);
