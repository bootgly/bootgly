<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI\Tests;


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function is_resource;
use function memory_get_usage;
use function str_repeat;
use function stream_set_blocking;
use function stream_set_read_buffer;
use function stream_socket_pair;
use function strlen;
use function substr;
use function time;
use function unpack;
use Closure;
use Generator;
use ReflectionProperty;
use RuntimeException;

use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame as ClientFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as ServerFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


/**
 * H-WS-8 — `Decoder_Framing`, `Session::hold()` and `Packages::reading()`:
 * - 0-byte `TEXT(FIN=0, len=0)` / `CONTINUATION(FIN=0, len=0)` fragments arm
 *   `maxMessageWallTime` (`Session::$deadline`), keep it armed across
 *   interleaved PINGs, and release it upon `FIN=1`;
 * - Per-message fragment count is capped at 2,048 (closing 1008 on 2,049th);
 * - Unsolicited PONGs do not refresh `Session::$lastActivity` and close with
 *   1008 past 20 per fixed 10 s window, while solicited PONGs still refresh
 *   liveness without spending the unsolicited quota;
 * - Zero-copy offset pipeline in `Packages::reading()` eliminates O(n²)
 *   `substr()` copies and caps 0-byte `FIN=1` data-frame floods at 64/10 s
 *   (Close 1008) while preserving non-empty pipelined + carried frame batches.
 */
return new Test(
   description: 'H-WS-8: 0-byte fragment deadlines & cap, unsolicited PONG cap, and zero-copy pipelined framing',
   test: new Assertions(Case: function (): Generator {
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldFraming = Decoders::$Framing;
      $OldPredicate = Handshake::$predicate;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $oldConnections = Connections::$Connections;
      $oldIpConns = Connections::$ipConnections;
      $oldBlacklist = Connections::$blacklist;
      $oldPendingHS = Connections::$pendingHandshakes;
      $oldRefused = Connections::$refused;
      $oldErrors = Connections::$errors;
      $Sweep = new ReflectionProperty(Connections::class, 'sweep');
      $Pairs = [];
      $Conns = [];

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         Connections::$Connections = [];
         $Sweep->setValue(null, 0);

         $Server = new WS_Server_CLI;
         $Connections = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($Connections);
         $Decoder = new Decoder_Framing;
         TCP_Server_CLI::$Decoder = $Decoder;
         TCP_Server_CLI::$Encoder = new Encoder_;

         $decodeAll = static function (string $wire): array {
            $frames = [];
            $off = 0;
            $len = strlen($wire);
            while ($off < $len) {
               $F = ServerFrame::decode($wire, $off, 4096);
               if ($F === null) {
                  break;
               }
               $frames[] = [$F->opcode, $F->payload];
               $off += $F->consumed;
            }

            return $frames;
         };

         $make = static function () use (&$Pairs, &$Conns, $Decoder): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            stream_set_read_buffer($Pair[0], 0);
            $Pairs[] = $Pair;
            $Conn = new Connection($Pair[0], '127.0.0.1', 52040 + count($Conns));
            $Session = new Session($Conn);
            $Conn->Decoder = $Decoder;
            $Conn->decoded = $Session;
            $Conns[] = $Conn;

            return [$Conn, $Session, $Pair[0], $Pair[1]];
         };

         // @ A) 0-byte fragmented message arms `$Session->deadline`, survives
         //   interleaved PING without clearing it, and releases on FIN=1.
         [$ConnA, $SessA] = $make();
         $openZero = ClientFrame::encode(WS::OPCODE_TEXT, '', fin: false);
         $contZero = ClientFrame::encode(WS::OPCODE_CONTINUATION, '', fin: false);
         $finZero = ClientFrame::encode(WS::OPCODE_CONTINUATION, '', fin: true);
         $ping = ClientFrame::encode(WS::OPCODE_PING, 'p');

         $Decoder->decode($ConnA, $openZero, strlen($openZero));
         $deadlineAfterOpen = $SessA->deadline;
         $Decoder->decode($ConnA, $contZero, strlen($contZero));
         $deadlineAfterCont = $SessA->deadline;
         $Decoder->decode($ConnA, $ping, strlen($ping));
         $deadlineAfterPing = $SessA->deadline;
         $Decoder->decode($ConnA, $finZero, strlen($finZero));
         $deadlineAfterFin = $SessA->deadline;

         yield new Assertion(description: 'A) 0-byte opening fragment arms deadline, stays armed across CONT/PING, clears on FIN=1')
            ->expect(
               $deadlineAfterOpen > 0
               && $deadlineAfterCont === $deadlineAfterOpen
               && $deadlineAfterPing === $deadlineAfterOpen
               && $deadlineAfterFin === 0
               && $SessA->disconnected === false
            )
            ->to->be(true)
            ->assert();

         // @ B) Per-message fragment count cap: 2,048 allowed; 2,049 closes 1008.
         [$ConnB1, $SessB1] = $make();
         $wire2048 = $openZero . str_repeat($contZero, 2046) . $finZero;
         $Decoder->decode($ConnB1, $wire2048, strlen($wire2048));
         $b1Ok = $SessB1->disconnected === false && $SessB1->Message !== null && $SessB1->Message->payload === '';

         [$ConnB2, $SessB2] = $make();
         $wire2049 = $openZero . str_repeat($contZero, 2048);
         $Decoder->decode($ConnB2, $wire2049, strlen($wire2049));
         $CloseB2 = ServerFrame::decode($SessB2->outbox, 0, 1024);
         $codeB2 = ($CloseB2 !== null && strlen($CloseB2->payload) >= 2)
            ? (unpack('n', substr($CloseB2->payload, 0, 2))[1] ?? 0)
            : 0;

         yield new Assertion(description: 'B) 2,048 fragments accepted; 2,049th closes with 1008')
            ->expect($b1Ok && $SessB2->disconnected === true && $codeB2 === 1008)
            ->to->be(true)
            ->assert();

         // @ C) Unsolicited PONGs (including split/partial PONG drips, R4-H3) do not
         //   refresh `$Session->lastActivity` and close 1008 past 20 per window;
         //   solicited PONGs refresh activity only once complete without spending quota.
         [$ConnC, $SessC] = $make();
         $pong = ClientFrame::encode(WS::OPCODE_PONG, 'u');
         $SessC->lastActivity = time() - 100;
         $beforeC = $SessC->lastActivity;

         // Split/partial solicited PONG: first byte alone does NOT refresh activity
         $SessC->awaitingPong = true;
         $Decoder->decode($ConnC, substr($pong, 0, 1), 1);
         $partialSolicitedNoRefresh = $SessC->awaitingPong === true && $SessC->lastActivity === $beforeC;
         // Completing the solicited PONG refreshes activity without spending unsolicited quota
         $Decoder->decode($ConnC, substr($pong, 1), strlen($pong) - 1);
         $solicitedRefreshed = $SessC->awaitingPong === false && $SessC->lastActivity > $beforeC;

         // Split/partial unsolicited PONG drip (1 byte then remainder) must NOT refresh lastActivity
         $SessC->lastActivity = time() - 100;
         $staleActivity = $SessC->lastActivity;
         $Decoder->decode($ConnC, substr($pong, 0, 1), 1);
         $partialUnsolNoRefresh = $SessC->lastActivity === $staleActivity;
         $Decoder->decode($ConnC, substr($pong, 1), strlen($pong) - 1);
         $completeUnsolNoRefresh = $SessC->lastActivity === $staleActivity;

         // 19 more unsolicited PONGs (20 total) allowed without refreshing lastActivity
         $Decoder->decode($ConnC, str_repeat($pong, 19), strlen($pong) * 19);
         $unsolicitedNoRefresh = $SessC->disconnected === false
            && $partialUnsolNoRefresh
            && $completeUnsolNoRefresh
            && $SessC->lastActivity === $staleActivity;

         // 21st unsolicited PONG closes 1008
         $Decoder->decode($ConnC, $pong, strlen($pong));
         $CloseC = ServerFrame::decode($SessC->outbox, 0, 1024);
         $codeC = ($CloseC !== null && strlen($CloseC->payload) >= 2)
            ? (unpack('n', substr($CloseC->payload, 0, 2))[1] ?? 0)
            : 0;

         yield new Assertion(description: 'C) Complete solicited PONG refreshes activity; partial/unsolicited PONG drips do not and close 1008 past 20')
            ->expect(
               $partialSolicitedNoRefresh
               && $solicitedRefreshed
               && $unsolicitedNoRefresh
               && $SessC->disconnected === true
               && $codeC === 1008
            )
            ->to->be(true)
            ->assert();

         // @ D1) 10,922 masked 6-byte TEXT(FIN=1, len=0) frames in one 64 KiB read
         //   through `Packages::reading()`: zero-copy offset + closed 1008 at 65th.
         $emptyHits = 0;
         $seenOffsetCursor = false;
         $readOffsetState = Closure::bind(
            static fn (Connection $C): bool => $C->OffsetDecoder === $C->Decoder && Packages::$pipelineDepth > 0,
            null,
            Packages::class
         );
         $ProbeConn = null;
         SAPI::$Handler = static function (Session $S, Message $M) use (&$emptyHits, &$seenOffsetCursor, &$ProbeConn, $readOffsetState): string {
            if ($ProbeConn instanceof Connection && $readOffsetState($ProbeConn)) {
               $seenOffsetCursor = true;
            }
            if ($M->payload === '') {
               $emptyHits++;
               return '';
            }
            return "ok:{$M->payload}";
         };

         [$ConnD1, $SessD1, $SockD1, $PeerD1] = $make();
         $emptyFin = ClientFrame::encode(WS::OPCODE_TEXT, '', fin: true);
         $floodWire = str_repeat($emptyFin, 10_922);
         // Write in chunks to non-blocking unix socket or cap to what peer buffer holds
         $written = 0;
         $target = strlen($floodWire);
         while ($written < $target) {
            $n = @fwrite($PeerD1, substr($floodWire, $written));
            if ($n === false || $n === 0) {
               break;
            }
            $written += $n;
         }
         $memBefore = memory_get_usage();
         $t0 = hrtime(true);
         $ConnD1->reading($SockD1);
         $elapsedMS = (hrtime(true) - $t0) / 1_000_000;
         $memDelta = memory_get_usage() - $memBefore;
         $d1Out = $decodeAll((string) @fread($PeerD1, 65536));
         $d1CloseCode = 0;
         foreach ($d1Out as [$op, $pl]) {
            if ($op === WS::OPCODE_CLOSE && strlen($pl) >= 2) {
               $d1CloseCode = (int) (unpack('n', substr($pl, 0, 2))[1] ?? 0);
            }
         }

         yield new Assertion(description: 'D1) 64 KiB empty FIN=1 frame flood stops at 64, closes 1008, fast & low-memory')
            ->expect(
               $written >= 65 * strlen($emptyFin)
               && $emptyHits === 64
               && $SessD1->disconnected === true
               && $d1CloseCode === 1008
               && $elapsedMS < 50.0
               && $memDelta < 4_194_304
            )
            ->to->be(true)
            ->assert();

         // @ D2) Zero-copy offset pipeline preserves carry prefix, interleaved PING,
         //   100 non-empty pipelined messages, and trailing partial frame.
         [$ConnD2, $SessD2, $SockD2, $PeerD2] = $make();
         $ProbeConn = $ConnD2;
         $firstFrame = ClientFrame::encode(WS::OPCODE_TEXT, 'm0', fin: true);
         $lastFrame = ClientFrame::encode(WS::OPCODE_TEXT, 'm100', fin: true);

         // Seed a 3-byte partial frame into carry first
         fwrite($PeerD2, substr($firstFrame, 0, 3));
         $ConnD2->reading($SockD2);

         // Send remainder of m0 + PING + m1..m99 + first 3 bytes of m100 in one read
         $batch = substr($firstFrame, 3) . ClientFrame::encode(WS::OPCODE_PING, 'mid');
         for ($i = 1; $i <= 99; $i++) {
            $batch .= ClientFrame::encode(WS::OPCODE_TEXT, "m{$i}", fin: true);
         }
         $batch .= substr($lastFrame, 0, 3);
         fwrite($PeerD2, $batch);
         $ConnD2->reading($SockD2);

         // Drain replies so socket buffer stays clear, then send remainder of m100
         $d2Frames = $decodeAll((string) @fread($PeerD2, 65536));
         fwrite($PeerD2, substr($lastFrame, 3));
         $ConnD2->reading($SockD2);
         $d2Frames = [...$d2Frames, ...$decodeAll((string) @fread($PeerD2, 65536))];

         $d2Texts = [];
         $d2Pongs = [];
         foreach ($d2Frames as [$op, $pl]) {
            if ($op === WS::OPCODE_TEXT) {
               $d2Texts[] = $pl;
            }
            else if ($op === WS::OPCODE_PONG) {
               $d2Pongs[] = $pl;
            }
         }
         $d2OrderOk = count($d2Texts) === 101
            && $d2Texts[0] === 'ok:m0'
            && $d2Texts[50] === 'ok:m50'
            && $d2Texts[100] === 'ok:m100'
            && $d2Pongs === ['mid'];
         $d2OffsetEngaged = $seenOffsetCursor
            && Closure::bind(
               static fn (Connection $C): bool => $C->OffsetDecoder === null && Packages::$pipelineOffset === 0,
               null,
               Packages::class
            )($ConnD2);

         yield new Assertion(description: 'D2) Zero-copy offset pipeline engages during batch, restores on exit, and delivers carry + PING + 101 messages + trailing partial in exact order')
            ->expect($d2OrderOk && $d2OffsetEngaged && $SessD2->disconnected === false)
            ->to->be(true)
            ->assert();
      }
      finally {
         foreach ($Conns as $Conn) {
            $Conn->close();
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  @fclose($Stream);
               }
            }
         }
         Timer::del();
         Connections::$Connections = $oldConnections;
         Connections::$ipConnections = $oldIpConns;
         Connections::$blacklist = $oldBlacklist;
         Connections::$pendingHandshakes = $oldPendingHS;
         Connections::$refused = $oldRefused;
         Connections::$errors = $oldErrors;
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
         Decoders::$Framing = $OldFraming;
         Handshake::$predicate = $OldPredicate;
         TCP_Server_CLI::$Application = $OldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
      }
   })
);
