<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Holding;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;


/**
 * H-HSC-15 — HTTP/1.1 pipelining cap (`Decoder_::MAX_PIPELINE = 64`):
 * - Pre-flight rejects >=64 pipelined bodyless / `Content-Length: 0` sub-heads
 *   (>=65 total) on the first pipelined dispatch, flushing Request #1's
 *   gathered response cleanly via `finish()` without discarding it or adding
 *   an unsolicited extra status line (while skipping CRLF padding between
 *   requests and sparing deferred routes that install `Decoder_Holding` on Req #1);
 * - Exact-64 pipelines (including trailing partial head or CRLF) complete and
 *   flush all 64 responses; a complete 65th bodyful request flushes the 64
 *   executed responses and appends `429 Too Many Requests` before closing,
 *   while an incomplete >= 16 KiB 65th tail rejects immediately with `431`;
 * - Split leading `\r` / `\n` padding across reads still obeys `MAX_LEADING_CRLF`;
 * - Under write backpressure, owed responses cap at 64 BEFORE decoding (no
 *   double-counting on split requests, flushed incomplete tails counted,
 *   `> GATHER` full flushes reset `$enqueued = 1`, post-64th multipart uploads
 *   rejected before `decode()` with zero temp files or `Downloads` quota
 *   leaked, and `reset()` clears owed state);
 * - Raw TCP (`Server::$Decoder === null`) and custom non-HTTP binary decoders
 *   remain completely unaffected.
 */
return new Test(
   description: 'H-HSC-15: HTTP/1.1 pipelining bounds single-read and backpressured flood depth cleanly without affecting raw TCP or custom decoders',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $OldRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldConnections = Connections::$Connections;

      $Sockets = [];
      $ConnectionsList = [];
      $Listener = null;

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         $Server = new HTTP_Server_CLI;
         $Connections = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($Connections);
         $WPI->Server = $Server;
         TCP_Server_CLI::$Decoder = new Decoder_;

         $Encoder = new class extends Encoders {
            public static int $count = 0;

            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               self::$count++;
               $wire = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK";
               $length = strlen($wire);

               return $wire;
            }
         };
         TCP_Server_CLI::$Encoder = $Encoder;

         $Listener = stream_socket_server('tcp://127.0.0.1:0');
         if ($Listener === false) {
            throw new RuntimeException('Could not bind loopback listener');
         }
         $address = stream_socket_get_name($Listener, false);
         if ($address === false) {
            throw new RuntimeException('Could not resolve listener address');
         }

         $writeAll = static function ($Peer, $ServerSock, string $data): void {
            $written = 0;
            $len = strlen($data);
            $deadline = microtime(true) + 2.0;
            while ($written < $len && microtime(true) < $deadline) {
               $n = @fwrite($Peer, substr($data, $written));
               if ($n === false) {
                  break;
               }
               if ($n > 0) {
                  $written += $n;
                  continue;
               }
               $r = null;
               $w = [$Peer];
               $e = null;
               @stream_select($r, $w, $e, 0, 10_000);
            }
            // Wait for server socket readability
            $r = [$ServerSock];
            $w = null;
            $e = null;
            @stream_select($r, $w, $e, 1, 0);
         };

         $readAll = static function ($Peer): string {
            $out = '';
            $deadline = microtime(true) + 0.5;
            while (microtime(true) < $deadline) {
               $r = [$Peer];
               $w = null;
               $e = null;
               if (@stream_select($r, $w, $e, 0, 20_000) <= 0) {
                  break;
               }
               $chunk = @fread($Peer, 65_536);
               if ($chunk === false || $chunk === '') {
                  break;
               }
               $out .= $chunk;
            }

            return $out;
         };

         $open = static function (bool $backpressured = false) use ($Listener, $address, &$Sockets, &$ConnectionsList): array {
            $Client = stream_socket_client("tcp://{$address}", $c, $m, 2.0);
            $Accepted = stream_socket_accept($Listener, 2.0);
            if ($Client === false || $Accepted === false) {
               throw new RuntimeException('Could not establish loopback pair');
            }
            stream_set_blocking($Client, false);
            stream_set_blocking($Accepted, false);
            stream_set_read_buffer($Accepted, 0);
            $Sockets[] = $Client;
            $Sockets[] = $Accepted;
            if ($backpressured) {
               $Conn = new class($Accepted, '127.0.0.1', 51035) extends Connection {
                  public bool $stall = true;

                  protected function transmit (&$Socket, string $buffer, int &$written): null|bool
                  {
                     if ($this->stall) {
                        $written = 0;

                        return $this->defer($Socket, $buffer) ? null : false;
                     }

                     return parent::transmit($Socket, $buffer, $written);
                  }
               };
            }
            else {
               $Conn = new Connection($Accepted, '127.0.0.1', 51034);
            }
            $ConnectionsList[] = $Conn;

            return [$Conn, $Accepted, $Client];
         };

         $one = "GET /baseline11 HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";

         // @ A1) Exact 64-deep pipeline + trailing partial head flushes all 64 and carries tail (H4b)
         [$ConnA1, $SockA1, $PeerA1] = $open();
         $Encoder::$count = 0;
         $writeAll($PeerA1, $SockA1, str_repeat($one, 64) . 'GET /tail');
         $ConnA1->reading($SockA1);
         $wireA1 = $readAll($PeerA1);
         $a1Ok = $ConnA1->status === Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 64
            && substr_count($wireA1, '200 OK') === 64
            && $ConnA1->carry === 'GET /tail';

         // @ A2) Exact 64-deep pipeline + trailing CRLF flushes all 64 cleanly (H4b)
         [$ConnA2, $SockA2, $PeerA2] = $open();
         $Encoder::$count = 0;
         $writeAll($PeerA2, $SockA2, str_repeat($one, 64) . "\r\n");
         $ConnA2->reading($SockA2);
         $wireA2 = $readAll($PeerA2);
         $a2Ok = $ConnA2->status === Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 64
            && substr_count($wireA2, '200 OK') === 64;

         // @ A3) R2-M3: 64 GETs + trailing \r\n\r\n AND 34 GETs separated by \r\n\r\n
         //       survive pre-flight without false positives
         [$ConnA3, $SockA3, $PeerA3] = $open();
         $Encoder::$count = 0;
         $writeAll($PeerA3, $SockA3, str_repeat($one, 64) . "\r\n\r\n");
         $ConnA3->reading($SockA3);
         $wireA3 = $readAll($PeerA3);
         $a3TrailOk = $ConnA3->status === Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 64
            && substr_count($wireA3, '200 OK') === 64;

         [$ConnA3b, $SockA3b, $PeerA3b] = $open();
         $Encoder::$count = 0;
         $writeAll($PeerA3b, $SockA3b, str_repeat($one . "\r\n\r\n", 34));
         $ConnA3b->reading($SockA3b);
         $wireA3b = $readAll($PeerA3b);
         $a3SepOk = $ConnA3b->status === Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 34
            && substr_count($wireA3b, '200 OK') === 34;

         // @ B1) Pre-flight 1,000-deep GET flood: executes Req #1, flushes its 200 OK
         //       cleanly via finish() and closes without decoding #2..#1000 (H4a)
         [$ConnB1, $SockB1, $PeerB1] = $open();
         $Encoder::$count = 0;
         $writeAll($PeerB1, $SockB1, str_repeat($one, 1000));
         $ConnB1->reading($SockB1);
         $wireB1 = $readAll($PeerB1);
         $b1Ok = $Encoder::$count === 1
            && substr_count($wireB1, '200 OK') === 1
            && ! str_contains($wireB1, '429')
            && ($ConnB1->status > Connections::STATUS_ESTABLISHED || $ConnB1->lingering > 0 || $ConnB1->closeAfterDrain);

         // @ B2) Pre-flight 65-deep `Content-Length: 0` POST flood flushes Req #1 & closes (H4a)
         [$ConnB2, $SockB2, $PeerB2] = $open();
         $Encoder::$count = 0;
         $cl0 = "POST /zero HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 0\r\n\r\n";
         $writeAll($PeerB2, $SockB2, str_repeat($cl0, 65));
         $ConnB2->reading($SockB2);
         $wireB2 = $readAll($PeerB2);
         $b2Ok = $Encoder::$count === 1
            && substr_count($wireB2, '200 OK') === 1
            && ($ConnB2->status > Connections::STATUS_ESTABLISHED || $ConnB2->lingering > 0 || $ConnB2->closeAfterDrain);

         // @ B3) R2-M2: Split leading CRLFs across reads (`8 CRLFs + "\r"` then `"\n" + 7 CRLFs + "\r"`)
         //       cannot bypass `MAX_LEADING_CRLF = 8` — rejected 400 on second read
         [$ConnB3, $SockB3, $PeerB3] = $open();
         $writeAll($PeerB3, $SockB3, str_repeat("\r\n", 8) . "\r");
         $ConnB3->reading($SockB3);
         $b3FirstCarry = $ConnB3->status === Connections::STATUS_ESTABLISHED && $ConnB3->carry === "\r";
         $writeAll($PeerB3, $SockB3, "\n" . str_repeat("\r\n", 7) . "\r");
         $ConnB3->reading($SockB3);
         $wireB3 = $readAll($PeerB3);
         $b3SplitRejected = $b3FirstCarry
            && $ConnB3->rejected === true
            && str_contains($wireB3, 'HTTP/1.1 400 Bad Request');

         // @ B4) Revert-check: Decoder_Holding installed during Req #1 spares pipelined backlog
         //       from pre-flight kill (matching Security 103.06 R7 deferred hold path)
         $HoldEncoder = new class extends Encoders {
            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               /** @var TCPPackages $Package */
               $Package->Decoder = new Decoder_Holding;
               $length = 0;

               return '';
            }
         };
         TCP_Server_CLI::$Encoder = $HoldEncoder;
         [$ConnB4, $SockB4, $PeerB4] = $open();
         $writeAll($PeerB4, $SockB4, str_repeat($one, 70));
         $ConnB4->reading($SockB4);
         $b4HoldingSpared = $ConnB4->status === Connections::STATUS_ESTABLISHED
            && $ConnB4->Decoder instanceof Decoder_Holding
            && $ConnB4->rejected === false;
         TCP_Server_CLI::$Encoder = $Encoder;

         // @ C) 64 bodyful POSTs + 65th complete GET in ONE read -> flushes all 64 + appends 429 (H4b)
         [$ConnC, $SockC, $PeerC] = $open();
         $Encoder::$count = 0;
         $post2 = "POST /p HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Length: 2\r\n\r\nOK";
         $writeAll($PeerC, $SockC, str_repeat($post2, 64) . $one);
         $ConnC->reading($SockC);
         $wireC = $readAll($PeerC);
         $cOk = $Encoder::$count === 64
            && substr_count($wireC, '200 OK') === 64
            && str_contains($wireC, 'HTTP/1.1 429 Too Many Requests')
            && ($ConnC->status > Connections::STATUS_ESTABLISHED || $ConnC->lingering > 0 || $ConnC->closeAfterDrain);

         // @ C2) R2-L3: 64 bodyful POSTs + incomplete >= 16 KiB 65th tail rejects immediately with 431
         [$ConnC2, $SockC2, $PeerC2] = $open();
         $Encoder::$count = 0;
         $oversizeTail = "GET /tail HTTP/1.1\r\nHost: 127.0.0.1\r\nX-Pad: " . str_repeat('A', 16_384);
         $writeAll($PeerC2, $SockC2, str_repeat($post2, 64) . $oversizeTail);
         $ConnC2->reading($SockC2);
         $wireC2 = $readAll($PeerC2);
         $c2Tail431 = $Encoder::$count === 64
            && substr_count($wireC2, '200 OK') === 64
            && str_contains($wireC2, 'HTTP/1.1 431 Request Header Fields Too Large');

         // @ D1) Split requests under backpressure count ONCE (64 split reqs succeed, 65th closes) (H4c)
         [$ConnD1, $SockD1, $PeerD1] = $open(backpressured: true);
         $Encoder::$count = 0;
         $ConnD1->pendingBuffer = str_repeat('X', 64);
         $half1 = "GET /split HTTP/1.1\r\n";
         $half2 = "Host: 127.0.0.1\r\n\r\n";
         for ($i = 0; $i < 64; $i++) {
            $writeAll($PeerD1, $SockD1, $half1);
            $ConnD1->reading($SockD1);
            $writeAll($PeerD1, $SockD1, $half2);
            $ConnD1->reading($SockD1);
         }
         $d1MidOk = $ConnD1->status === Connections::STATUS_ESTABLISHED && $Encoder::$count === 64;
         $writeAll($PeerD1, $SockD1, $one);
         $ConnD1->reading($SockD1);
         $d1Closed65 = $ConnD1->status > Connections::STATUS_ESTABLISHED && $Encoder::$count === 64;

         // @ D2) Flushed incomplete-tail batch counts in $owedResponses (63 + partial 64th, then rest + 65th closes) (H4d)
         [$ConnD2, $SockD2, $PeerD2] = $open(backpressured: true);
         $Encoder::$count = 0;
         $ConnD2->pendingBuffer = str_repeat('X', 64);
         $writeAll($PeerD2, $SockD2, str_repeat($one, 63) . $half1);
         $ConnD2->reading($SockD2);
         $d2MidOk = $ConnD2->status === Connections::STATUS_ESTABLISHED && $Encoder::$count === 63;
         $writeAll($PeerD2, $SockD2, $half2 . $one);
         $ConnD2->reading($SockD2);
         $d2Closed65 = $ConnD2->status > Connections::STATUS_ESTABLISHED && $Encoder::$count === 64;

         // @ D3) Draining pendingBuffer resets owedResponses so subsequent 64 requests succeed
         [$ConnD3, $SockD3, $PeerD3] = $open(backpressured: true);
         $Encoder::$count = 0;
         $ConnD3->pendingBuffer = str_repeat('X', 64);
         $writeAll($PeerD3, $SockD3, str_repeat($one, 60));
         $ConnD3->reading($SockD3);
         $ConnD3->stall = false;
         $ConnD3->writing($SockD3); // terminal drain resets owedResponses
         $readAll($PeerD3);
         $ConnD3->stall = true;
         $ConnD3->pendingBuffer = str_repeat('X', 64);
         $writeAll($PeerD3, $SockD3, str_repeat($one, 60));
         $ConnD3->reading($SockD3);
         $d3ResetOk = $ConnD3->status === Connections::STATUS_ESTABLISHED && $Encoder::$count === 120;

         // @ D4) R2-L1: > GATHER full flush of prior batch resets $enqueued = 1 so owedResponses
         //       only counts responses actually buffered into pendingBuffer (not already-written ones)
         $BigEncoder = new class extends Encoders {
            public static int $n = 0;

            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               self::$n++;
               // Req #1 fits inside GATHER (held in $gathered); Req #2 (> GATHER & > UNIX socket buffer)
               // flushes $gathered whole via fwrite() (resetting $enqueued = 1) then short-writes & defers
               $body = self::$n === 1 ? str_repeat('A', 100) : str_repeat('B', 1024 * 1024);
               $bodyLen = strlen($body);
               $wire = "HTTP/1.1 200 OK\r\nContent-Length: {$bodyLen}\r\n\r\n{$body}";
               $length = strlen($wire);

               return $wire;
            }
         };
         TCP_Server_CLI::$Encoder = $BigEncoder;
         $D4Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($D4Pair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($D4Pair[0], false);
         stream_set_blocking($D4Pair[1], false);
         stream_set_read_buffer($D4Pair[0], 0);
         $Sockets[] = $D4Pair[0];
         $Sockets[] = $D4Pair[1];
         $ConnD4 = new Connection($D4Pair[0], '127.0.0.1', 51039);
         $ConnectionsList[] = $ConnD4;
         $OwedProp = new ReflectionProperty(TCPPackages::class, 'owedResponses');
         $writeAll($D4Pair[1], $D4Pair[0], $one . $one);
         $ConnD4->reading($D4Pair[0]);
         $d4OwedExact = $BigEncoder::$n === 2
            && $ConnD4->pendingBuffer !== ''
            && $OwedProp->getValue($ConnD4) === 1;
         TCP_Server_CLI::$Encoder = $Encoder;

         // @ D5) R2-L2 / R3-M6: pendingBuffer === '' && pendingResponses !== [] with owedResponses >= 64
         //       still triggers backpressured pipeline rejection BEFORE decoding
         [$ConnD5, $SockD5, $PeerD5] = $open();
         $Encoder::$count = 0;
         $ConnD5->pendingBuffer = '';
         $ConnD5->pendingResponses = [['buffer' => 'queued', 'uploads' => []]];
         $OwedProp->setValue($ConnD5, 64);
         $writeAll($PeerD5, $SockD5, $one);
         $ConnD5->reading($SockD5);
         $d5PendingResponsesCapped = $ConnD5->status > Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 0;

         // @ D6) R2-L4 / R3-L1 / R5-L3: throwing pipelined encoder restores static
         //       $pipelineDepth / $pipelineOffset to 0 and clears per-connection $gathering
         $DepthProp = new ReflectionProperty(TCPPackages::class, 'pipelineDepth');
         $OffsetProp = new ReflectionProperty(TCPPackages::class, 'pipelineOffset');
         $GatherProp = new ReflectionProperty(TCPPackages::class, 'gathering');
         $ThrowEncoder = new class extends Encoders {
            public static int $n = 0;

            public static function encode (ServerPackages $Package, null|int &$length): string
            {
               self::$n++;
               if (self::$n === 2) {
                  throw new RuntimeException('boom-pipelined');
               }
               $wire = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nOK";
               $length = strlen($wire);

               return $wire;
            }
         };
         TCP_Server_CLI::$Encoder = $ThrowEncoder;
         [$ConnD6, $SockD6, $PeerD6] = $open();
         $d6Caught = false;
         try {
            $writeAll($PeerD6, $SockD6, $one . $one);
            $ConnD6->reading($SockD6);
         }
         catch (RuntimeException $Exception) {
            $d6Caught = $Exception->getMessage() === 'boom-pipelined';
         }
         $d6DepthRestored = $d6Caught
            && $DepthProp->getValue() === 0
            && $OffsetProp->getValue() === 0
            && $GatherProp->getValue($ConnD6) === false;
         // Companion D6b (R7-M5): offset-aware decoder throwing mid-pipeline while
         // $pipelineOffset > 0 restores $pipelineOffset, $pipelineDepth, $OffsetDecoder and $gathering
         $OffsetDecProp = new ReflectionProperty(TCPPackages::class, 'OffsetDecoder');
         $ThrowOffsetDecoder = new class implements Decoder {
            public int $calls = 0;

            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               $this->calls++;
               if ($this->calls === 1) {
                  Closure::bind(static function (TCPPackages $P, Decoder $D): void {
                     $P->OffsetDecoder = $D;
                  }, null, TCPPackages::class)($Package, $this);
                  $Package->consumed = 2;

                  return States::Complete;
               }
               throw new RuntimeException('boom-offset');
            }
         };
         TCP_Server_CLI::$Decoder = $ThrowOffsetDecoder;
         TCP_Server_CLI::$Encoder = $Encoder;
         [$ConnD6b, $SockD6b, $PeerD6b] = $open();
         $d6bCaught = false;
         try {
            $writeAll($PeerD6b, $SockD6b, 'ABCD');
            $ConnD6b->reading($SockD6b);
         }
         catch (RuntimeException $Exception) {
            $d6bCaught = $Exception->getMessage() === 'boom-offset';
         }
         $d6DepthRestored = $d6DepthRestored
            && $d6bCaught
            && $DepthProp->getValue() === 0
            && $OffsetProp->getValue() === 0
            && $GatherProp->getValue($ConnD6b) === false
            && $OffsetDecProp->getValue($ConnD6b) === null;
         TCP_Server_CLI::$Decoder = new Decoder_;
         TCP_Server_CLI::$Encoder = $Encoder;

         // @ E) H3: Post-64th backpressured multipart upload rejected BEFORE decode() — zero Downloads temp files leaked
         [$ConnE, $SockE, $PeerE] = $open(backpressured: true);
         $Encoder::$count = 0;
         $ConnE->pendingBuffer = str_repeat('X', 64);
         $writeAll($PeerE, $SockE, str_repeat($one, 64));
         $ConnE->reading($SockE);
         $TrackedProp = new ReflectionProperty(Downloads::class, 'tracked');
         $trackedBefore = $TrackedProp->getValue();
         $boundary = '----BootglyH3Boundary';
         $mpBody = "--{$boundary}\r\n"
            . "Content-Disposition: form-data; name=\"file\"; filename=\"a.bin\"\r\n"
            . "Content-Type: application/octet-stream\r\n\r\n"
            . str_repeat('Z', 2048) . "\r\n--{$boundary}--\r\n";
         $mpReq = "POST /upload HTTP/1.1\r\nHost: 127.0.0.1\r\n"
            . "Content-Type: multipart/form-data; boundary={$boundary}\r\n"
            . 'Content-Length: ' . strlen($mpBody) . "\r\n\r\n" . $mpBody;
         $writeAll($PeerE, $SockE, $mpReq);
         $ConnE->reading($SockE);
         $eNoLeak = $ConnE->status > Connections::STATUS_ESTABLISHED
            && $Encoder::$count === 64
            && $TrackedProp->getValue() === $trackedBefore;

         // @ F1) H5: Raw TCP (Server::$Decoder === null) with pendingBuffer handles > 64 reads cleanly
         TCP_Server_CLI::$Decoder = null;
         TCP_Server_CLI::$Encoder = null;
         $rawCalls = 0;
         SAPI::$Handler = static function () use (&$rawCalls): string {
            $rawCalls++;

            return 'PONG';
         };
         [$ConnF1, $SockF1, $PeerF1] = $open(backpressured: true);
         $ConnF1->pendingBuffer = str_repeat('X', 16);
         for ($i = 0; $i < 70; $i++) {
            $writeAll($PeerF1, $SockF1, 'PING');
            $ConnF1->reading($SockF1);
         }
         $f1RawOk = $ConnF1->status === Connections::STATUS_ESTABLISHED && $rawCalls === 70;

         // @ F2) H5: Custom non-Feeding binary TCP decoder handles 100 framed messages in ONE read
         $CustomDecoder = new class implements Decoder {
            public int $frames = 0;

            public function decode (ServerPackages $Package, string $buffer, int $size): States
            {
               if ($size < 2) {
                  $Package->consumed = 0;

                  return States::Incomplete;
               }
               $this->frames++;
               $Package->consumed = 2;

               return States::Complete;
            }
         };
         TCP_Server_CLI::$Decoder = $CustomDecoder;
         TCP_Server_CLI::$Encoder = $Encoder;
         $Encoder::$count = 0;
         [$ConnF2, $SockF2, $PeerF2] = $open();
         $writeAll($PeerF2, $SockF2, str_repeat('AB', 100));
         $ConnF2->reading($SockF2);
         $f2CustomOk = $ConnF2->status === Connections::STATUS_ESTABLISHED
            && $CustomDecoder->frames === 100
            && $Encoder::$count === 100;

         yield new Assertion(
            description: 'HTTP/1.1 pipeline caps enforce pre-flight, exact-64 + 429, split/flushed backpressure, zero multipart leak, and spare raw/custom TCP',
         )
            ->expect([
               'a1_exact64_tail' => $a1Ok,
               'a2_exact64_crlf' => $a2Ok,
               'a3_exact64_crlf2' => $a3TrailOk,
               'a3_padded34_ok' => $a3SepOk,
               'b1_preflight_get_zero_exec' => $b1Ok,
               'b2_preflight_cl0_zero_exec' => $b2Ok,
               'b3_split_crlf_rejected' => $b3SplitRejected,
               'b4_holding_spared' => $b4HoldingSpared,
               'c_bodyful64_plus_429' => $cOk,
               'c2_oversize_tail_431' => $c2Tail431,
               'd1_split_64_ok' => $d1MidOk,
               'd1_split_65_closed' => $d1Closed65,
               'd2_flushed_tail_63_ok' => $d2MidOk,
               'd2_flushed_tail_65_closed' => $d2Closed65,
               'd3_drain_resets_owed' => $d3ResetOk,
               'd4_gather_flush_owed_exact' => $d4OwedExact,
               'd5_pending_responses_capped' => $d5PendingResponsesCapped,
               'd6_throw_restores_depth' => $d6DepthRestored,
               'e_multipart_no_leak' => $eNoLeak,
               'f1_raw_tcp_unaffected' => $f1RawOk,
               'f2_custom_decoder_unaffected' => $f2CustomOk,
            ])
            ->to->be([
               'a1_exact64_tail' => true,
               'a2_exact64_crlf' => true,
               'a3_exact64_crlf2' => true,
               'a3_padded34_ok' => true,
               'b1_preflight_get_zero_exec' => true,
               'b2_preflight_cl0_zero_exec' => true,
               'b3_split_crlf_rejected' => true,
               'b4_holding_spared' => true,
               'c_bodyful64_plus_429' => true,
               'c2_oversize_tail_431' => true,
               'd1_split_64_ok' => true,
               'd1_split_65_closed' => true,
               'd2_flushed_tail_63_ok' => true,
               'd2_flushed_tail_65_closed' => true,
               'd3_drain_resets_owed' => true,
               'd4_gather_flush_owed_exact' => true,
               'd5_pending_responses_capped' => true,
               'd6_throw_restores_depth' => true,
               'e_multipart_no_leak' => true,
               'f1_raw_tcp_unaffected' => true,
               'f2_custom_decoder_unaffected' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($ConnectionsList as $Conn) {
            $Conn->close();
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
         if (is_resource($Listener)) {
            @fclose($Listener);
         }
         Connections::$Connections = $oldConnections;
         Closure::bind(static function (): void {
            Connections::$Supervised = [];
            Connections::$Carrying = [];
            Connections::$Lingering = [];
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
            Connections::$pressured = false;
            Connections::$saturated = false;
            Connections::$saturatedRecently = false;
            Connections::$reclaimExhaustedAt = 0;
            Connections::$stalledExhaustedAt = 0;
            Connections::$Selected = null;
         }, null, Connections::class)();
         Timer::del();
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            HTTP_Server_CLI::$Router = $OldRouter;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
      }
   }),
);
