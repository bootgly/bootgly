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


use const OPENSSL_KEYTYPE_RSA;
use const SIGKILL;
use const SO_RCVBUF;
use const SO_SNDBUF;
use const SOL_SOCKET;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function assert;
use function chr;
use function count;
use function dechex;
use function explode;
use function fclose;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function hexdec;
use function hrtime;
use function implode;
use function is_resource;
use function microtime;
use function min;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function ord;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function preg_match;
use function socket_import_stream;
use function socket_set_option;
use function str_contains;
use function str_ends_with;
use function str_repeat;
use function str_starts_with;
use function stream_context_create;
use function stream_get_contents;
use function stream_get_line;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strrchr;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function unpack;
use function usleep;
use Closure;
use Generator;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;


return new Test(
   description: 'Early final responses (HTTP/1.1 string/Generator/Send and HTTP/2), Expect: 100-continue without 100, and parked HTTP/2 TLS close_notify all obey RFC contracts and fail-closed timeout',
   test: function () {
      $pemPath = (string) tempnam(sys_get_temp_dir(), 'hcli156');
      $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $csr = openssl_csr_new(['commonName' => 'localhost'], $pkey, ['digest_alg' => 'sha256']);
      $x509 = openssl_csr_sign($csr, null, $pkey, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($x509, $certOut);
      openssl_pkey_export($pkey, $keyOut);
      file_put_contents($pemPath, $certOut . $keyOut);

      $TLS = [
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
      ];

      /** @var array<int,int> $pids */
      $pids = [];
      /** @var array<int,resource> $pipes */
      $pipes = [];

      $frame = static fn (int $type, int $flags, int $id, string $payload = ''): string =>
         substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $id) . $payload;

      $readExact = static function ($s, int $len): null|string {
         $buf = '';
         while (strlen($buf) < $len) {
            $p = @fread($s, $len - strlen($buf));
            if ($p === false || $p === '') {
               return null;
            }
            $buf .= $p;
         }
         return $buf;
      };

      $spawnH1 = static function (Closure $Handler) use (&$pids, &$pipes): array {
         $L = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $port = (int) substr((string) strrchr((string) stream_socket_get_name($L, false), ':'), 1);

         $pid = pcntl_fork();
         if ($pid === 0) {
            fclose($Pair[0]);
            $Handler($L, $Pair[1]);
            @fclose($L);
            @fclose($Pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
         }
         fclose($L);
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);
         $pids[] = $pid;
         $pipes[] = $Pair[0];

         return [$port, $Pair[0]];
      };

      $spawnH2 = static function (Closure $Handler) use ($pemPath, &$pids, &$pipes): array {
         $ctx = stream_context_create(['ssl' => ['local_cert' => $pemPath, 'alpn_protocols' => 'h2']]);
         $L = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $port = (int) substr((string) strrchr((string) stream_socket_get_name($L, false), ':'), 1);

         $pid = pcntl_fork();
         if ($pid === 0) {
            fclose($Pair[0]);
            $Handler($L, $Pair[1]);
            @fclose($L);
            @fclose($Pair[1]);
            posix_kill(posix_getpid(), SIGKILL);
         }
         fclose($L);
         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);
         $pids[] = $pid;
         $pipes[] = $Pair[0];

         return [$port, $Pair[0]];
      };

      $readPipe = static function ($Pipe, string $waitFor = '', float $maxWait = 5.0): string {
         $buf = '';
         $dl = microtime(true) + $maxWait;
         do {
            $chunk = (string) @stream_get_contents($Pipe);
            if ($chunk !== '') {
               $buf .= $chunk;
               if ($waitFor === '' || str_contains($buf, $waitFor)) {
                  break;
               }
            }
            if ($waitFor === '') {
               break;
            }
            usleep(10_000);
         }
         while (microtime(true) < $dl);

         return $buf;
      };

      $big = str_repeat('x', 8_000_000);
      $gen = static function (): Generator {
         for ($i = 0; $i < 80; $i++) {
            yield str_repeat('x', 100_000);
         }
      };

      try {
         // =====================================================================
         // 1. Item 29 (HCLI-35): Parked HTTPS HTTP/2 closed via TLS close_notify
         //    (GET, POST, multi-record PING+PING+close_notify, healthy PING reuse,
         //    and placing-hold preserving deferred timers)
         // =====================================================================
         [$h2PoolPort] = $spawnH2(static function ($L) use ($frame, $readExact): void {
            $connNum = 0;
            while ($s = @stream_socket_accept($L, 15)) {
               if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
                  @fclose($s);
                  continue;
               }
               $connNum++;
               stream_set_timeout($s, 3);
               @fwrite($s, $frame(4, 0, 0));
               if ($readExact($s, 24) === null) {
                  @fclose($s);
                  continue;
               }
               while (($hdr = $readExact($s, 9)) !== null) {
                  $len = unpack('N', "\0" . substr($hdr, 0, 3))[1];
                  $type = ord($hdr[3]);
                  $flags = ord($hdr[4]);
                  $sid = unpack('N', substr($hdr, 5))[1] & 0x7fffffff;
                  $payload = $len > 0 ? $readExact($s, $len) : '';
                  if ($payload === null) {
                     break;
                  }
                  if ($type === 4 && $flags === 0) {
                     @fwrite($s, $frame(4, 1, 0));
                     continue;
                  }
                  if ($type === 1) {
                     if (str_contains($payload, 'close-only')) {
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, "c{$connNum}"));
                        usleep(60_000);
                        break;
                     }
                     if (str_contains($payload, 'multi-close')) {
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, "c{$connNum}"));
                        usleep(40_000);
                        @fwrite($s, $frame(6, 0, 0, '11111111'));
                        usleep(10_000);
                        @fwrite($s, $frame(6, 0, 0, '22222222'));
                        usleep(10_000);
                        break;
                     }
                     if (str_contains($payload, 'ping-alive')) {
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, "c{$connNum}:s{$sid}"));
                        if ($sid === 1) {
                           usleep(40_000);
                           @fwrite($s, $frame(6, 0, 0, 'alivepng'));
                        }
                     }
                  }
               }
               if (is_resource($s)) {
                  @fclose($s);
               }
            }
         });

         $Client29Get = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client29Get->configure(new Configs(host: '127.0.0.1', port: $h2PoolPort, secure: $TLS));
         $Client29Get->timeout = 3;
         $Client29Get->maxRetries = 0;
         $r29g1 = $Client29Get->request('GET', '/close-only');
         usleep(140_000);
         $r29g2 = $Client29Get->request('GET', '/close-only');

         $Client29Post = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client29Post->configure(new Configs(host: '127.0.0.1', port: $h2PoolPort, secure: $TLS));
         $Client29Post->timeout = 3;
         $Client29Post->maxRetries = 0;
         $r29p1 = $Client29Post->request('POST', '/close-only', [], 'a');
         usleep(140_000);
         $timerKept = false;
         $Client29Post->Event->defer(microtime(true), static function () use (&$timerKept): void {
            $timerKept = true;
         });
         $r29p2 = $Client29Post->request('POST', '/close-only', [], 'b');
         $Client29Post->abort();
         $Client29Get->abort();

         $Client29Multi = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client29Multi->configure(new Configs(host: '127.0.0.1', port: $h2PoolPort, secure: $TLS));
         $Client29Multi->timeout = 3;
         $Client29Multi->maxRetries = 0;
         $r29m1 = $Client29Multi->request('POST', '/multi-close', [], 'a');
         usleep(150_000);
         $r29m2 = $Client29Multi->request('POST', '/multi-close', [], 'b');
         $Client29Multi->abort();

         $Client29Ping = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client29Ping->configure(new Configs(host: '127.0.0.1', port: $h2PoolPort, secure: $TLS));
         $Client29Ping->timeout = 3;
         $r29a1 = $Client29Ping->request('POST', '/ping-alive', [], 'a');
         usleep(120_000);
         $r29a2 = $Client29Ping->request('POST', '/ping-alive', [], 'b');
         $Client29Ping->abort();

         $samePingConn = explode(':', $r29a1->Body->raw)[0] === explode(':', $r29a2->Body->raw)[0];

         yield assert(
            assertion: $r29g1->code === 200
               && $r29g2->code === 200
               && $r29g1->Body->raw !== $r29g2->Body->raw
               && $r29p1->code === 200
               && $r29p2->code === 200
               && $r29p1->Body->raw !== $r29p2->Body->raw
               && $timerKept
               && $r29m1->code === 200
               && $r29m2->code === 200
               && $r29m1->Body->raw !== $r29m2->Body->raw
               && $r29a1->code === 200
               && $r29a2->code === 200
               && $samePingConn
               && str_ends_with($r29a2->Body->raw, ':s3'),
            description: 'HCLI-35: parked H2 TLS close_notify redials cleanly for GET/POST/multi-record, preserves loop timers via placing hold, and healthy PING reuses connection'
         );

         // =====================================================================
         // 2. Item 38: Expect: 100-continue answered without 100 closes socket
         //    (sync, batch+Receive, event-driven, 303 redirect without 100)
         // =====================================================================
         [$h1ExpPort, $h1ExpPipe] = $spawnH1(static function ($L, $Pipe): void {
            while ($s = @stream_socket_accept($L, 15)) {
               stream_set_timeout($s, 1);
               while (($head = (string) @stream_get_line($s, 8192, "\r\n\r\n")) !== '') {
                  $valid = preg_match('~^[A-Z]+ /\S* HTTP/1\.1\r\n~', $head) === 1;
                  if ($valid === false) {
                     @fwrite($s, "HTTP/1.1 400 Bad Request\r\nContent-Length: 0\r\n\r\n");
                     @fwrite($Pipe, "INVALID\n");
                     break;
                  }
                  $path = explode(' ', $head)[1] ?? '/';
                  if ($path === '/exp-303-body') {
                     @fwrite($s, "HTTP/1.1 303 See Other\r\nLocation: /ok\r\nContent-Length: 9\r\n\r\nredirbody");
                     break;
                  }
                  if ($path === '/exp-303') {
                     @fwrite($s, "HTTP/1.1 303 See Other\r\nLocation: /ok\r\nContent-Length: 0\r\n\r\n");
                     break;
                  }
                  @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
                  $cl = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                  $body = $cl > 0 ? (string) @stream_get_contents($s, $cl) : '';
                  @fwrite($Pipe, "{$path}:" . substr($body, 0, 8) . "\n");
               }
               @fclose($s);
            }
         });

         // Sync: /first with Expect:100-continue (no 100), then /second on fresh socket
         $Client38 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client38->configure(new Configs(host: '127.0.0.1', port: $h1ExpPort, enableHTTP2: false));
         $Client38->timeout = 3;
         $Client38->maxRetries = 0;
         $r38a = $Client38->request('POST', '/first', ['Expect' => '100-continue'], str_repeat('x', 100));
         $r38b = $Client38->request('POST', '/second', [], str_repeat('x', 100));
         $r38Redir = $Client38->request('POST', '/exp-303', ['Expect' => '100-continue'], str_repeat('x', 100));
         // Batch + Receive: 303 without 100 MUST close & deliver body intact to $Sink
         $sink303 = '';
         $Client38->batch();
         $r38Batch = $Client38
            ->on(RequestEvents::Receive, static function (string $c) use (&$sink303): void {
               $sink303 .= $c;
            })
            ->request('POST', '/exp-303-body', ['Expect' => '100-continue'], 'payload');
         $Client38->drain();
         $Client38->abort();

         // Event-driven: /ev1 with Expect:100-continue (no 100) -> /ev2 MUST dial a fresh connection
         $ev38Codes = [];
         $Client38Ev = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $Client38Ev->on(Events::ResponseReceive, static function ($Request, $Response) use ($Client38Ev, &$ev38Codes): void {
            $ev38Codes[$Request->URI] = $Response->code;
            if ($Request->URI === '/ev1') {
               $Client38Ev->request('POST', '/ev2', [], str_repeat('y', 100));
               return;
            }
            $Client38Ev->abort();
         });
         $Client38Ev->configure(new Configs(host: '127.0.0.1', port: $h1ExpPort, enableHTTP2: false));
         $Client38Ev->request('POST', '/ev1', ['Expect' => '100-continue'], str_repeat('x', 100));
         $Client38Ev->connect();
         $Client38Ev->Event->loop();

         $expLog = $readPipe($h1ExpPipe, '/ev2:yyyyyyyy', 2.0);

         // Premature 100 Continue on accept before request head is written must append (never overwrite).
         // Using batch() + 100ms pause ensures the premature 100 is already queued before drain() writes the head.
         [$h1EagerPort, $h1EagerPipe] = $spawnH1(static function ($L, $Pipe): void {
            if ($s = @stream_socket_accept($L, 15)) {
               stream_set_timeout($s, 2);
               @fwrite($s, "HTTP/1.1 100 Continue\r\n\r\n");
               $first = (string) @fread($s, 128);
               @fwrite($Pipe, $first);
               @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
               @fclose($s);
            }
         });
         $ClientEager = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $ClientEager->configure(new Configs(host: '127.0.0.1', port: $h1EagerPort, enableHTTP2: false));
         $ClientEager->timeout = 3;
         $ClientEager->batch();
         $rEager100 = $ClientEager->request(
            'POST',
            '/premature-100',
            ['Expect' => '100-continue'],
            "GET /smuggled HTTP/1.1\r\nHost: x\r\n\r\n"
         );
         usleep(100_000);
         $ClientEager->drain();
         $ClientEager->abort();
         $eagerWire = $readPipe($h1EagerPipe, 'POST ', 2.0);

         yield assert(
            assertion: $r38a->code === 200
               && $r38b->code === 200
               && $r38Redir->code === 200
               && $r38Batch->code === 303
               && $sink303 === 'redirbody'
               && ($ev38Codes['/ev1'] ?? 0) === 200
               && ($ev38Codes['/ev2'] ?? 0) === 200
               && str_contains($expLog, 'INVALID') === false
               && str_contains($expLog, "/first:\n")
               && str_contains($expLog, "/second:xxxxxxxx\n")
               && str_contains($expLog, "/ev1:\n")
               && str_contains($expLog, "/ev2:yyyyyyyy\n")
               && $rEager100->code === 200
               && str_starts_with($eagerWire, "POST /premature-100 HTTP/1.1\r\n"),
            description: 'Expect: 100-continue without 100 closes socket across all modes, and premature 100 appends body without overwriting head'
         );

         // =====================================================================
         // 3. Item 30 (HTTP/1.1): Early 413/200/3xx across string, Generator,
         //    on(Send), on(Receive), batch, event-driven, immediate close,
         //    late/coalesced extra bytes, and A3 stall / caller deadline timeout
         // =====================================================================
         [$h1Port, $h1Pipe] = $spawnH1(static function ($L, $Pipe): void {
            $held = [];
            $connSeq = 0;
            while ($s = @stream_socket_accept($L, 15)) {
               $connSeq++;
               stream_set_timeout($s, 2);
               while (($head = (string) @stream_get_line($s, 8192, "\r\n\r\n")) !== '') {
                  $path = explode(' ', $head)[1] ?? '/fim';
                  if ($path === '/413') {
                     if (str_contains($head, '100-continue')) {
                        @fwrite($s, "HTTP/1.1 100 Continue\r\n\r\n");
                        usleep(120_000);
                     }
                     @fwrite($s, "HTTP/1.1 413 Content Too Large\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/413-imm') {
                     @fwrite($s, "HTTP/1.1 413 Content Too Large\r\nContent-Length: 3\r\nConnection: close\r\n\r\nbig");
                     @fclose($s);
                     continue 2;
                  }
                  if ($path === '/200-imm') {
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                     @fclose($s);
                     continue 2;
                  }
                  if ($path === '/coalesced-100-413') {
                     @fwrite($s, "HTTP/1.1 100 Continue\r\n\r\nHTTP/1.1 413 Content Too Large\r\nContent-Length: 3\r\nConnection: close\r\n\r\nbig");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/200-drain') {
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                     $cl = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : null;
                     $bytes = 0;
                     $tail = '';
                     while (($part = (string) @fread($s, 65536)) !== '') {
                        $bytes += strlen($part);
                        if ($cl !== null && $bytes >= $cl) {
                           break;
                        }
                        if ($cl === null) {
                           $tail = substr($tail . $part, -16);
                           if (str_contains($tail, "0\r\n\r\n")) {
                              break;
                           }
                        }
                     }
                     @fwrite($Pipe, "H1:{$bytes}\n");
                     @fclose($s);
                     continue 2;
                  }
                  if ($path === '/200-close') {
                     // Hold socket open so client proves Connection: close aborts upload without waiting for EOF
                     @fwrite($s, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/200-peer-close') {
                     // Keep-alive 200, then close mid-upload without reading rest
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                     usleep(80_000);
                     @fclose($s);
                     continue 2;
                  }
                  if ($path === '/200-stall') {
                     // A3: keep-alive 200, never read rest, never close
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/303') {
                     @fwrite($s, "HTTP/1.1 303 See Other\r\nLocation: /fim\r\nContent-Length: 0\r\n\r\n");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/303-close') {
                     @fwrite($s, "HTTP/1.1 303 See Other\r\nLocation: /fim\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
                     $held[] = $s;
                     break;
                  }
                  if ($path === '/307') {
                     @fwrite($s, "HTTP/1.1 307 Temporary Redirect\r\nLocation: /fim\r\nContent-Length: 0\r\n\r\n");
                     $cl = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                     while ($cl > 0 && ($part = (string) @fread($s, min(65536, $cl))) !== '') {
                        $cl -= strlen($part);
                     }
                     continue;
                  }
                  if ($path === '/bidi-close-pp') {
                     @fwrite($s, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
                     $buf = '';
                     $chunks = 0;
                     while ($chunks < 2) {
                        if (preg_match('/^([0-9a-fA-F]+)\r\n/', $buf, $m)) {
                           $sz = (int) hexdec($m[1]);
                           $hl = strlen($m[0]);
                           if ($sz === 0) {
                              break;
                           }
                           if (strlen($buf) >= $hl + $sz + 2) {
                              $d = substr($buf, $hl, $sz);
                              $buf = substr($buf, $hl + $sz + 2);
                              $chunks++;
                              $r = "ack:{$d}";
                              @fwrite($s, dechex(strlen($r)) . "\r\n{$r}\r\n");
                              continue;
                           }
                        }
                        $c = @fread($s, 4096);
                        if ($c === false || $c === '') {
                           break;
                        }
                        $buf .= $c;
                     }
                     @fwrite($s, "0\r\n\r\n");
                     @fclose($s);
                     continue 2;
                  }
                  if ($path === '/fim') {
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 0\r\n\r\n");
                     $cl = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                     while ($cl > 0 && ($part = (string) @fread($s, min(65536, $cl))) !== '') {
                        $cl -= strlen($part);
                     }
                     // ! Keep-alive stays open briefly for EvH1 without blocking queued accepts
                     stream_set_timeout($s, 0, 150_000);
                  }
               }
            }
         });

         $mkH1 = static function () use ($h1Port): HTTP_Client_CLI {
            $C = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $C->configure(new Configs(host: '127.0.0.1', port: $h1Port, enableHTTP2: false));
            $C->timeout = 10;
            return $C;
         };
         $emptySrc = static fn (): string => '';

         $rH1Str413 = $mkH1()->request('POST', '/413', [], $big);
         $rH1Str413After100 = $mkH1()->request('POST', '/413', ['Expect' => '100-continue'], $big);
         $rH1Coalesced = $mkH1()->request('POST', '/coalesced-100-413', ['Expect' => '100-continue'], $big);
         $CH1Str200 = $mkH1();
         $rH1Str200 = $CH1Str200->request('POST', '/200-drain', [], $big);
         $h1StrBytes = $readPipe($h1Pipe, "H1:", 2.0);
         $CH1Str200->abort();
         $rH1Str200Close = $mkH1()->request('POST', '/200-close', [], $big);
         $rH1Str200PeerClose = $mkH1()->request('POST', '/200-peer-close', [], $big);
         $rH1Str303Close = $mkH1()->request('POST', '/303-close', [], $big);

         // Immediate peer close after 413 / 200 on 8MB string upload (no sleep before fclose)
         $imm413Ok = true;
         $imm200Ok = true;
         for ($i = 0; $i < 5; $i++) {
            $rImm413 = $mkH1()->request('POST', '/413-imm', [], $big);
            if ($rImm413->code !== 413 || $rImm413->Body->raw !== 'big') {
               $imm413Ok = false;
            }
            $rImm200 = $mkH1()->request('POST', '/200-imm', [], $big);
            if ($rImm200->code !== 200 || $rImm200->Body->raw !== 'ok') {
               $imm200Ok = false;
            }
         }

         $h1StrCount = preg_match('/H1:(\d+)/', $h1StrBytes, $m1) === 1 ? (int) $m1[1] : 0;

         yield assert(
            assertion: $rH1Str413->code === 413
               && $rH1Str413After100->code === 413
               && $rH1Coalesced->code === 413
               && $rH1Coalesced->Body->raw === 'big'
               && $rH1Str200->code === 200
               && $h1StrCount === 8_000_000
               && $rH1Str200Close->code === 200
               && $rH1Str200PeerClose->code === 200
               && $rH1Str303Close->code === 200
               && $imm413Ok
               && $imm200Ok,
            description: 'Item 30 HTTP/1.1 string body: early 413/200/3xx, held Connection: close abort, coalesced 100+413, and immediate peer close all pass'
         );

         // Batch 307 keep-alive (finishes upload and follows on same connection)
         $Batch307 = $mkH1();
         $Batch307->batch();
         $rH1Batch307 = $Batch307->request('POST', '/307', [], $big);
         $Batch307->drain();
         $Batch307->abort();

         // Batch early 413 isolation: early 413 closes & promotes queued healthy GET
         $BatchH1 = $mkH1();
         $BatchH1->batch();
         $rH1Batch413 = $BatchH1->request('POST', '/413', [], $big);
         $rH1BatchOk = $BatchH1->request('GET', '/fim');
         $BatchH1->drain();
         $BatchH1->abort();

         // Generator & on(Send)
         $rH1Gen413 = $mkH1()->request('POST', '/413', [], $gen());
         $sinkH1Gen = '';
         $CH1Gen200 = $mkH1();
         $rH1Gen200 = $CH1Gen200
            ->on(RequestEvents::Receive, static function (string $c) use (&$sinkH1Gen): void {
               $sinkH1Gen .= $c;
            })
            ->request('POST', '/200-drain', [], $gen());
         $h1GenBytes = $readPipe($h1Pipe, "H1:", 2.0);
         $CH1Gen200->abort();
         $rH1Gen303 = $mkH1()->request('POST', '/303', [], $gen());
         $rH1Gen200Close = $mkH1()->request('POST', '/200-close', [], $gen());
         $rH1SendEmpty200 = $mkH1()->on(RequestEvents::Send, $emptySrc)->request('POST', '/200-stall');
         $rH1SendEmpty303 = $mkH1()->on(RequestEvents::Send, $emptySrc)->request('POST', '/303');

         // Full-duplex Connection: close ping-pong
         $ppRecv = [];
         $ppNext = 'p1';
         $rH1PingPong = $mkH1()
            ->on(RequestEvents::Receive, static function (string $c) use (&$ppRecv, &$ppNext): void {
               $ppRecv[] = $c;
               $ppNext = count($ppRecv) === 1 ? 'p2' : null;
            })
            ->on(RequestEvents::Send, static function () use (&$ppNext): null|string {
               if ($ppNext === null) {
                  return null;
               }
               if ($ppNext === '') {
                  return '';
               }
               $out = $ppNext;
               $ppNext = '';
               return $out;
            })
            ->request('POST', '/bidi-close-pp');

         // Event-driven: early 413 on second request of keep-alive connection
         $ev413Code = 0;
         $EvH1 = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $EvH1->on(Events::ResponseReceive, static function ($Request, $Response) use ($EvH1, &$ev413Code, $big): void {
            if ($Request->URI === '/fim') {
               $EvH1->request('POST', '/413', [], $big);
               return;
            }
            $ev413Code = $Response->code;
            $EvH1->abort();
         });
         $EvH1->configure(new Configs(host: '127.0.0.1', port: $h1Port, enableHTTP2: false));
         $EvH1->request('GET', '/fim');
         $EvH1->connect();
         $EvH1->Event->loop();

         $h1GenCount = preg_match('/H1:(\d+)/', $h1GenBytes, $m2) === 1 ? (int) $m2[1] : 0;

         yield assert(
            assertion: $rH1Batch307->code === 200
               && $rH1Batch413->code === 413
               && $rH1BatchOk->code === 200
               && $rH1Gen413->code === 413
               && $rH1Gen200->code === 200
               && $sinkH1Gen === 'ok'
               && $h1GenCount >= 8_000_000
               && $rH1Gen303->code === 200
               && $rH1Gen200Close->code === 200
               && $rH1SendEmpty200->code === 200
               && $rH1SendEmpty303->code === 200
               && $rH1PingPong->code === 200
               && implode('|', $ppRecv) === 'ack:p1|ack:p2'
               && $ev413Code === 413,
            description: 'Item 30 HTTP/1.1 streaming, batch, and event-driven paths handle early responses and full-duplex Connection: close cleanly'
         );

         // Dedicated small-buffer listener (SO_RCVBUF=32KB) guarantees upload bytes remain
         // queued in $Connection->output when early 200 + extra bytes arrive (kills R2-1 flake)
         // and when caller deadlines expire inside Packages::writing() (pins R1-3).
         [$h1SmallPort] = $spawnH1(static function ($L): void {
            if (function_exists('socket_import_stream')) {
               $Sock = @socket_import_stream($L);
               if ($Sock !== false) {
                  @socket_set_option($Sock, SOL_SOCKET, SO_RCVBUF, 32768);
               }
            }
            $connSeq = 0;
            while ($s = @stream_socket_accept($L, 15)) {
               $connSeq++;
               stream_set_timeout($s, 5);
               while (($head = (string) @stream_get_line($s, 8192, "\r\n\r\n")) !== '') {
                  $path = explode(' ', $head)[1] ?? '/conn-id';
                  if ($path === '/conn-id') {
                     $cid = "c{$connSeq}";
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($cid) . "\r\n\r\n{$cid}");
                     continue;
                  }
                  if ($path === '/200-late-extra' || $path === '/200-coalesced-extra') {
                     $extra = "HTTP/1.1 299 Smuggled\r\nContent-Length: 4\r\n\r\nevil";
                     if ($path === '/200-coalesced-extra') {
                        @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok{$extra}");
                        usleep(100_000);
                     }
                     else {
                        @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                        usleep(50_000);
                        @fwrite($s, $extra);
                        usleep(50_000);
                     }
                     $cl = preg_match('/content-length:\s*(\d+)/i', $head, $m) ? (int) $m[1] : 0;
                     $bytes = 0;
                     while ($bytes < $cl && ($part = (string) @fread($s, 65536)) !== '') {
                        $bytes += strlen($part);
                     }
                     continue;
                  }
                  if ($path === '/200-slow-drain') {
                     @fwrite($s, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
                     usleep(60_000);
                     while (($part = (string) @fread($s, 8192)) !== '') {
                        usleep(150);
                     }
                     break;
                  }
               }
               @fclose($s);
            }
         });
         $mkH1Small = static function () use ($h1SmallPort): HTTP_Client_CLI {
            $C = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $C->configure(new Configs(host: '127.0.0.1', port: $h1SmallPort, enableHTTP2: false));
            $C->timeout = 10;
            return $C;
         };
         $shrinkSendBuf = static function (HTTP_Client_CLI $C): void {
            if (function_exists('socket_import_stream')) {
               foreach ($C->Connections->Connections as $Conn) {
                  $Sock = @socket_import_stream($Conn->Socket);
                  if ($Sock !== false) {
                     @socket_set_option($Sock, SOL_SOCKET, SO_SNDBUF, 32768);
                  }
               }
            }
         };

         $oneMBH1 = str_repeat('x', 1_000_000);

         $CLate = $mkH1Small();
         $cidBeforeLate = $CLate->request('GET', '/conn-id')->Body->raw;
         $shrinkSendBuf($CLate);
         $rLate = $CLate->request('POST', '/200-late-extra', [], $oneMBH1);
         $cidAfterLate = $CLate->request('GET', '/conn-id')->Body->raw;
         $CLate->abort();

         $CCoal = $mkH1Small();
         $cidBeforeCoal = $CCoal->request('GET', '/conn-id')->Body->raw;
         $shrinkSendBuf($CCoal);
         $rCoal = $CCoal->request('POST', '/200-coalesced-extra', [], $oneMBH1);
         $cidAfterCoal = $CCoal->request('GET', '/conn-id')->Body->raw;
         $CCoal->abort();

         // Owner Decision A3: stalled server after early 200 -> 0 Timeout (timeout, deadline, monotonicDeadline)
         $CStall1 = $mkH1();
         $CStall1->timeout = 0.8;
         $rH1StrStall = $CStall1->request('POST', '/200-stall', [], $big);
         $CStall2 = $mkH1();
         $CStall2->timeout = 0.8;
         $rH1GenStall = $CStall2->request('POST', '/200-stall', [], $gen());

         $CDl = $mkH1Small();
         $CDl->timeout = 30;
         $CDl->request('GET', '/conn-id');
         $shrinkSendBuf($CDl);
         $CDl->deadline = microtime(true) + 0.25;
         $rH1Deadline = $CDl->request('POST', '/200-slow-drain', [], $big);
         $CDl->abort();

         $CMono = $mkH1Small();
         $CMono->timeout = 30;
         $CMono->request('GET', '/conn-id');
         $shrinkSendBuf($CMono);
         $CMono->monotonicDeadline = (int) hrtime(true) + 250_000_000;
         $rH1MonoDeadline = $CMono->request('POST', '/200-slow-drain', [], $big);
         $CMono->abort();

         yield assert(
            assertion: $rLate->code === 200
               && $rLate->Body->raw === 'ok'
               && $cidBeforeLate !== $cidAfterLate
               && $rCoal->code === 200
               && $rCoal->Body->raw === 'ok'
               && $cidBeforeCoal !== $cidAfterCoal
               && $rH1StrStall->code === 0
               && $rH1StrStall->status === 'Timeout'
               && $rH1GenStall->code === 0
               && $rH1GenStall->status === 'Timeout'
               && $rH1Deadline->code === 0
               && $rH1Deadline->status === 'Timeout'
               && $rH1MonoDeadline->code === 0
               && $rH1MonoDeadline->status === 'Timeout',
            description: "HTTP/1.1 rejects unsolicited trailing bytes during answered uploads (late={$rLate->code}:{$cidBeforeLate}>{$cidAfterLate}, coal={$rCoal->code}:{$cidBeforeCoal}>{$cidAfterCoal}) and fails closed with 0 Timeout on A3 stall and caller deadlines (dl={$rH1Deadline->code}:{$rH1Deadline->status}, mono={$rH1MonoDeadline->code}:{$rH1MonoDeadline->status})"
         );

         // =====================================================================
         // 4. Item 30 (HTTP/2): early 200 finishes 8MB upload (drain & big-window
         //    onDataWrite completion), sibling upload never starves answered POST,
         //    on(Send) alternating '' completes, RST_STREAM/peer-close/303/413, A3
         // =====================================================================
         [$h2Port, $h2Pipe] = $spawnH2(static function ($L, $Pipe) use ($frame, $readExact): void {
            $held = [];
            while ($s = @stream_socket_accept($L, 15)) {
               if (!@stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER)) {
                  @fclose($s);
                  continue;
               }
               stream_set_timeout($s, 10);
               @fwrite($s, $frame(4, 0, 0));
               if ($readExact($s, 24) === null) {
                  @fclose($s);
                  continue;
               }
               $mode = '';
               $bodyBytes = 0;
               while (($hdr = $readExact($s, 9)) !== null) {
                  $len = unpack('N', "\0" . substr($hdr, 0, 3))[1];
                  $type = ord($hdr[3]);
                  $flags = ord($hdr[4]);
                  $sid = unpack('N', substr($hdr, 5))[1] & 0x7fffffff;
                  $payload = $len > 0 ? $readExact($s, $len) : '';
                  if ($payload === null) {
                     break;
                  }
                  if ($type === 4 && $flags === 0) {
                     @fwrite($s, $frame(4, 1, 0));
                     continue;
                  }
                  if ($type === 1) {
                     if (str_contains($payload, 'h2-200-drain')) {
                        $mode = 'drain';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                     }
                     else if (str_contains($payload, 'h2-200-bigwin')) {
                        $mode = 'bigwin';
                        // Grant 16 MiB window once, answer early, then stay silent (proves onDataWrite harvests $Session->done)
                        @fwrite(
                           $s,
                           $frame(4, 0, 0, pack('nN', 4, 16_777_216))
                           . $frame(8, 0, 0, pack('N', 16_777_216))
                           . $frame(8, 0, $sid, pack('N', 16_777_216))
                           . $frame(1, 4, $sid, "\x88")
                           . $frame(0, 1, $sid, 'ok')
                        );
                     }
                     else if (str_contains($payload, 'h2-warm-512k')) {
                        @fwrite(
                           $s,
                           $frame(4, 0, 0, pack('nN', 4, 524_288))
                           . $frame(8, 0, 0, pack('N', 524_288))
                           . $frame(1, 4, $sid, "\x88")
                           . $frame(0, 1, $sid, 'ok')
                        );
                     }
                     else if (str_contains($payload, 'h2-send-alt')) {
                        $mode = 'alt';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                     }
                     else if (str_contains($payload, 'h2-200-rst')) {
                        $mode = 'rst';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok') . $frame(3, 0, $sid, pack('N', 0)));
                     }
                     else if (str_contains($payload, 'h2-200-close')) {
                        $mode = 'close';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                        usleep(60_000);
                        break;
                     }
                     else if (str_contains($payload, 'h2-200-stall')) {
                        $mode = 'stall';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                        $held[] = $s;
                        break;
                     }
                     else if (str_contains($payload, 'h2-303')) {
                        $mode = '303';
                        @fwrite($s, $frame(1, 4, $sid, "\x08\x03303\x0f\x1f\x04/fim") . $frame(0, 1, $sid, 'ok'));
                     }
                     else if (str_contains($payload, 'h2-413')) {
                        $mode = '413';
                        @fwrite($s, $frame(1, 4, $sid, "\x08\x03413") . $frame(0, 1, $sid, 'ok'));
                     }
                     else if (str_contains($payload, 'h2-send-empty')) {
                        $mode = 'send-empty';
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                     }
                     else {
                        @fwrite($s, $frame(1, 4, $sid, "\x88") . $frame(0, 1, $sid, 'ok'));
                     }
                  }
                  if ($type === 3) {
                     @fwrite($Pipe, "RST:{$mode}\n");
                     if ($mode === '413' || $mode === 'send-empty' || $mode === 'alt') {
                        break;
                     }
                  }
                  if ($type === 0 && ($mode === 'drain' || $mode === 'bigwin' || $mode === 'alt')) {
                     $bodyBytes += $len;
                     if ($len > 0 && $mode !== 'bigwin') {
                        @fwrite($s, $frame(8, 0, 0, pack('N', $len)) . $frame(8, 0, $sid, pack('N', $len)));
                     }
                     if (($flags & 1) !== 0) {
                        @fwrite($Pipe, "H2:{$mode}:{$bodyBytes}\n");
                        break;
                     }
                  }
               }
               if ($mode !== 'stall' && is_resource($s)) {
                  @fclose($s);
               }
            }
         });

         $mkH2 = static function () use ($h2Port, $TLS): HTTP_Client_CLI {
            $C = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
            $C->configure(new Configs(host: '127.0.0.1', port: $h2Port, secure: $TLS));
            $C->timeout = 10;
            return $C;
         };

         $CH2Str200 = $mkH2();
         $rH2Str200 = $CH2Str200->request('POST', '/h2-200-drain', [], $big);
         $h2StrOut = $readPipe($h2Pipe, 'H2:drain:', 6.0);
         $CH2Str200->abort();

         $sinkH2Gen = '';
         $CH2Gen200 = $mkH2();
         $rH2Gen200 = $CH2Gen200
            ->on(RequestEvents::Receive, static function (string $c) use (&$sinkH2Gen): void {
               $sinkH2Gen .= $c;
            })
            ->request('POST', '/h2-200-drain', [], $gen());
         $h2GenOut = $readPipe($h2Pipe, 'H2:drain:', 6.0);
         $CH2Gen200->abort();

         // Silent big-window server proves onDataWrite harvests $Session->done (kills C18/C20/C21)
         // Keep client alive until server finishes reading buffered TLS frames before closing
         $oneMB = str_repeat('x', 1_000_000);
         $gen1MB = static function (): Generator {
            for ($i = 0; $i < 10; $i++) {
               yield str_repeat('x', 100_000);
            }
         };
         $CH2BigStr = $mkH2();
         $rH2BigStr = $CH2BigStr->request('POST', '/h2-200-bigwin', [], $oneMB);
         $h2BigStrOut = $readPipe($h2Pipe, 'H2:bigwin:', 6.0);
         $CH2BigStr->abort();

         $CH2BigGen = $mkH2();
         $rH2BigGen = $CH2BigGen->request('POST', '/h2-200-bigwin', [], $gen1MB());
         $h2BigGenOut = $readPipe($h2Pipe, 'H2:bigwin:', 6.0);
         $CH2BigGen->abort();

         // Alternating '' and <=10KB chunks via on(Send) on HTTP/2 completes all 200,000 bytes
         // Warm connection first so 512 KiB peer window is settled before stream 3 opens
         $altLeft = 200_000;
         $altToggle = 0;
         $CH2Alt = $mkH2();
         $CH2Alt->request('GET', '/h2-warm-512k');
         $rH2AltSend = $CH2Alt
            ->on(RequestEvents::Send, static function (int $budget) use (&$altLeft, &$altToggle): null|string {
               if ($altLeft <= 0) {
                  return null;
               }
               if (($altToggle++ % 2) === 1) {
                  return '';
               }
               $size = min(10_000, $budget, $altLeft);
               $altLeft -= $size;
               return str_repeat('s', $size);
            })
            ->request('POST', '/h2-send-alt');
         $h2AltOut = $readPipe($h2Pipe, 'H2:alt:', 6.0);
         $CH2Alt->abort();

         $rH2Rst = $mkH2()->request('POST', '/h2-200-rst', [], $big);
         $rH2PeerClose = $mkH2()->request('POST', '/h2-200-close', [], $big);
         $rH2Redir = $mkH2()->request('POST', '/h2-303', [], $big);

         $CH2413 = $mkH2();
         $rH2413 = $CH2413->request('POST', '/h2-413', [], $big);
         $rst413Out = $readPipe($h2Pipe, 'RST:413', 2.0);
         $CH2413->abort();

         $CH2Empty = $mkH2();
         $rH2SendEmpty = $CH2Empty->on(RequestEvents::Send, $emptySrc)->request('POST', '/h2-send-empty');
         $rstEmptyOut = $readPipe($h2Pipe, 'RST:send-empty', 2.0);
         $CH2Empty->abort();

         // Owner Decision A3 on HTTP/2: stalled server after early 200 -> 0 Timeout
         $CStallH2a = $mkH2();
         $CStallH2a->timeout = 0.8;
         $rH2StrStall = $CStallH2a->request('POST', '/h2-200-stall', [], $big);
         $CStallH2b = $mkH2();
         $CStallH2b->timeout = 0.8;
         $rH2GenStall = $CStallH2b->request('POST', '/h2-200-stall', [], $gen());

         // Sibling HTTP/2 upload starvation regression (R1-1): small POST A answered 200
         // must complete promptly while huge POST B keeps shared output non-empty
         [$h2SibPort] = $spawnH1(static function ($L) use ($frame, $readExact): void {
            if (function_exists('socket_import_stream')) {
               $Sock = @socket_import_stream($L);
               if ($Sock !== false) {
                  @socket_set_option($Sock, SOL_SOCKET, SO_RCVBUF, 32768);
               }
            }
            if ($s = @stream_socket_accept($L, 15)) {
               stream_set_timeout($s, 10);
               if ($readExact($s, 24) !== null) {
                  @fwrite($s, $frame(4, 0, 0, pack('nN', 4, 1_000_000_000)) . $frame(8, 0, 0, pack('N', 1_000_000_000)));
                  while (($hdr = $readExact($s, 9)) !== null) {
                     $len = unpack('N', "\0" . substr($hdr, 0, 3))[1];
                     $type = ord($hdr[3]);
                     $flags = ord($hdr[4]);
                     $sid = unpack('N', substr($hdr, 5))[1] & 0x7fffffff;
                     $payload = $len > 0 ? $readExact($s, $len) : '';
                     if ($payload === null) {
                        break;
                     }
                     if ($type === 4 && $flags === 0) {
                        @fwrite($s, $frame(4, 1, 0));
                     }
                     if ($type === 1 && $sid === 1) {
                        @fwrite($s, $frame(1, 5, 1, "\x88"));
                     }
                     if ($type === 0 && $sid === 3 && ($flags & 1) !== 0) {
                        @fwrite($s, $frame(1, 4, 3, "\x88") . $frame(0, 1, 3, 'A'));
                     }
                     if ($type === 0 && $sid === 5) {
                        if ($len > 0) {
                           @fwrite($s, $frame(8, 0, 5, pack('N', $len)));
                        }
                        usleep(2000);
                        if (($flags & 1) !== 0) {
                           @fwrite($s, $frame(1, 4, 5, "\x88") . $frame(0, 1, 5, 'B'));
                        }
                     }
                  }
               }
               @fclose($s);
            }
         });
         $CSib = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $CSib->configure(new Configs(host: '127.0.0.1', port: $h2SibPort, enableHTTP2: true, pool: ['max' => 1]));
         $CSib->timeout = 5;
         $CSib->maxRetries = 0;
         $CSib->request('GET', '/warm');
         if (function_exists('socket_import_stream')) {
            foreach ($CSib->Connections->Connections as $Conn) {
               $Sock = @socket_import_stream($Conn->Socket);
               if ($Sock !== false) {
                  @socket_set_option($Sock, SOL_SOCKET, SO_SNDBUF, 32768);
               }
            }
         }
         $CSib->batch();
         $rSibA = $CSib->request('POST', '/a', [], 'small');
         $rSibB = $CSib->request('POST', '/b', [], str_repeat('b', 4_000_000));
         $CSib->drain();
         $CSib->abort();

         $h2StrCount = preg_match('/H2:drain:(\d+)/', $h2StrOut, $m3) === 1 ? (int) $m3[1] : 0;
         $h2GenCount = preg_match('/H2:drain:(\d+)/', $h2GenOut, $m4) === 1 ? (int) $m4[1] : 0;
         $h2BigStrCount = preg_match('/H2:bigwin:(\d+)/', $h2BigStrOut, $m5) === 1 ? (int) $m5[1] : 0;
         $h2BigGenCount = preg_match('/H2:bigwin:(\d+)/', $h2BigGenOut, $m6) === 1 ? (int) $m6[1] : 0;
         $h2AltCount = preg_match('/H2:alt:(\d+)/', $h2AltOut, $m7) === 1 ? (int) $m7[1] : 0;

         yield assert(
            assertion: $rH2Str200->code === 200
               && $h2StrCount === 8_000_000
               && $rH2Gen200->code === 200
               && $sinkH2Gen === 'ok'
               && $h2GenCount === 8_000_000
               && $rH2BigStr->code === 200
               && $h2BigStrCount === 1_000_000
               && $rH2BigGen->code === 200
               && $h2BigGenCount === 1_000_000
               && $rH2AltSend->code === 200
               && $h2AltCount === 200_000
               && $rSibA->code === 200
               && $rSibA->Body->raw === 'A',
            description: "Item 30 HTTP/2: early 200 drains upload (str={$rH2Str200->code}:{$h2StrCount}, gen={$rH2Gen200->code}:{$h2GenCount}, bigStr={$rH2BigStr->code}:{$h2BigStrCount}, bigGen={$rH2BigGen->code}:{$h2BigGenCount}, alt={$rH2AltSend->code}:{$h2AltCount}, sib={$rSibA->code}:{$rSibA->Body->raw})"
         );

         yield assert(
            assertion: $rH2Rst->code === 200
               && $rH2PeerClose->code === 200
               && $rH2Redir->code === 200
               && $rH2413->code === 413
               && str_contains($rst413Out, 'RST:413')
               && $rH2SendEmpty->code === 200
               && str_contains($rstEmptyOut, 'RST:send-empty')
               && $rH2StrStall->code === 0
               && $rH2StrStall->status === 'Timeout'
               && $rH2GenStall->code === 0
               && $rH2GenStall->status === 'Timeout',
            description: 'Item 30 HTTP/2: honors RST_STREAM(NO_ERROR)/peer-close, redirects 303, flushes RST_STREAM on 413/empty-Send, and A3 stall fails closed with 0 Timeout'
         );
      }
      finally {
         foreach ($pipes as $Pipe) {
            if (is_resource($Pipe)) {
               @fclose($Pipe);
            }
         }
         foreach ($pids as $pid) {
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $st);
         }
         @unlink($pemPath);
      }
   }
);
