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
use const OPENSSL_KEYTYPE_RSA;
use const SIGKILL;
use const SO_REUSEADDR;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function array_shift;
use function assert;
use function class_exists;
use function dechex;
use function explode;
use function fclose;
use function feof;
use function file_put_contents;
use function fopen;
use function fread;
use function fwrite;
use function hexdec;
use function md5;
use function microtime;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function rewind;
use function socket_accept;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_listen;
use function socket_read;
use function socket_set_option;
use function socket_write;
use function str_contains;
use function str_repeat;
use function stream_context_create;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;
use Closure;
use Fiber;
use Generator;
use InvalidArgumentException;
use UnexpectedValueException;

use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Io\Poll\Context;


return new Test(
   description: 'HTTP/1.1 streaming exercises STREAM_HIGH_WATER backpressure & resume() without starving reactor (TCP/TLS, Select/Poll), streams $Source, Decoder_Waiting, empty/headless responses, trailer caps and wire parity',
   test: function () {
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      // ! Ephemeral self-signed cert for TLS backpressure legs
      $pemPath = (string) tempnam(sys_get_temp_dir(), 'hcli152');
      $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $pkey, ['digest_alg' => 'sha256']);
      $x509 = openssl_csr_sign($csr, null, $pkey, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($x509, $certOut);
      openssl_pkey_export($pkey, $keyOut);
      file_put_contents($pemPath, $certOut . $keyOut);

      $oneMiB = str_repeat('0123456789abcdef', 65_536); // 1,048,576 bytes
      $expectedHash = md5($oneMiB);
      $countPaused = Closure::bind(static function (HTTP_Client_CLI $C): int {
         $n = 0;
         foreach ($C->Streams as $Req) {
            if ($Req->Stream !== null && $Req->Stream->paused) {
               $n++;
            }
         }
         return $n;
      }, null, HTTP_Client_CLI::class);

      try {
         // # 1. Embedded Fiber 1 MiB single chunk over TCP AND TLS, on BOTH Select and Poll:
         //      genuinely trips STREAM_HIGH_WATER ($paused > 0), resumes without deadlock,
         //      and yields back to the host reactor so concurrent timers fire (no starvation)
         foreach ([false, true] as $tls) {
            foreach ($Loops as $Loop) {
               $loopName = $Loop === Poll::class ? 'Poll' : 'Select';
               $protoName = $tls ? 'TLS' : 'TCP';

               $ctx = $tls
                  ? stream_context_create(['ssl' => ['local_cert' => $pemPath, 'local_pk' => $pemPath]])
                  : stream_context_create();
               $Server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
               [, $port] = explode(':', (string) stream_socket_get_name($Server, false));

               $pid = pcntl_fork();
               if ($pid === 0) {
                  $Peer = @stream_socket_accept($Server, 5);
                  if ($Peer !== false) {
                     if ($tls) {
                        @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
                     }
                     $req = '';
                     while (str_contains($req, "\r\n\r\n") === false) {
                        $c = @fread($Peer, 4096);
                        if ($c === false || $c === '') {
                           break;
                        }
                        $req .= $c;
                     }
                     $wire = "HTTP/1.1 200 OK\r\n"
                        . "Transfer-Encoding: chunked\r\n"
                        . "Trailer: X-Sum, X-Tag\r\n"
                        . "Connection: close\r\n\r\n"
                        . dechex(strlen($oneMiB)) . "\r\n"
                        . $oneMiB
                        . "\r\n0\r\n"
                        . "X-Sum: {$expectedHash}\r\n"
                        . "X-Tag: a\r\n"
                        . "X-Tag: b\r\n\r\n";
                     $written = 0;
                     $total = strlen($wire);
                     while ($written < $total) {
                        $n = @fwrite($Peer, substr($wire, $written, 32_768));
                        if ($n === false || $n === 0) {
                           break;
                        }
                        $written += $n;
                     }
                     @fclose($Peer);
                  }
                  @fclose($Server);
                  exit(0);
               }
               fclose($Server);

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
                  $Client->configure(new Configs(
                     host: '127.0.0.1',
                     port: (int) $port,
                     secure: $tls ? ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true] : null,
                     enableHTTP2: false
                  ));
                  $Client->timeout = 5;
                  // ! Smaller than 1 MiB — delivered chunks free their charge
                  $Client->maxResponseBytes = 262_144;

                  $got = '';
                  $chunks = 0;
                  $everPaused = 0;
                  $headSeenInSink = false;
                  $siblingTicks = 0;
                  $totalTicks = 0;
                  $running = true;
                  $Response = null;

                  // Sibling reactor timer ticks every 5 ms while running to prove resume() never starves the host event loop
                  $tickTimer = null;
                  $tickTimer = static function () use ($Event, &$siblingTicks, &$totalTicks, &$running, &$tickTimer): void {
                     if ($running === false) {
                        return;
                     }
                     $siblingTicks++;
                     $totalTicks++;
                     if ($totalTicks < 500) {
                        $Event->defer(microtime(true) + 0.005, $tickTimer);
                     }
                  };
                  $Event->defer(microtime(true) + 0.005, $tickTimer);

                  $Fiber = new Fiber(static function () use (
                     $Client, $Event, $countPaused, &$got, &$chunks, &$everPaused, &$headSeenInSink, &$siblingTicks, &$running, &$Response
                  ): void {
                     Fiber::suspend();
                     try {
                        $Response = $Client->on(RequestEvents::Receive, static function (string $chunk, Response $R) use (
                           $Client, $countPaused, &$got, &$chunks, &$everPaused, &$headSeenInSink, &$siblingTicks
                        ): void {
                           if ($R->code === 200) {
                              $headSeenInSink = true;
                           }
                           if ($chunks < 3) {
                              // Suspend briefly so reactor buffers >= STREAM_HIGH_WATER (64 KiB)
                              Fiber::suspend(new Delay(0.03));
                              if ($chunks === 2) {
                                 // Reset counter AFTER initial pauses so ticks prove reactor interleaving DURING resumed drain
                                 $siblingTicks = 0;
                              }
                           }
                           else if ($chunks < 15) {
                              usleep(2_000);
                           }
                           if ($countPaused($Client) > 0) {
                              $everPaused++;
                           }
                           $got .= $chunk;
                           $chunks++;
                        })->request('GET', '/meg');
                     }
                     finally {
                        $running = false;
                        $Client->abort();
                        $Event->destroy();
                     }
                  });

                  $Fiber->start();
                  $Event->schedule($Fiber);
                  $Event->loop();

                  yield assert(
                     assertion: $Response !== null
                        && $Response->code === 200
                        && $headSeenInSink
                        && $Response->Body->raw === ''
                        && $chunks >= 10
                        && $everPaused > 0
                        && $siblingTicks >= 2
                        && strlen($got) === 1_048_576
                        && md5($got) === $expectedHash
                        && $Response->trailers === ['x-sum' => $expectedHash, 'x-tag' => ['a', 'b']]
                        && $Response->Header->get('X-Sum') === null,
                     description: "{$protoName}/{$loopName}: 1 MiB chunk trips backpressure (paused={$everPaused}), resumes without reactor starvation (ticks={$siblingTicks}) and exposes trailers"
                  );
               }
               finally {
                  posix_kill($pid, SIGKILL);
                  pcntl_waitpid($pid, $st);
               }
            }
         }

         // # 2. HTTP/1.1 $Source (chunked, exact Content-Length + fread($fh,$budget), overflow, bad type, header validation),
         //      Decoder_Waiting streaming (Content-Length & close-delimited), HEAD/204/304/CL:0, trailer cap, and wire parity
         $L = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         socket_set_option($L, SOL_SOCKET, SO_REUSEADDR, 1);
         socket_bind($L, '127.0.0.1', 0);
         socket_listen($L, 16);
         socket_getsockname($L, $addr, $portS);

         $pidS = pcntl_fork();
         if ($pidS === 0) {
            for ($i = 0; $i < 30; $i++) {
               $Peer = @socket_accept($L);
               if ($Peer === false) {
                  break;
               }
               $raw = '';
               while (str_contains($raw, "\r\n\r\n") === false) {
                  $c = @socket_read($Peer, 8192);
                  if ($c === false || $c === '') {
                     break;
                  }
                  $raw .= $c;
               }
               $sep = strpos($raw, "\r\n\r\n");
               if ($sep === false) {
                  @socket_close($Peer);
                  continue;
               }
               $head = substr($raw, 0, $sep);
               $rest = substr($raw, $sep + 4);

               if (str_contains($head, 'POST /chunked ')) {
                  while (str_contains($rest, "0\r\n\r\n") === false) {
                     $c = @socket_read($Peer, 65536);
                     if ($c === false || $c === '') {
                        break;
                     }
                     $rest .= $c;
                  }
                  $decoded = '';
                  $off = 0;
                  while (true) {
                     $EOL = strpos($rest, "\r\n", $off);
                     if ($EOL === false) {
                        break;
                     }
                     $sz = (int) hexdec(substr($rest, $off, $EOL - $off));
                     $off = $EOL + 2;
                     if ($sz === 0) {
                        break;
                     }
                     $decoded .= substr($rest, $off, $sz);
                     $off += $sz + 2;
                  }
                  $body = md5($decoded) . ':' . strlen($decoded) . ':' . (str_contains(strtolower($head), 'transfer-encoding: chunked') ? '1' : '0');
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
               }
               else if (str_contains($head, 'POST /fixed ')) {
                  while (strlen($rest) < 10) {
                     $c = @socket_read($Peer, 4096);
                     if ($c === false || $c === '') {
                        break;
                     }
                     $rest .= $c;
                  }
                  $body = $rest . ':' . (str_contains(strtolower($head), 'transfer-encoding:') ? '1' : '0');
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n{$body}");
               }
               else if (str_contains($head, 'GET /stop ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nX-Origin: early\r\nConnection: close\r\n\r\n5\r\nfirst\r\n");
                  usleep(200_000);
                  @socket_write($Peer, "6\r\nsecond\r\n0\r\n\r\n");
               }
               else if (str_contains($head, 'GET /wait-cl ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 10\r\nConnection: close\r\n\r\nhello");
                  usleep(30_000);
                  @socket_write($Peer, 'world');
               }
               else if (str_contains($head, 'GET /wait-eof ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\npart1");
                  usleep(30_000);
                  @socket_write($Peer, 'part2');
               }
               else if (str_contains($head, 'HEAD /head ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 999\r\nConnection: close\r\n\r\n");
               }
               else if (str_contains($head, 'GET /204 ')) {
                  @socket_write($Peer, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n");
               }
               else if (str_contains($head, 'GET /304 ')) {
                  @socket_write($Peer, "HTTP/1.1 304 Not Modified\r\nConnection: close\r\n\r\n");
               }
               else if (str_contains($head, 'GET /zero ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
               }
               else if (str_contains($head, 'GET /big-trailer ')) {
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n1\r\nZ\r\n0\r\nX-Big: " . str_repeat('A', 5000) . "\r\n\r\n");
               }
               else if (str_contains($head, 'GET /big-undel ')) {
                  $body32k = str_repeat('U', 32_768);
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: 32768\r\nConnection: close\r\n\r\n{$body32k}");
               }
               else if (str_contains($head, 'GET /refused-head ')) {
                  @socket_write($Peer, "HTTP/1.1 302 Found\r\nLocation: http://evil.example/x\r\nContent-Length: 10\r\nConnection: close\r\n\r\nSECRETBODY");
               }
               else if (str_contains($head, 'POST /wire ')) {
                  while (strlen($rest) < 5) {
                     $c = @socket_read($Peer, 4096);
                     if ($c === false || $c === '') {
                        break;
                     }
                     $rest .= $c;
                  }
                  $full = "{$head}\r\n\r\n{$rest}";
                  @socket_write($Peer, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($full) . "\r\nConnection: close\r\n\r\n{$full}");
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
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            $Client->configure(new Configs(host: '127.0.0.1', port: $portS, enableHTTP2: false));
            $Client->timeout = 5;

            // 2a. Chunked Request\Events::Send (128 KiB across 8 chunks)
            $uploadData = str_repeat('U', 131_072);
            $sentSlices = 0;
            $RChunked = $Client->on(RequestEvents::Send, static function (int $budget) use (&$sentSlices): null|string {
               if ($sentSlices >= 8) {
                  return null;
               }
               $sentSlices++;
               return str_repeat('U', 16_384);
            })->request('POST', '/chunked');

            // 2a-bis. Generator $body upload with chunks > H1_WRITE_WATERMARK (128 KiB single yield sliced across budget)
            //         + multi-yield Generator with empty '' chunks (C2-5: never stalls/deadlocks!)
            $genBody = (static function () use ($uploadData): Generator {
               yield $uploadData;
            })();
            $RGenChunked = $Client->request('POST', '/chunked', body: $genBody);

            $genMultiEmpty = (static function (): Generator {
               yield '';
               yield 'part1';
               yield '';
               yield '';
               yield 'part2';
               yield '';
            })();
            $RGenMulti = $Client->request('POST', '/chunked', body: $genMultiEmpty);

            // 2b. Explicit lowercase content-length Send with real fread($fh, $budget) proving $budget >= 1 on EOF poll
            $Fh = fopen('php://memory', 'r+');
            fwrite($Fh, 'helloworld');
            rewind($Fh);
            $minBudget = 999_999;
            $RFixed = $Client->on(RequestEvents::Send, static function (int $budget) use ($Fh, &$minBudget): null|string {
               if ($budget < $minBudget) {
                  $minBudget = $budget;
               }
               if (feof($Fh)) {
                  return null;
               }
               $s = fread($Fh, $budget);
               return ($s === false || $s === '') ? null : $s;
            })->request('POST', '/fixed', ['content-length' => '10']);
            fclose($Fh);

            // 2c. Receive returning false stops stream early, keeps head & allows next call
            $seen = '';
            $RStop = $Client->on(RequestEvents::Receive, static function (string $c) use (&$seen): bool {
               $seen .= $c;
               return false;
            })->request('GET', '/stop');
            $RNext = $Client->request('GET', '/after');

            // 2d. Multi-read Decoder_Waiting streaming (Content-Length + close-delimited)
            $waitClGot = '';
            $waitClChunks = 0;
            $RWaitCl = $Client->on(RequestEvents::Receive, static function (string $c) use (&$waitClGot, &$waitClChunks): void {
               $waitClGot .= $c;
               $waitClChunks++;
            })->request('GET', '/wait-cl');
            $waitEofGot = '';
            $waitEofChunks = 0;
            $RWaitEof = $Client->on(RequestEvents::Receive, static function (string $c) use (&$waitEofGot, &$waitEofChunks): void {
               $waitEofGot .= $c;
               $waitEofChunks++;
            })->request('GET', '/wait-eof');

            // 2e. HEAD, 204, 304, Content-Length: 0 with named reusable key -> 0 Receive invocations, intact head, then forget()
            $emptyCalls = 0;
            $Client->on(RequestEvents::Receive, static function () use (&$emptyCalls): void {
               $emptyCalls++;
            }, key: 'empty');
            $RHead = $Client->request('HEAD', '/head', key: 'empty');
            $R204 = $Client->request('GET', '/204', key: 'empty');
            $R304 = $Client->request('GET', '/304', key: 'empty');
            $RZero = $Client->request('GET', '/zero', key: 'empty');
            $Client->forget(key: 'empty');
            $forgottenThrew = false;
            try {
               $Client->request('GET', '/after', key: 'empty');
            }
            catch (InvalidArgumentException) {
               $forgottenThrew = true;
            }

            // 2f. HTTP/1.1 Receive oversized trailer AND undelivered body trip maxResponseBytes (HCLI-27 H1/H2 parity);
            //     head-refused Receive never leaks raw body into Response->Body->raw
            $Client->maxResponseBytes = 1000;
            $RBigTr = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-trailer');
            $Client->maxResponseBytes = 16_384;
            $RBigUndel = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/big-undel');
            $Client->maxResponseBytes = 16_777_216;
            $Client->Redirection = static fn (): bool => false;
            $RRefusedHead = $Client->on(RequestEvents::Receive, static function (): void {})->request('GET', '/refused-head');
            $Client->Redirection = null;

            // 2g. Buffered wire byte parity
            $RWire = $Client->request('POST', '/wire', ['X-Test' => '1'], 'hello');
            $expectedWire = "POST /wire HTTP/1.1\r\nHost: 127.0.0.1:{$portS}\r\nConnection: keep-alive\r\nUser-Agent: Bootgly/HTTP_Client_CLI\r\nX-Test: 1\r\nContent-Type: text/plain\r\nContent-Length: 5\r\n\r\nhello";

            // 2h. Send & Generator validation/runtime errors: underflow, overflow, invalid return/yield type, framing conflicts & CL int overflow
            $shortThrew = false;
            try {
               $one = ['abc'];
               $Client->on(RequestEvents::Send, static function () use (&$one): null|string {
                  return array_shift($one);
               })->request('POST', '/fixed', ['Content-Length' => '10']);
            }
            catch (UnexpectedValueException) {
               $shortThrew = true;
            }

            $overThrew = false;
            try {
               $big = ['0123456789EXTRA'];
               $Client->on(RequestEvents::Send, static function () use (&$big): null|string {
                  return array_shift($big);
               })->request('POST', '/fixed', ['Content-Length' => '10']);
            }
            catch (UnexpectedValueException) {
               $overThrew = true;
            }

            $badTypeThrew = false;
            try {
               $Client->on(RequestEvents::Send, static fn (): int => 123)->request('POST', '/chunked');
            }
            catch (UnexpectedValueException) {
               $badTypeThrew = true;
            }

            $badGenYieldThrew = false;
            try {
               $badGen = (static function (): Generator {
                  yield 123;
               })();
               $Client->request('POST', '/chunked', body: $badGen);
            }
            catch (UnexpectedValueException) {
               $badGenYieldThrew = true;
            }

            $conflictThrew = false;
            try {
               $Client->on(RequestEvents::Send, static fn (): null => null)->request('POST', '/chunked', ['Content-Length' => '5', 'Transfer-Encoding' => 'chunked']);
            }
            catch (InvalidArgumentException) {
               $conflictThrew = true;
            }

            $badTeThrew = false;
            try {
               $Client->on(RequestEvents::Send, static fn (): null => null)->request('POST', '/chunked', ['Transfer-Encoding' => 'gzip']);
            }
            catch (InvalidArgumentException) {
               $badTeThrew = true;
            }

            $clIntOverThrew = false;
            try {
               $Client->on(RequestEvents::Send, static fn (): null => null)->request('POST', '/fixed', ['Content-Length' => '99999999999999999999999999999']);
            }
            catch (InvalidArgumentException) {
               $clIntOverThrew = true;
            }

            // Client still healthy after every exception above
            $RAfterErrs = $Client->request('GET', '/after');
            $Client->abort();

            yield assert(
               assertion: $RChunked->code === 200
                  && $RChunked->Body->raw === md5($uploadData) . ':131072:1'
                  && $RGenChunked->code === 200
                  && $RGenChunked->Body->raw === md5($uploadData) . ':131072:1'
                  && $RGenMulti->code === 200
                  && $RGenMulti->Body->raw === md5('part1part2') . ':10:1'
                  && $RFixed->code === 200
                  && $RFixed->Body->raw === 'helloworld:0'
                  && $minBudget >= 1
                  && $RStop->code === 200
                  && $RStop->Header->get('X-Origin') === 'early'
                  && $RStop->Body->raw === ''
                  && $seen === 'first'
                  && $RNext->code === 200
                  && $RNext->Body->raw === 'ok'
                  && $RWaitCl->code === 200
                  && $waitClGot === 'helloworld'
                  && $waitClChunks >= 2
                  && $RWaitCl->Body->raw === ''
                  && $RWaitEof->code === 200
                  && $waitEofGot === 'part1part2'
                  && $waitEofChunks >= 2
                  && $RWaitEof->Body->raw === ''
                  && $RHead->code === 200
                  && $R204->code === 204
                  && $R304->code === 304
                  && $RZero->code === 200
                  && $emptyCalls === 0
                  && $forgottenThrew
                  && $RBigTr->code === 0
                  && $RBigTr->status === 'Response Too Large'
                  && $RBigUndel->code === 0
                  && $RBigUndel->status === 'Response Too Large'
                  && $RRefusedHead->code === 0
                  && $RRefusedHead->status === 'Redirect Refused'
                  && $RRefusedHead->Body->raw === ''
                  && $RWire->Body->raw === $expectedWire
                  && $shortThrew
                  && $overThrew
                  && $badTypeThrew
                  && $badGenYieldThrew
                  && $conflictThrew
                  && $badTeThrew
                  && $clIntOverThrew
                  && $RAfterErrs->code === 200
                  && $RAfterErrs->Body->raw === 'ok',
               description: 'HTTP/1.1 Send/Generator framing/errors, named key + forget(), Decoder_Waiting streaming, HEAD/204/304/CL:0, trailer cap and buffered wire parity all pass'
            );
         }
         finally {
            posix_kill($pidS, SIGKILL);
            pcntl_waitpid($pidS, $stS);
         }
      }
      finally {
         @unlink($pemPath);
      }
   }
);
