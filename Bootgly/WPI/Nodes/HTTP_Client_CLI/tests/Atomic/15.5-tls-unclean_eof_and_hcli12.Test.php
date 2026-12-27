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
use const STREAM_CLIENT_CONNECT;
use const STREAM_CRYPTO_METHOD_TLSv1_2_SERVER;
use const STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SHUT_WR;
use function assert;
use function class_exists;
use function count;
use function dechex;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_put_contents;
use function fread;
use function fwrite;
use function in_array;
use function is_executable;
use function microtime;
use function openssl_csr_new;
use function openssl_csr_sign;
use function openssl_pkey_export;
use function openssl_pkey_new;
use function openssl_x509_export;
use function ord;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_kill;
use function posix_setpgid;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function socket_accept;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_import_stream;
use function socket_listen;
use function socket_read;
use function socket_set_option;
use function socket_write;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function stream_context_create;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_enable_crypto;
use function stream_socket_get_name;
use function stream_socket_sendto;
use function stream_socket_server;
use function stream_socket_shutdown;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;
use function usleep;
use Closure;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Configs;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Events;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Io\Poll\Context;


return new Test(
   description: 'TLS close-delimited framing accepts split close_notify while rejecting bare FIN, fake 5B headers and corrupt records (HCLI-49), and event-driven Expect: 100-continue & trailer reset work (HCLI-12)',
   test: function () {
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      // # 1. HCLI-49: TLS close-delimited truncation detection (Select + Poll)
      $pemPath = (string) tempnam(sys_get_temp_dir(), 'hcli155');
      $pkey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
      $csr = openssl_csr_new(['commonName' => 'localhost'], $pkey, ['digest_alg' => 'sha256']);
      $x509 = openssl_csr_sign($csr, null, $pkey, 1, ['digest_alg' => 'sha256']);
      openssl_x509_export($x509, $certOut);
      openssl_pkey_export($pkey, $keyOut);
      file_put_contents($pemPath, $certOut . $keyOut);

      $runTLS = static function (string $mode, string $Loop) use ($pemPath): array {
         $ctx = stream_context_create(['ssl' => ['local_cert' => $pemPath, 'verify_peer' => false]]);
         $Srv = stream_socket_server('tcp://127.0.0.1:0', $e, $m, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
         [, $port] = explode(':', (string) stream_socket_get_name($Srv, false));

         // Relay-based modes for split close_notify (tail-3 and header-2) and forged 5-byte TLS headers
         $relayModes = ['split_cn_tail3', 'split_cn_hdr2', 'fake5_fin', 'fake5_10trash_fin'];
         if (in_array($mode, $relayModes, true)) {
            $Relay = stream_socket_server('tcp://127.0.0.1:0', $re, $rm);
            [, $rport] = explode(':', (string) stream_socket_get_name($Relay, false));

            $pid = pcntl_fork();
            if ($pid === 0) {
               @posix_setpgid(0, 0);
               $c = @stream_socket_accept($Relay, 5);
               $u = @stream_socket_client("tcp://127.0.0.1:{$port}", $ce, $cm, 5);
               $s = @stream_socket_accept($Srv, 5);
               if ($c !== false && $u !== false && $s !== false) {
                  $spid = pcntl_fork();
                  if ($spid === 0) {
                     @fclose($Relay);
                     @fclose($c);
                     @fclose($u);
                     @fclose($Srv);
                     @stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
                     @fread($s, 1024);
                     @fwrite($s, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\npartial");
                     @fclose($s);
                     exit(0);
                  }
                  @fclose($s);
                  @fclose($Srv);
                  stream_set_blocking($c, false);
                  stream_set_blocking($u, false);
                  $sentReq = false;
                  $buf = '';
                  $done = false;
                  $dl = microtime(true) + 3.0;
                  while (microtime(true) < $dl && $done === false) {
                     $r = [$c, $u];
                     $w = null;
                     $ex = null;
                     if (@stream_select($r, $w, $ex, 0, 20_000) > 0) {
                        if (in_array($c, $r, true)) {
                           $d = @fread($c, 65535);
                           if ($d !== '' && $d !== false) {
                              @fwrite($u, $d);
                              if (ord($d[0]) === 23) {
                                 $sentReq = true;
                              }
                           }
                        }
                        if (in_array($u, $r, true)) {
                           $d = @fread($u, 65535);
                           if ($d === '' || $d === false) {
                              if (feof($u)) {
                                 $done = true;
                              }
                           }
                           else if ($sentReq === false) {
                              @fwrite($c, $d);
                           }
                           else {
                              $buf .= $d;
                           }
                        }
                     }
                  }
                  $records = [];
                  $pos = 0;
                  $len = strlen($buf);
                  while ($pos + 5 <= $len) {
                     $rlen = (ord($buf[$pos + 3]) << 8) | ord($buf[$pos + 4]);
                     if ($pos + 5 + $rlen > $len) {
                        break;
                     }
                     $records[] = substr($buf, $pos, 5 + $rlen);
                     $pos += 5 + $rlen;
                  }
                  stream_set_blocking($c, true);
                  $nRec = count($records);
                  for ($i = 0; $i < $nRec - 1; $i++) {
                     @fwrite($c, $records[$i]);
                  }
                  usleep(30_000);
                  if ($mode === 'split_cn_tail3' && $nRec > 0) {
                     $last = $records[$nRec - 1];
                     @fwrite($c, substr($last, 0, strlen($last) - 3));
                     usleep(30_000);
                     @fwrite($c, substr($last, -3));
                  }
                  else if ($mode === 'split_cn_hdr2' && $nRec > 0) {
                     $last = $records[$nRec - 1];
                     @fwrite($c, substr($last, 0, 2));
                     usleep(30_000);
                     @fwrite($c, substr($last, 2));
                  }
                  else if ($mode === 'fake5_fin') {
                     @fwrite($c, "\x17\x03\x03\x00\x20");
                  }
                  else if ($mode === 'fake5_10trash_fin') {
                     @fwrite($c, "\x17\x03\x03\x00\x20" . str_repeat('A', 10));
                  }
                  @fclose($c);
                  @fclose($u);
                  pcntl_waitpid($spid, $sst);
               }
               @fclose($Relay);
               exit(0);
            }
            fclose($Relay);
            fclose($Srv);
            $connectPort = (int) $rport;
         }
         else {
            $pid = pcntl_fork();
            if ($pid === 0) {
               $C = @stream_socket_accept($Srv, 5);
               if ($C !== false) {
                  $sk = socket_import_stream($C);
                  if ($sk !== false) {
                     @socket_set_option($sk, SOL_TCP, 1, 1); // TCP_NODELAY
                  }
                  $tlsMethod = str_starts_with($mode, 'tls12_')
                     ? STREAM_CRYPTO_METHOD_TLSv1_2_SERVER
                     : (STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
                  @stream_socket_enable_crypto($C, true, $tlsMethod);
                  @fread($C, 4096);
                  $out = "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\npartial";
                  if ($mode === 'clean_cork' || $mode === 'tls12_clean_cork') {
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 1); // TCP_CORK
                     }
                     @fwrite($C, $out);
                     @stream_socket_enable_crypto($C, false);
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 0);
                     }
                     @fclose($C);
                  }
                  else if ($mode === 'bare_fin' || $mode === 'tls12_bare_fin') {
                     @fwrite($C, $out);
                     usleep(20_000);
                     @stream_socket_shutdown($C, STREAM_SHUT_WR);
                     usleep(200_000);
                     posix_kill(posix_getpid(), SIGKILL);
                  }
                  else if ($mode === 'bare_fin_cork') {
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 1);
                     }
                     @fwrite($C, $out);
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 0);
                     }
                     @stream_socket_shutdown($C, STREAM_SHUT_WR);
                     usleep(200_000);
                     posix_kill(posix_getpid(), SIGKILL);
                  }
                  else if ($mode === 'source_write_bare_fin') {
                     // Send partial close-delimited 200 OK, then bare FIN + kill while client $Source writes (proves Packages::fail() never sets peerEOF on TLS!)
                     @fwrite($C, $out);
                     usleep(10_000);
                     @stream_socket_shutdown($C, STREAM_SHUT_WR);
                     posix_kill(posix_getpid(), SIGKILL);
                  }
                  else if ($mode === 'corrupt_cork') {
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 1);
                     }
                     @fwrite($C, $out);
                     @stream_socket_sendto($C, "\x17\x03\x03\x00\x20" . str_repeat('Z', 32));
                     if ($sk !== false) {
                        @socket_set_option($sk, SOL_TCP, 3, 0);
                     }
                     usleep(100_000);
                     posix_kill(posix_getpid(), SIGKILL);
                  }
               }
               @fclose($Srv);
               exit(0);
            }
            fclose($Srv);
            $connectPort = (int) $port;
         }

         try {
            $Client = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections = $Client->Connections;
               $Poll = new Poll($Connections);
               Closure::bind(static function (TCP_Client_CLI $Target, Poll $Event): void {
                  $Target->Event = $Event;
               }, null, TCP_Client_CLI::class)($Client, $Poll);
            }
            $Client->configure(new Configs(
               host: '127.0.0.1',
               port: $connectPort,
               secure: ['verify_peer' => false, 'verify_peer_name' => false],
               enableHTTP2: false
            ));
            $Client->timeout = 2.0;
            if ($mode === 'source_write_bare_fin') {
               $chunksSent = 0;
               $R = $Client
                  ->on(RequestEvents::Receive, static function (): void {})
                  ->on(RequestEvents::Send, static function () use (&$chunksSent): null|string {
                     if ($chunksSent >= 32) {
                        return null;
                     }
                     $chunksSent++;
                     return str_repeat('W', 16_384);
                  })
                  ->request('POST', '/upload');
            }
            else {
               $R = $Client->request('GET', '/');
            }
            $Client->abort();

            return ['code' => $R->code, 'status' => $R->status, 'body' => $R->Body->raw];
         }
         finally {
            @posix_kill(-$pid, SIGKILL);
            @posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $st);
         }
      };

      try {
         foreach ($Loops as $Loop) {
            $loopName = $Loop === Poll::class ? 'Poll' : 'Select';
            $clean = $runTLS('clean_cork', $Loop);
            $tls12Clean = $runTLS('tls12_clean_cork', $Loop);
            $tls12Bare = $runTLS('tls12_bare_fin', $Loop);
            $splitCn = $runTLS('split_cn_tail3', $Loop);
            $splitHdr = $runTLS('split_cn_hdr2', $Loop);
            $bare = $runTLS('bare_fin', $Loop);
            $bareCork = $runTLS('bare_fin_cork', $Loop);
            $fake5 = $runTLS('fake5_fin', $Loop);
            $fake5Trash = $runTLS('fake5_10trash_fin', $Loop);
            $corrupt = $runTLS('corrupt_cork', $Loop);
            $srcWriteFin = $runTLS('source_write_bare_fin', $Loop);

            yield assert(
               assertion: $clean['code'] === 200
                  && $clean['body'] === 'partial'
                  && $tls12Clean['code'] === 200
                  && $tls12Clean['body'] === 'partial'
                  && $tls12Bare['code'] === 0 && $tls12Bare['status'] !== 'Timeout'
                  && $splitCn['code'] === 200
                  && $splitCn['body'] === 'partial'
                  && $splitHdr['code'] === 200
                  && $splitHdr['body'] === 'partial'
                  && $bare['code'] === 0 && $bare['status'] !== 'Timeout'
                  && $bareCork['code'] === 0 && $bareCork['status'] !== 'Timeout'
                  && $fake5['code'] === 0 && $fake5['status'] !== 'Timeout'
                  && $fake5Trash['code'] === 0 && $fake5Trash['status'] !== 'Timeout'
                  && $corrupt['code'] === 0 && $corrupt['status'] !== 'Timeout'
                  && $srcWriteFin['code'] === 0 && $srcWriteFin['status'] !== 'Timeout',
               description: "HCLI-49 ({$loopName}): clean/TLS1.2/split-tail/split-hdr2 close_notify return 200 while bare FIN, TLS1.2 bare FIN, fake5, corrupt and \$Source write bare-FIN ({$srcWriteFin['code']}:{$srcWriteFin['status']}) fail"
            );

            // D33 NET-M1 / M3a: real TLS 1.2 non-alert HelloRequest (0x16) coalesced with bare TCP FIN must be refused
            if (is_executable('/usr/bin/openssl')) {
               $SrvProbe = stream_socket_server('tcp://127.0.0.1:0', $pe1, $pm1);
               [, $sPort] = explode(':', (string) stream_socket_get_name($SrvProbe, false));
               fclose($SrvProbe);
               $MitmSrv = stream_socket_server('tcp://127.0.0.1:0', $pe2, $pm2);
               [, $mPort] = explode(':', (string) stream_socket_get_name($MitmSrv, false));

               $Proc = proc_open(
                  ['/usr/bin/openssl', 's_server', '-accept', "127.0.0.1:{$sPort}", '-cert', $pemPath, '-key', $pemPath, '-tls1_2'],
                  [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $Pipes
               );
               stream_set_blocking($Pipes[1], false);
               stream_set_blocking($Pipes[2], false);
               usleep(250_000);

               $pidDrv = pcntl_fork();
               if ($pidDrv === 0) {
                  fclose($MitmSrv);
                  $obuf = '';
                  $dl = microtime(true) + 5.0;
                  while (microtime(true) < $dl) {
                     $r = [$Pipes[1]];
                     $w = $e = null;
                     if (@stream_select($r, $w, $e, 0, 50_000) > 0) {
                        $c = @fread($Pipes[1], 4096);
                        if ($c !== '' && $c !== false) {
                           $obuf .= $c;
                           if (str_contains($obuf, 'Host:')) {
                              usleep(40_000);
                              @fwrite($Pipes[0], "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\nPARTIAL_TLS12_" . str_repeat('X', 400) . "\n");
                              @fflush($Pipes[0]);
                              usleep(180_000);
                              @fwrite($Pipes[0], "r\n");
                              @fflush($Pipes[0]);
                              usleep(220_000);
                              @fwrite($Pipes[0], "SECOND_HALF_DROPPED_" . str_repeat('Y', 400) . "\n");
                              @fflush($Pipes[0]);
                              usleep(300_000);
                              break;
                           }
                        }
                     }
                  }
                  exit(0);
               }

               $pidRelay = pcntl_fork();
               if ($pidRelay === 0) {
                  $cSock = @stream_socket_accept($MitmSrv, 5);
                  $uSock = @stream_socket_client("tcp://127.0.0.1:{$sPort}", $ce1, $cm1, 3);
                  if ($cSock !== false && $uSock !== false) {
                     stream_set_blocking($cSock, false);
                     stream_set_blocking($uSock, false);
                     $s2c = '';
                     $sawBody = false;
                     $cut = false;
                     $dl = microtime(true) + 5.0;
                     while (microtime(true) < $dl && $cut === false) {
                        $r = [$cSock, $uSock];
                        $w = $e = null;
                        if (@stream_select($r, $w, $e, 0, 50_000) > 0) {
                           if (in_array($cSock, $r, true)) {
                              $d = @fread($cSock, 65536);
                              if ($d === '' || $d === false) {
                                 break;
                              }
                              @fwrite($uSock, $d);
                           }
                           if (in_array($uSock, $r, true)) {
                              $d = @fread($uSock, 65536);
                              if ($d === '' || $d === false) {
                                 break;
                              }
                              $s2c .= $d;
                              while (strlen($s2c) >= 5) {
                                 $rtype = ord($s2c[0]);
                                 $rlen = (ord($s2c[3]) << 8) | ord($s2c[4]);
                                 if (strlen($s2c) < 5 + $rlen) {
                                    break;
                                 }
                                 $rec = substr($s2c, 0, 5 + $rlen);
                                 $s2c = substr($s2c, 5 + $rlen);
                                 if ($sawBody === false) {
                                    @fwrite($cSock, $rec);
                                    if ($rtype === 0x17 && $rlen >= 420 && $rlen <= 600) {
                                       $sawBody = true;
                                    }
                                 }
                                 else {
                                    @fwrite($cSock, $rec);
                                    @stream_socket_shutdown($cSock, STREAM_SHUT_WR);
                                    $cut = true;
                                    break;
                                 }
                              }
                           }
                        }
                     }
                     @fclose($cSock);
                     @fclose($uSock);
                  }
                  @fclose($MitmSrv);
                  exit(0);
               }
               fclose($MitmSrv);

               $Tls12HrClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
               if ($Loop === Poll::class) {
                  $HrConnections = $Tls12HrClient->Connections;
                  $HrPoll = new Poll($HrConnections);
                  Closure::bind(static function (TCP_Client_CLI $Target, Poll $Event): void {
                     $Target->Event = $Event;
                  }, null, TCP_Client_CLI::class)($Tls12HrClient, $HrPoll);
               }
               $Tls12HrClient->timeout = 4;
               $Tls12HrClient->configure(new Configs(
                  host: '127.0.0.1',
                  port: (int) $mPort,
                  secure: ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
                  enableHTTP2: false,
               ));
               try {
                  $Tls12HrResp = $Tls12HrClient->request('GET', '/tls12-nonalert');
                  $Tls12HrClient->abort();
               }
               finally {
                  pcntl_waitpid($pidRelay, $sRelay);
                  pcntl_waitpid($pidDrv, $sDrv);
                  if ($Proc !== false) {
                     proc_terminate($Proc, SIGKILL);
                     foreach ($Pipes as $P) {
                        @fclose($P);
                     }
                     proc_close($Proc);
                  }
               }

               yield assert(
                  assertion: $Tls12HrResp->code === 0 && in_array($Tls12HrResp->status, ['Connection Lost', 'Truncated Response'], true),
                  description: "HCLI-49 / D33 NET-M1 ({$loopName}): TLS 1.2 non-alert HelloRequest (0x16) coalesced with bare TCP FIN fails as unclean EOF (got {$Tls12HrResp->code}:{$Tls12HrResp->status})"
               );
            }
         }

         // Direct Packages::fail() unit-on-wire pin for R2-B1: on an encrypted TLS socket whose peer
         // sent a bare TCP FIN (causing PHP `@feof()` to return true under SSL_OP_IGNORE_UNEXPECTED_EOF),
         // Packages::fail() MUST NOT set `$Connection->peerEOF = true`.
         $FailCtx = stream_context_create(['ssl' => ['local_cert' => $pemPath, 'verify_peer' => false]]);
         $FailSrv = stream_socket_server('tcp://127.0.0.1:0', $fe, $fm, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $FailCtx);
         [, $fport] = explode(':', (string) stream_socket_get_name($FailSrv, false));
         $fpid = pcntl_fork();
         if ($fpid === 0) {
            $FS = @stream_socket_accept($FailSrv, 5);
            if ($FS !== false) {
               @stream_socket_enable_crypto($FS, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
               @fwrite($FS, "HTTP/1.1 200 OK\r\nConnection: close\r\n\r\npartial");
               usleep(10_000);
               @stream_socket_shutdown($FS, STREAM_SHUT_WR);
               usleep(500_000);
               posix_kill(posix_getpid(), SIGKILL);
            }
            @fclose($FailSrv);
            exit(0);
         }
         fclose($FailSrv);
         try {
            $CliCtx = stream_context_create(['ssl' => ['verify_peer' => false, 'verify_peer_name' => false]]);
            $CLI = stream_socket_client("tcp://127.0.0.1:{$fport}", $ce, $cm, 5, STREAM_CLIENT_CONNECT, $CliCtx);
            $Conn = $CLI !== false ? new Connection($CLI, secure: true) : null;
            $gotPartial = '';
            $eofObserved = false;
            if ($CLI !== false && $Conn !== null) {
               stream_set_blocking($CLI, false);
               $dl = microtime(true) + 1.0;
               while (microtime(true) < $dl && $eofObserved === false) {
                  $chunk = @fread($CLI, 4096);
                  if ($chunk !== false && $chunk !== '') {
                     $gotPartial .= $chunk;
                  }
                  if (@feof($CLI)) {
                     $eofObserved = true;
                     break;
                  }
                  usleep(5_000);
               }
               $Conn->fail($CLI, 'write', 0);
            }
            yield assert(
               assertion: $Conn !== null
                  && $Conn->encrypted === true
                  && str_contains($gotPartial, 'partial')
                  && $eofObserved === true
                  && $Conn->peerEOF === false,
               description: 'HCLI-49 (R2-B1): Packages::fail() never sets peerEOF on encrypted TLS socket even when @feof() returns true after bare TCP FIN'
            );
         }
         finally {
            @posix_kill($fpid, SIGKILL);
            pcntl_waitpid($fpid, $fst);
         }
      }
      finally {
         @unlink($pemPath);
      }

      // # 2. HCLI-12 & event-driven keep-alive trailer reset:
      //      (a) Event-driven Expect: 100-continue + keep-alive auto-send X-Expect + stale trailer reset across keep-alive
      //      (b) Sync $Source with Expect: 100-continue
      $L = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
      socket_set_option($L, SOL_SOCKET, SO_REUSEADDR, 1);
      socket_bind($L, '127.0.0.1', 0);
      socket_listen($L, 8);
      socket_getsockname($L, $addr, $port);

      $pid = pcntl_fork();
      if ($pid === 0) {
         // Connection 1: event-driven Expect: 100-continue -> chunked response WITH trailer (keep-alive),
         // followed on SAME socket by auto-sent X-Expect request -> response WITHOUT trailers
         $P1 = @socket_accept($L);
         if ($P1 !== false) {
            $h = '';
            while (str_contains($h, "\r\n\r\n") === false) {
               $c = @socket_read($P1, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $h .= $c;
            }
            @socket_write($P1, "HTTP/1.1 100 Continue\r\n\r\n");
            $body = (string) @socket_read($P1, 4096);
            $out = "echo:{$body}";
            $hex = dechex(strlen($out));
            @socket_write($P1, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n{$hex}\r\n{$out}\r\n0\r\nX-Check: stale123\r\n\r\n");

            // Request 2 on SAME keep-alive socket: X-Expect must arrive WITH body immediately, no trailers in response
            $raw2 = '';
            $wait2 = microtime(true) + 1.0;
            while (microtime(true) < $wait2 && str_contains($raw2, 'BODY-X') === false) {
               $c = @socket_read($P1, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $raw2 .= $c;
            }
            $out2 = str_contains($raw2, 'BODY-X') ? 'GOT2' : 'MISSING2';
            @socket_write($P1, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($out2) . "\r\nConnection: keep-alive\r\n\r\n{$out2}");

            // Request 3 on SAME keep-alive socket: chunked with trailer, then Request 4 fails pre-head -> trailers must be cleared!
            $raw3 = '';
            while (str_contains($raw3, "\r\n\r\n") === false) {
               $c = @socket_read($P1, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $raw3 .= $c;
            }
            @socket_write($P1, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: keep-alive\r\n\r\n2\r\nok\r\n0\r\nX-Check: prefail\r\n\r\n");

            $raw4 = '';
            while (str_contains($raw4, "\r\n\r\n") === false) {
               $c = @socket_read($P1, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $raw4 .= $c;
            }
            @socket_write($P1, "NOT_HTTP\r\n\r\n");
            @socket_close($P1);
         }

         // Connection 2: Sync $Source with Expect: 100-continue
         $P2 = @socket_accept($L);
         if ($P2 !== false) {
            $h2 = '';
            while (str_contains($h2, "\r\n\r\n") === false) {
               $c = @socket_read($P2, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $h2 .= $c;
            }
            @socket_write($P2, "HTTP/1.1 100 Continue\r\n\r\n");
            $srcRaw = '';
            while (str_contains($srcRaw, "0\r\n\r\n") === false) {
               $c = @socket_read($P2, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $srcRaw .= $c;
            }
            $out3 = str_contains($srcRaw, 'SRC-100') ? 'SRC-OK' : 'SRC-MISS';
            @socket_write($P2, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($out3) . "\r\nConnection: close\r\n\r\n{$out3}");
            @socket_close($P2);
         }

         // Connection 3: Sync buffered X-Expect: 100-continue via send() must NOT defer body
         $P3 = @socket_accept($L);
         if ($P3 !== false) {
            $rawS = '';
            $wS = microtime(true) + 1.0;
            while (microtime(true) < $wS && str_contains($rawS, 'SEND-X') === false) {
               $c = @socket_read($P3, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $rawS .= $c;
            }
            $out4 = str_contains($rawS, 'SEND-X') ? 'SEND-GOT' : 'SEND-MISS';
            @socket_write($P3, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($out4) . "\r\nConnection: close\r\n\r\n{$out4}");
            @socket_close($P3);
         }

         // Connection 4: Sync $Source X-Expect: 100-continue via send() must NOT defer $Source
         $P4 = @socket_accept($L);
         if ($P4 !== false) {
            $rawSS = '';
            $wSS = microtime(true) + 1.0;
            while (microtime(true) < $wSS && str_contains($rawSS, "0\r\n\r\n") === false) {
               $c = @socket_read($P4, 4096);
               if ($c === false || $c === '') {
                  break;
               }
               $rawSS .= $c;
            }
            $out5 = str_contains($rawSS, 'SRC-SEND-X') ? 'SRC-SEND-GOT' : 'SRC-SEND-MISS';
            @socket_write($P4, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($out5) . "\r\nConnection: close\r\n\r\n{$out5}");
            @socket_close($P4);
         }

         @socket_close($L);
         exit(0);
      }
      socket_close($L);

      try {
         $Ev = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Ev->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $evStep = 0;
         $ev1 = '';
         $ev1Trailers = [];
         $ev2 = '';
         $ev2Trailers = ['not-run' => '1'];
         $ev4Code = -1;
         $ev4Trailers = ['not-run' => '1'];

         $Ev->on(Events::ResponseReceive, static function (Request $Req, Response $Resp) use (
            &$evStep, &$ev1, &$ev1Trailers, &$ev2, &$ev2Trailers, &$ev4Code, &$ev4Trailers, $Ev
         ): void {
            $evStep++;
            if ($evStep === 1) {
               $ev1 = "{$Resp->code}:{$Resp->Body->raw}";
               $ev1Trailers = $Resp->trailers;
               $Ev->request('POST', '/x', ['X-Expect' => '100-continue'], 'BODY-X');
            }
            else if ($evStep === 2) {
               $ev2 = "{$Resp->code}:{$Resp->Body->raw}";
               $ev2Trailers = $Resp->trailers;
               $Ev->request('GET', '/same');
            }
            else if ($evStep === 3) {
               // Reuse identical Request object (`GET /same`) -> cycle 4 fails pre-head!
               $Ev->request('GET', '/same');
            }
            else {
               $ev4Code = $Resp->code;
               $ev4Trailers = $Resp->trailers;
               $Ev->Event->destroy();
            }
         });
         // Watchdog timer prevents suite hang on regression
         $Ev->Event->defer(microtime(true) + 2.0, static function () use ($Ev): void {
            $Ev->Event->destroy();
         });
         $Ev->request('POST', '/up', ['Expect' => '100-continue'], 'PAYLOAD-42');
         $Ev->connect();
         $Ev->Event->loop();
         $Ev->abort();

         // Sync $Source with Expect: 100-continue, plus sync buffered & $Source X-Expect via send()
         $Sync = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_TEST);
         $Sync->configure(new Configs(host: '127.0.0.1', port: $port, enableHTTP2: false));
         $Sync->timeout = 2;
         $srcDone = false;
         $RSrc100 = $Sync->on(RequestEvents::Send, static function () use (&$srcDone): null|string {
            if ($srcDone) {
               return null;
            }
            $srcDone = true;
            return 'SRC-100';
         })->request('POST', '/src100', ['Expect' => '100-continue']);
         $RSendX = $Sync->request('POST', '/sendx', ['X-Expect' => '100-continue'], 'SEND-X');
         $srcXDone = false;
         $RSrcSendX = $Sync->on(RequestEvents::Send, static function () use (&$srcXDone): null|string {
            if ($srcXDone) {
               return null;
            }
            $srcXDone = true;
            return 'SRC-SEND-X';
         })->request('POST', '/srcsendx', ['X-Expect' => '100-continue']);
         $Sync->abort();

         yield assert(
            assertion: $ev1 === '200:echo:PAYLOAD-42'
               && $ev1Trailers === ['x-check' => 'stale123']
               && $ev2 === '200:GOT2'
               && $ev2Trailers === []
               && $ev4Code === 0
               && $ev4Trailers === []
               && $RSrc100->code === 200
               && $RSrc100->Body->raw === 'SRC-OK'
               && $RSendX->code === 200
               && $RSendX->Body->raw === 'SEND-GOT'
               && $RSrcSendX->code === 200
               && $RSrcSendX->Body->raw === 'SRC-SEND-GOT',
            description: "HCLI-12 & keep-alive trailer reset: Expect 100-continue ({$ev1}), auto-send/send() X-Expect ({$ev2}/{$RSendX->Body->raw}/{$RSrcSendX->Body->raw}), pre-head failure trailer clear and \$Source 100-continue ({$RSrc100->Body->raw}) all pass"
         );
      }
      finally {
         posix_kill($pid, SIGKILL);
         pcntl_waitpid($pid, $st);
      }
   }
);
