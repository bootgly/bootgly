<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as ServerFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session\Policy;


/**
 * A WebSocket session ends once, politely, whatever ends it.
 *
 * - One Close (RFC 6455 §5.5.1): `close()` sends it and says so; a second
 *   `close()`, a later `deliver()`/`send()` and a reply the handler returns
 *   after closing write nothing. A Close that cannot be written (the peer is
 *   gone) is not reported sent, and the session still ends.
 * - `retire()` (the worker is leaving): an established session closes `1001
 *   Going Away`, once; one still in its handshake, or already closed, is left
 *   as it is.
 * - A Connected handler that throws is reported (`exceptions` channel, with its
 *   phase and peer) and its session closed `1011`; a Disconnected handler that
 *   throws is reported and the teardown goes on.
 */
return new Test(
   description: 'A WebSocket session should send one Close, retire with 1001, and survive its hooks throwing',
   test: function () {
      $Pairs = [];
      /** @var array<int,Session> $Sessions */
      $Sessions = [];
      $Evidence = [
         'error' => '',
         'close' => null,
         'unsent' => null,
         'reply' => null,
         'retire' => null,
         'connected' => null,
         'disconnected' => null,
         'reports' => null,
      ];
      $PreviousReporters = Throwables::$reporters;
      $previousIdle = TCP_Server_CLI::$connectionIdleTimeout;
      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;

      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         $Reports = [];
         Throwables::$reporters = [static function (Throwable $Throwable, array $context) use (&$Reports): void {
            $Reports[] = [$Throwable->getMessage(), $context];
         }];
         $Open = static function (null|Policy $Policy = null) use (&$Pairs, &$Sessions): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('could not create a socket pair');
            }
            stream_set_blocking($Pair[1], false);
            $Pairs[] = $Pair;
            $Connection = new Connection($Pair[0], '127.0.0.1', 44000 + count($Pairs));
            $Session = new Session($Connection, $Policy ?? new Policy(heartbeatInterval: 3600));
            $Connection->decoded = $Session;
            $Sessions[] = $Session;

            return [$Connection, $Session, $Pair[1]];
         };
         // ! Every frame the peer can read now: [opcode, close code, reason], and whether it saw EOF
         $Frames = static function ($Peer): array {
            $wire = '';
            for ($attempt = 0; $attempt < 20; $attempt++) {
               $chunk = (string) @fread($Peer, 65536);
               $wire .= $chunk;
               if ($chunk === '' && feof($Peer)) {
                  break;
               }
               if ($chunk === '') {
                  usleep(1_000);
               }
            }
            $Read = [];
            $offset = 0;
            while ($offset < strlen($wire)) {
               $Frame = ServerFrame::decode(substr($wire, $offset), 0, 65536);
               if ($Frame === null) {
                  $Read[] = 'garbage';
                  break;
               }
               $Read[] = $Frame->opcode === WS::OPCODE_CLOSE
                  ? ['close', unpack('n', $Frame->payload)[1] ?? null, substr($Frame->payload, 2)]
                  : [$Frame->opcode, $Frame->payload];
               $offset += $Frame->consumed;
            }

            return [$Read, feof($Peer)];
         };

         // @ One Close: the second close(), deliver() and send() write nothing
         [, $Closing, $ClosingPeer] = $Open();
         $Closing->establish();
         $first = $Closing->close(4000, 'bye');
         $second = $Closing->close(1000);
         $delivered = $Closing->deliver(ServerFrame::encode(WS::OPCODE_TEXT, 'after'));
         $sent = $Closing->send('after');
         $Evidence['close'] = [$first, $second, $delivered, $sent, $Frames($ClosingPeer)];

         // @ The peer is gone: the Close cannot be written, so it is not reported sent
         [, $Orphan, $OrphanPeer] = $Open();
         $Orphan->establish();
         fclose($OrphanPeer);
         $Evidence['unsent'] = [@$Orphan->close(1000), $Orphan->disconnected];

         // @ A handler that closes and still returns a reply: the reply is dropped
         [$ReplyingConnection, , $ReplyingPeer] = $Open(new Policy(
            heartbeatInterval: 3600,
            Handler: static function (Session $Session, Message $Message): string {
               $Session->close(4001);

               return 'late reply';
            }
         ));
         $Replying = $ReplyingConnection->decoded;
         $length = null;
         if ($Replying instanceof Session) {
            $Replying->establish();
            $Replying->Message = new Message(WS::OPCODE_TEXT, 'x');
         }
         $encoded = Encoder_::encode($ReplyingConnection, $length);
         $Evidence['reply'] = [$encoded, $length, $Frames($ReplyingPeer)];

         // @ retire(): 1001 once; a handshaking or closed session is left alone
         [, $Retiring, $RetiringPeer] = $Open();
         $Retiring->establish();
         $Retiring->retire();
         $Retiring->retire();
         [, $Handshaking, $HandshakingPeer] = $Open();
         $Handshaking->retire();
         [, $Closed, $ClosedPeer] = $Open();
         $Closed->establish();
         $Closed->close(1000);
         $Closed->retire();
         $Evidence['retire'] = [
            $Frames($RetiringPeer),
            [$Handshaking->disconnected, $Frames($HandshakingPeer)[0]],
            $Frames($ClosedPeer)[0],
         ];

         // @ Connected throws: reported, closed 1011, establish() returns
         [, $Failing, $FailingPeer] = $Open(new Policy(
            heartbeatInterval: 3600,
            Connected: static function (Session $Session): void {
               throw new RuntimeException('connected-failure');
            }
         ));
         $Failing->establish();
         $Evidence['connected'] = [$Failing->disconnected, $Frames($FailingPeer)];

         // @ Disconnected throws: reported, the teardown completes
         [, $Leaving] = $Open(new Policy(
            heartbeatInterval: 3600,
            Disconnected: static function (Session $Session): void {
               throw new RuntimeException('disconnected-failure');
            }
         ));
         $Leaving->establish();
         $Leaving->disconnect();
         $Evidence['disconnected'] = [$Leaving->disconnected, $Leaving->timer, $Leaving->watched];
         $Evidence['reports'] = $Reports;
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         Throwables::$reporters = $PreviousReporters;
         foreach ($Sessions as $Session) {
            try {
               $Session->disconnect();
            }
            catch (Throwable) {}
         }
         TCP_Server_CLI::$connectionIdleTimeout = $previousIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $Stream) {
               if (is_resource($Stream)) {
                  fclose($Stream);
               }
            }
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );
      yield assert(
         assertion: $Evidence['close'] === [true, false, false, false, [[['close', 4000, 'bye']], true]],
         description: 'close() sends one Close and ends the connection; nothing is written after it: ' . json_encode($Evidence['close'])
      );
      yield assert(
         assertion: $Evidence['unsent'] === [false, true],
         description: 'a Close the peer can no longer get is not reported sent, and the session ends: ' . json_encode($Evidence['unsent'])
      );
      yield assert(
         assertion: $Evidence['reply'] === ['', 0, [[['close', 4001, '']], true]],
         description: 'a reply returned after the handler closed is dropped: ' . json_encode($Evidence['reply'])
      );
      yield assert(
         assertion: $Evidence['retire'] === [
            [[['close', 1001, 'Going Away']], true],
            [false, []],
            [['close', 1000, '']],
         ],
         description: 'retire() closes an established session with 1001 once, and leaves a handshaking or closed one alone: ' . json_encode($Evidence['retire'])
      );
      yield assert(
         assertion: $Evidence['connected'] === [true, [[['close', 1011, '']], true]],
         description: 'a Connected handler that throws closes its session with 1011: ' . json_encode($Evidence['connected'])
      );
      yield assert(
         assertion: $Evidence['disconnected'] === [true, 0, false],
         description: 'a Disconnected handler that throws does not stop the teardown: ' . json_encode($Evidence['disconnected'])
      );
      yield assert(
         assertion: $Evidence['reports'] === [
            ['connected-failure', ['interface' => 'WPI', 'phase' => 'Connected', 'peer' => '127.0.0.1']],
            ['disconnected-failure', ['interface' => 'WPI', 'phase' => 'Disconnected', 'peer' => '127.0.0.1']],
         ],
         description: 'each hook failure is reported once, with its phase and peer: ' . json_encode($Evidence['reports'])
      );
   }
);
