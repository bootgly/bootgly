<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame as ClientFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as ServerFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session\Policy;


/**
 * A session built with a `Session\Policy` (an `HTTP_Server_CLI` route's
 * WebSocket endpoint) reads its limits and handlers from it — never from the
 * dedicated server's statics, not even where the Policy holds `null` — and a
 * session without one reads the statics live.
 *
 * - Limits: every policy hook, a `null` idle timeout and `null` hooks included.
 * - The frame decoder: a frame over the Policy's limit closes `1009` while the
 *   statics would take it.
 * - The message encoder: the Policy's handler answers; with no handler in the
 *   Policy, the process-wide `SAPI::$Handler` (the HTTP server's own handler,
 *   in an HTTP process) is never called.
 */
return new Test(
   description: 'A WebSocket session should read its limits and handlers from its Policy, and the statics only without one',
   test: function () {
      $Pairs = [];
      /** @var array<int,Session> $Sessions */
      $Sessions = [];
      $Evidence = [
         'error' => '',
         'statics' => null,
         'live' => null,
         'policy' => null,
         'framing' => null,
         'dispatch' => null,
      ];
      $Saved = [
         Session::$heartbeatInterval,
         Session::$idleTimeout,
         Session::$maxFrameSize,
         Session::$maxMessageSize,
         Session::$maxMessageWallTime,
         Session::$onConnected,
         Session::$onDisconnected,
      ];
      $previousIdle = TCP_Server_CLI::$connectionIdleTimeout;
      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $HadHandler = new ReflectionProperty(SAPI::class, 'Handler')->isInitialized();
      $OldHandler = $HadHandler ? SAPI::$Handler : null;

      try {
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];
         $Open = static function (null|Policy $Policy = null) use (&$Pairs, &$Sessions): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('could not create a socket pair');
            }
            stream_set_blocking($Pair[1], false);
            $Pairs[] = $Pair;
            $Connection = new Connection($Pair[0], '127.0.0.1', 42000 + count($Pairs));
            $Session = new Session($Connection, $Policy);
            $Connection->decoded = $Session;
            $Sessions[] = $Session;

            return [$Connection, $Session, $Pair[1]];
         };
         $Read = static fn (Session $Session): array => [
            $Session->heartbeat,
            $Session->timeout,
            $Session->frameLimit,
            $Session->messageLimit,
            $Session->wallTime,
            $Session->Connected,
            $Session->Disconnected,
         ];

         // ! The dedicated server's statics
         $StaticConnected = static function (Session $Session): void {};
         $StaticDisconnected = static function (Session $Session): void {};
         Session::$heartbeatInterval = 11;
         Session::$idleTimeout = 22;
         Session::$maxFrameSize = 33;
         Session::$maxMessageSize = 44;
         Session::$maxMessageWallTime = 55;
         Session::$onConnected = $StaticConnected;
         Session::$onDisconnected = $StaticDisconnected;

         // @ Without a Policy: the statics, read live
         [, $Plain] = $Open();
         $Evidence['statics'] = $Read($Plain) === [11, 22, 33, 44, 55, $StaticConnected, $StaticDisconnected];
         Session::$maxFrameSize = 34;
         $Evidence['live'] = $Plain->frameLimit === 34 && $Plain->Policy === null;
         Session::$maxFrameSize = 33;

         // @ With a Policy: its values — a `null` one too, never the static
         $Handler = static fn (Session $Session, Message $Message): string => "policy:{$Message->payload}";
         $Policy = new Policy(
            heartbeatInterval: 1,
            idleTimeout: null,
            maxFrameSize: 4,
            maxMessageSize: 3,
            maxMessageWallTime: 2,
            Handler: $Handler
         );
         [, $Policed] = $Open($Policy);
         $Evidence['policy'] = $Read($Policed) === [1, null, 4, 3, 2, null, null]
            && $Policed->Policy === $Policy;

         // @ The frame decoder reads the session's limit: 10 bytes pass the
         //   statics' 33 and close the Policy's 4 with 1009
         $Decoder = new Decoder_Framing;
         // ! The close code of the frames the encoder flushes (the decoder
         //   queues its Close in the session's outbox)
         $Code = static function (Connection $Connection): null|int {
            $length = null;
            $Close = ServerFrame::decode(Encoder_::encode($Connection, $length), 0, 1024);
            if ($Close === null || $Close->opcode !== WS::OPCODE_CLOSE || strlen($Close->payload) < 2) {
               return null;
            }
            $unpacked = unpack('n', substr($Close->payload, 0, 2));

            return is_array($unpacked) ? (int) $unpacked[1] : null;
         };
         $Feed = static function (Connection $Connection, string $wire) use ($Decoder): string {
            $Connection->consumed = 0;

            return $Decoder->decode($Connection, $wire, strlen($wire))->name;
         };
         $ten = ClientFrame::encode(WS::OPCODE_BINARY, str_repeat('L', 10));
         [$PlainConnection, $PlainFramed] = $Open();
         $Feed($PlainConnection, $ten);
         [$PolicedConnection, $PolicedFramed] = $Open(new Policy(maxFrameSize: 4));
         $Feed($PolicedConnection, $ten);
         $Evidence['framing'] = [
            $PlainFramed->disconnected,
            $PlainFramed->Message?->payload,
            $PolicedFramed->disconnected,
            $Code($PolicedConnection),
         ];

         // @ The encoder dispatches to the Policy's handler; a Policy without
         //   one never reaches the process handler
         $Called = [];
         SAPI::$Handler = static function (Session $Session, Message $Message) use (&$Called): string {
            $Called[] = $Message->payload;

            return 'process';
         };
         $Dispatch = static function (Session $Session, Connection $Connection, string $payload): string {
            $Session->Message = new Message(WS::OPCODE_TEXT, $payload);
            $length = null;

            return Encoder_::encode($Connection, $length);
         };
         [$HandledConnection, $Handled] = $Open($Policy);
         [$BareConnection, $Bare] = $Open(new Policy);
         [$DedicatedConnection, $Dedicated] = $Open();
         $Evidence['dispatch'] = [
            $Dispatch($Handled, $HandledConnection, 'a') === ServerFrame::encode(WS::OPCODE_TEXT, 'policy:a'),
            $Dispatch($Bare, $BareConnection, 'b'),
            $Dispatch($Dedicated, $DedicatedConnection, 'c') === ServerFrame::encode(WS::OPCODE_TEXT, 'process'),
            $Called,
         ];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         // ! Every session returns its hold to the shared ledger
         foreach ($Sessions as $Session) {
            $Session->disconnect();
         }
         [
            Session::$heartbeatInterval,
            Session::$idleTimeout,
            Session::$maxFrameSize,
            Session::$maxMessageSize,
            Session::$maxMessageWallTime,
            Session::$onConnected,
            Session::$onDisconnected,
         ] = $Saved;
         TCP_Server_CLI::$connectionIdleTimeout = $previousIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         SAPI::$Handler = $OldHandler instanceof Closure
            ? $OldHandler
            : static fn (): null => null;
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
         assertion: $Evidence['statics'] === true && $Evidence['live'] === true,
         description: 'without a Policy, the session reads the statics, live'
      );
      yield assert(
         assertion: $Evidence['policy'] === true,
         description: 'with a Policy, every limit and hook comes from it — a null one never falls back to the static'
      );
      yield assert(
         assertion: $Evidence['framing'] === [false, str_repeat('L', 10), true, 1009],
         description: 'the frame decoder enforces the Policy limit (1009) where the statics would accept the frame'
            . ': ' . json_encode($Evidence)
      );
      yield assert(
         assertion: $Evidence['dispatch'] === [true, '', true, ['c']],
         description: 'the Policy handler answers, a Policy without one dispatches nothing, and only a session without a Policy reaches the process handler'
            . ': ' . json_encode($Evidence)
      );
   }
);
