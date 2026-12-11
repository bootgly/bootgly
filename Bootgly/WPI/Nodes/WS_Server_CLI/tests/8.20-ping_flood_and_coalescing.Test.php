<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame as ClientFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_ as WSHandshakeDecoder;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as ServerFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


/**
 * H-WS-7 — `Decoder_Framing` must consume consecutive control frames and
 * non-FIN continuation fragments inside a single offset loop (zero O(n²) tail
 * copies), preserve 1:1 PONGs for normal bursts (Autobahn 2.10/2.11), coalesce
 * PONGs under backpressure or >16 PINGs in the fixed 10 s window (RFC 6455 §5.5.3),
 * close with 1008 on PING floods (>20 PINGs per fixed 10 s window or >16 PINGs
 * with >= 64 KiB outbound backpressure), allow receive-only keepalive clients
 * across fixed 10 s windows, block 0-byte CONTINUATION bypasses, deliver both
 * PONGs and FIN data messages when PING precedes or interleaves a message in
 * one read, and arm the 5 s head-read deadline on standalone WS upgrade stalls.
 */
return new Test(
   description: 'H-WS-7: Decoder_Framing loops over control/fragment frames, coalesces PONGs, enforces fixed-window PING flood caps, preserves PING+DATA delivery, and bounds WS upgrade stalls',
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
      $Pairs = [];
      $Conns = [];

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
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
               $F = ServerFrame::decode($wire, $off, 1024);
               if ($F === null) {
                  break;
               }
               $frames[] = [$F->opcode, $F->payload];
               $off += $F->consumed;
            }

            return $frames;
         };

         $make = static function () use (&$Pairs, &$Conns): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($Pair[0], false);
            stream_set_blocking($Pair[1], false);
            $Pairs[] = $Pair;
            $Conn = new Connection($Pair[0], '127.0.0.1', 51040 + count($Conns));
            $Session = new Session($Conn);
            $Conn->decoded = $Session;
            $Conns[] = $Conn;

            return [$Conn, $Session, $Pair[0], $Pair[1]];
         };

         // @ A) 10 PINGs (Autobahn 2.10): consumed in ONE decode() call, all 10 PONGs echoed in order
         [$ConnA, $SessA] = $make();
         $wireA = '';
         for ($i = 0; $i < 10; $i++) {
            $wireA .= ClientFrame::encode(WS::OPCODE_PING, "p{$i}");
         }
         $stateA = $Decoder->decode($ConnA, $wireA, strlen($wireA));
         $pongsA = $decodeAll($SessA->outbox);

         // @ B) 10 PINGs under write backpressure: coalesced to 1 PONG with LAST payload (RFC 6455 §5.5.3)
         [$ConnB, $SessB] = $make();
         $ConnB->pendingBuffer = str_repeat('Q', 1024);
         $stateB = $Decoder->decode($ConnB, $wireA, strlen($wireA));
         $pongsB = $decodeAll($SessB->outbox);

         // @ C) 18 unbackpressured PINGs (>16, <=20) coalesce to 1 PONG; 20 ok, 21st closes 1008
         [$ConnC1, $SessC1] = $make();
         $wire18 = '';
         for ($i = 0; $i < 18; $i++) {
            $wire18 .= ClientFrame::encode(WS::OPCODE_PING, "u{$i}");
         }
         $Decoder->decode($ConnC1, $wire18, strlen($wire18));
         $pongs18 = $decodeAll($SessC1->outbox);
         $SessC1->outbox = '';
         // 19th and 20th still accepted
         $ping = ClientFrame::encode(WS::OPCODE_PING, 'ping');
         $Decoder->decode($ConnC1, $ping . $ping, strlen($ping) * 2);
         $aliveAt20 = $SessC1->disconnected === false;
         $SessC1->outbox = '';
         // 21st closes 1008
         $Decoder->decode($ConnC1, $ping, strlen($ping));
         $closedAt21 = $SessC1->disconnected === true;
         $Close21 = ServerFrame::decode($SessC1->outbox, 0, 1024);
         $code21 = ($Close21 !== null && strlen($Close21->payload) >= 2)
            ? (unpack('n', substr($Close21->payload, 0, 2))[1] ?? 0)
            : 0;

         // @ D) 6,553 PINGs in 64 KiB (ws-pong-flood): rejected immediately with Close 1008, no PONG storm
         [$ConnD, $SessD] = $make();
         $wireD = str_repeat($ping, 6553);
         $stateD = $Decoder->decode($ConnD, $wireD, strlen($wireD));
         $CloseD = ServerFrame::decode($SessD->outbox, 0, 1024);
         $closeCodeD = ($CloseD !== null && strlen($CloseD->payload) >= 2)
            ? (unpack('n', substr($CloseD->payload, 0, 2))[1] ?? 0)
            : 0;

         // @ E) Fixed 10 s window: receive-only keepalive client survives across windows;
         //      0-byte CONTINUATION(FIN=0) interleaving CANNOT bypass the 20/10s flood cap (H1)
         [$ConnE1, $SessE1] = $make();
         $Decoder->decode($ConnE1, str_repeat($ping, 20), strlen($ping) * 20);
         $e1Before = $SessE1->disconnected === false;
         $PingsProp = new ReflectionProperty(Decoder_Framing::class, 'Pings');
         /** @var WeakMap<Session, array{window: int, count: int}> $PingsMap */
         $PingsMap = $PingsProp->getValue($Decoder);
         $PingsMap[$SessE1] = ['window' => $PingsMap[$SessE1]['window'] - 10, 'count' => 20];
         $SessE1->outbox = '';
         $Decoder->decode($ConnE1, str_repeat($ping, 20), strlen($ping) * 20);
         $e1AfterWindow = $SessE1->disconnected === false;

         [$ConnE2, $SessE2] = $make();
         $bypass = ClientFrame::encode(WS::OPCODE_TEXT, '', fin: false)
            . str_repeat($ping . ClientFrame::encode(WS::OPCODE_CONTINUATION, '', fin: false), 21);
         $Decoder->decode($ConnE2, $bypass, strlen($bypass));
         $e2Blocked = $SessE2->disconnected === true;

         // @ F) Backpressure watermark: 1 keepalive PING survives >= 64 KiB pendingBuffer (H2),
         //      whereas 17th PING with >= 64 KiB pendingBuffer closes 1008
         [$ConnF, $SessF] = $make();
         $ConnF->pendingBuffer = str_repeat('B', 65_536);
         $Decoder->decode($ConnF, $ping, strlen($ping));
         $f1Alive = $SessF->disconnected === false;
         $f1Pongs = count($decodeAll($SessF->outbox));
         $SessF->outbox = '';
         $Decoder->decode($ConnF, str_repeat($ping, 16), strlen($ping) * 16);
         $f17Closed = $SessF->disconnected === true;

         // @ G) C1: [PING][TEXT(FIN=1)] and fragmented [TEXT(FIN=0)][PING][CONT(FIN=1)]
         //      in one read deliver BOTH PONG and handler reply via Packages::reading() + Encoder_
         $received = [];
         SAPI::$Handler = static function (Session $S, Message $M) use (&$received): string {
            $received[] = $M->payload;

            return "echo:{$M->payload}";
         };
         [$ConnG1, $SessG1, $SockG1, $PeerG1] = $make();
         $ConnG1->Decoder = $Decoder;
         $wireG1 = ClientFrame::encode(WS::OPCODE_PING, 'p1')
            . ClientFrame::encode(WS::OPCODE_TEXT, 'hello', fin: true);
         fwrite($PeerG1, $wireG1);
         $ConnG1->reading($SockG1);
         $g1Frames = $decodeAll((string) fread($PeerG1, 4096));

         [$ConnG2, $SessG2, $SockG2, $PeerG2] = $make();
         $ConnG2->Decoder = $Decoder;
         $wireG2 = ClientFrame::encode(WS::OPCODE_TEXT, 'hel', fin: false)
            . ClientFrame::encode(WS::OPCODE_PING, 'mid')
            . ClientFrame::encode(WS::OPCODE_CONTINUATION, 'lo', fin: true);
         fwrite($PeerG2, $wireG2);
         $ConnG2->reading($SockG2);
         $g2Frames = $decodeAll((string) fread($PeerG2, 4096));

         // @ H) PONG clears awaitingPong + 16 non-FIN fragments consumed in ONE decode() call
         [$ConnH, $SessH] = $make();
         $SessH->awaitingPong = true;
         $wireH = ClientFrame::encode(WS::OPCODE_PONG, 'ack')
            . ClientFrame::encode(WS::OPCODE_TEXT, str_repeat('A', 100), fin: false);
         for ($i = 0; $i < 15; $i++) {
            $wireH .= ClientFrame::encode(WS::OPCODE_CONTINUATION, str_repeat('A', 100), fin: false);
         }
         $stateH = $Decoder->decode($ConnH, $wireH, strlen($wireH));

         // @ I) R2-L5: Standalone WS_Server_CLI\Decoders\Decoder_ arms the 5 s head deadline
         //      on an incomplete HTTP/1.1 upgrade head and sweep() reaps it even with idle=0
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $UpgradeDecoder = new WSHandshakeDecoder;
         TCP_Server_CLI::$Decoder = $UpgradeDecoder;
         [$ConnI, , $SockI, $PeerI] = $make();
         $ConnI->decoded = null;
         fwrite($PeerI, "GET /ws HTTP/1.1\r\nHost: 127.0.0.1\r\n");
         $ConnI->reading($SockI);
         $CarryDeadline = new ReflectionProperty(TCPPackages::class, 'carryDeadline');
         $iArmed = $ConnI->carry !== '' && $CarryDeadline->getValue($ConnI) > 0;
         $CarryDeadline->setValue($ConnI, time());
         Connections::sweep();
         $iReaped = $ConnI->status > Connections::STATUS_ESTABLISHED;

         yield new Assertion(
            description: 'WS framing handles normal bursts, coalescing, fixed-window 1008 flood caps, backpressure keepalive tolerance, PING+DATA ordering, and upgrade stall deadlines',
         )
            ->expect([
               'a_state' => $stateA,
               'a_consumed_all' => $ConnA->consumed === strlen($wireA),
               'a_pong_count' => count($pongsA),
               'a_last_pong' => $pongsA[9] ?? null,
               'b_state' => $stateB,
               'b_coalesced_count' => count($pongsB),
               'b_coalesced_last' => $pongsB[0] ?? null,
               'c_unbp_coalesced' => $pongs18,
               'c_alive_20' => $aliveAt20,
               'c_closed_21' => $closedAt21,
               'c_code_21' => $code21,
               'd_state' => $stateD,
               'd_disconnected' => $SessD->disconnected,
               'd_close_after' => $ConnD->closeAfterWrite,
               'd_close_opcode' => $CloseD?->opcode,
               'd_close_code' => $closeCodeD,
               'd_outbox_bounded' => strlen($SessD->outbox) <= 16,
               'e_keepalive_before' => $e1Before,
               'e_keepalive_after_window' => $e1AfterWindow,
               'e_cont_bypass_blocked' => $e2Blocked,
               'f_single_ping_bp_alive' => $f1Alive,
               'f_single_ping_bp_pongs' => $f1Pongs,
               'f_flood_bp_closed' => $f17Closed,
               'g_received' => $received,
               'g1_frames' => $g1Frames,
               'g2_frames' => $g2Frames,
               'h_state' => $stateH,
               'h_awaiting_pong' => $SessH->awaitingPong,
               'h_consumed_all' => $ConnH->consumed === strlen($wireH),
               'h_reassembly_len' => strlen($SessH->reassembly),
               'h_no_message_yet' => $SessH->Message === null,
               'i_upgrade_armed' => $iArmed,
               'i_upgrade_reaped' => $iReaped,
            ])
            ->to->be([
               'a_state' => States::Complete,
               'a_consumed_all' => true,
               'a_pong_count' => 10,
               'a_last_pong' => [WS::OPCODE_PONG, 'p9'],
               'b_state' => States::Complete,
               'b_coalesced_count' => 1,
               'b_coalesced_last' => [WS::OPCODE_PONG, 'p9'],
               'c_unbp_coalesced' => [[WS::OPCODE_PONG, 'u17']],
               'c_alive_20' => true,
               'c_closed_21' => true,
               'c_code_21' => 1008,
               'd_state' => States::Complete,
               'd_disconnected' => true,
               'd_close_after' => true,
               'd_close_opcode' => WS::OPCODE_CLOSE,
               'd_close_code' => 1008,
               'd_outbox_bounded' => true,
               'e_keepalive_before' => true,
               'e_keepalive_after_window' => true,
               'e_cont_bypass_blocked' => true,
               'f_single_ping_bp_alive' => true,
               'f_single_ping_bp_pongs' => 1,
               'f_flood_bp_closed' => true,
               'g_received' => ['hello', 'hello'],
               'g1_frames' => [[WS::OPCODE_PONG, 'p1'], [WS::OPCODE_TEXT, 'echo:hello']],
               'g2_frames' => [[WS::OPCODE_PONG, 'mid'], [WS::OPCODE_TEXT, 'echo:hello']],
               'h_state' => States::Complete,
               'h_awaiting_pong' => false,
               'h_consumed_all' => true,
               'h_reassembly_len' => 1600,
               'h_no_message_yet' => true,
               'i_upgrade_armed' => true,
               'i_upgrade_reaped' => true,
            ])
            ->assert();
      }
      finally {
         foreach ($Conns as $Conn) {
            $Conn->close();
         }
         foreach ($Pairs as $Pair) {
            if (is_resource($Pair[0])) {
               @fclose($Pair[0]);
            }
            if (is_resource($Pair[1])) {
               @fclose($Pair[1]);
            }
         }
         Connections::$Connections = $oldConnections;
         Closure::bind(static function (): void {
            Connections::$Supervised = [];
            Connections::$Carrying = [];
            Connections::$Lingering = [];
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
            Connections::$stalledExhaustedAt = 0;
            Connections::$Selected = null;
         }, null, Connections::class)();
         Timer::del();
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$Application = $OldApplication;
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         Decoders::$Framing = $OldFraming;
         Handshake::$predicate = $OldPredicate;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
      }
   }),
);
