<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\WS_Client_CLI\Message\Frame as ClientFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as ServerFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;


/**
 * `Upgrade::upgrade()` turns an HTTP connection into a WebSocket session of
 * its endpoint: the `101` (with the route's `Set-Cookie` lines) goes out
 * first, the session takes the connection's decoder, encoder and decoded
 * slots, carries the endpoint's Policy and the identity the route
 * authenticated, and is established — a Connected handler's frames follow the
 * `101` on the wire. An HTTP process never built the frame decoder: the
 * upgrade builds it.
 *
 * Also the two handshake helpers it relies on: `Handshake::build()` places the
 * extra header lines in the `101`, and `Handshake::resolve()` follows the
 * endpoint's compression, not the dedicated server's.
 */
return new Test(
   description: 'A WebSocket Upgrade should answer 101 and hand the connection to a session of its endpoint',
   test: function () {
      $Pairs = [];
      /** @var array<int,Session> $Sessions */
      $Sessions = [];
      $Evidence = [
         'error' => '',
         'build' => null,
         'resolve' => null,
         'wire' => null,
         'slots' => null,
         'identity' => null,
         'echo' => null,
         'anonymous' => null,
         'warnings' => null,
      ];
      $SavedUpgrades = HTTP_Server_CLI::$Upgrades;
      $SavedFraming = Decoders::$Framing;
      $previousCompression = Handshake::$compression;
      $previousIdle = TCP_Server_CLI::$connectionIdleTimeout;
      // ! A TLS context an earlier suite left would make every in-process Connection handshake
      $oldContext = isset(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $previousSegments = Display::$segments;
      $PreviousTap = Logger::$Tap;
      $Warned = new ReflectionProperty(Upgrade::class, 'warned');
      $previousWarned = $Warned->getValue();

      try {
         // ! A worker that logged nothing yet
         $Warned->setValue(null, []);
         Display::$segments = Display::NONE;
         $Tap = new Memory;
         Logger::$Tap = $Tap;
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$context = [];

         // @ The handshake helpers
         $Evidence['build'] = Handshake::build('acc', '', '', "Set-Cookie: s=1\r\nSet-Cookie: r=2\r\n")
            === "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: acc\r\nSet-Cookie: s=1\r\nSet-Cookie: r=2\r\n\r\n";
         Handshake::$compression = true;
         $off = Handshake::resolve('permessage-deflate', false);
         $static = Handshake::resolve('permessage-deflate') !== [];
         Handshake::$compression = false;
         $on = Handshake::resolve('permessage-deflate', true) !== [];
         $staticOff = Handshake::resolve('permessage-deflate');
         $Evidence['resolve'] = [$off, $static, $on, $staticOff];
         Handshake::$compression = $previousCompression;

         // ! A connection as the HTTP server holds it, and a request as the route saw it
         $Open = static function () use (&$Pairs): array {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('could not create a socket pair');
            }
            stream_set_blocking($Pair[1], false);
            $Pairs[] = $Pair;

            return [new Connection($Pair[0], '127.0.0.1', 43000 + count($Pairs)), $Pair[1]];
         };
         $Make = static function (array $Extra = [], mixed $identity = null): Request {
            $Request = new Request;
            $Request->method = 'GET';
            $Request->protocol = 'HTTP/1.1';
            $Request->scheme = 'http';
            $Request->identity = $identity;
            if ($identity !== null) {
               $Request->claims = ['sub' => 'user'];
               $Request->tokenHeaders = ['alg' => 'HS256'];
            }
            $Request->Header->define(implode("\r\n", [
               'Host: app.test:8080',
               'Upgrade: websocket',
               'Connection: Upgrade',
               'Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==',
               'Sec-WebSocket-Version: 13',
               ...$Extra,
            ]) . "\r\n");

            return $Request;
         };

         // @ An authenticated upgrade on an endpoint with handlers
         $Chat = new Upgrade(subprotocols: ['chat'], maxFrameSize: 4096);
         $Chat->on(Events::Connected, static function (Session $Session): void {
            $Session->send('hello');
         });
         $Chat->on(Events::MessageReceived, static fn (Session $Session, Message $Message): string => "up:{$Message->payload}");
         [$Connection, $Peer] = $Open();
         $Request = $Make(['Sec-WebSocket-Protocol: chat', 'Sec-WebSocket-Extensions: permessage-deflate'], 'user');
         $fields = [];
         $code = $Chat->negotiate($Request, $fields);
         Decoders::$Framing = null;
         $Chat->upgrade($Connection, $Request, $fields, "Set-Cookie: s=1\r\n");
         $Session = $Connection->decoded;
         if ($Session instanceof Session) {
            $Sessions[] = $Session;
         }
         $wire = (string) fread($Peer, 65536);
         $head = (string) strstr($wire, "\r\n\r\n", true);
         $Hello = ServerFrame::decode(substr($wire, strlen($head) + 4), 0, 1024);
         $Evidence['wire'] = [
            $code,
            str_starts_with($wire, "HTTP/1.1 101 Switching Protocols\r\n"),
            str_contains($head, "\r\nSec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n"),
            str_contains($head, "\r\nSec-WebSocket-Protocol: chat\r\n"),
            str_contains($head, "\r\nSec-WebSocket-Extensions: permessage-deflate"),
            str_ends_with($head, "\r\nSet-Cookie: s=1"),
            $Hello?->opcode,
         ];
         $Evidence['slots'] = [
            $Session instanceof Session,
            Decoders::$Framing instanceof Decoder_Framing && $Connection->Decoder === Decoders::$Framing,
            $Connection->Encoder instanceof Encoder_,
            $Session instanceof Session && $Session->Policy === $Chat->Policy,
            $Session instanceof Session && $Session->established && $Session->subprotocol === 'chat',
         ];
         $Evidence['identity'] = $Session instanceof Session
            ? [$Session->identity, $Session->claims, $Session->tokenHeaders]
            : null;

         // @ The next bytes are frames: decoded by the session, answered by the
         //   endpoint's handler through the connection's encoder (uncompressed)
         $Plain = new Upgrade(anonymous: true);
         $Plain->on(Events::MessageReceived, static fn (Session $Session, Message $Message): string => "up:{$Message->payload}");
         [$PlainConnection] = $Open();
         $PlainRequest = $Make();
         $fields = [];
         $Plain->negotiate($PlainRequest, $fields);
         $Plain->upgrade($PlainConnection, $PlainRequest, $fields, '');
         $PlainSession = $PlainConnection->decoded;
         if ($PlainSession instanceof Session) {
            $Sessions[] = $PlainSession;
         }
         $frame = ClientFrame::encode(WS::OPCODE_TEXT, 'ping');
         $PlainConnection->consumed = 0;
         $state = $PlainConnection->Decoder?->decode($PlainConnection, $frame, strlen($frame))->name;
         $length = null;
         $Encoder = $PlainConnection->Encoder;
         $reply = $Encoder !== null ? $Encoder::encode($PlainConnection, $length) : '';
         $Evidence['echo'] = [$state, $reply === ServerFrame::encode(WS::OPCODE_TEXT, 'up:ping')];

         // @ An anonymous upgrade carries no identity — nor the arrays of one
         $Evidence['anonymous'] = $PlainSession instanceof Session
            ? [$PlainSession->identity, $PlainSession->claims, $PlainSession->tokenHeaders]
            : null;

         // @ An endpoint without a message handler warns, once per worker — a
         //   second one (a route that builds it per request) included
         foreach ([new Upgrade(anonymous: true), new Upgrade(anonymous: true)] as $Silent) {
            [$SilentConnection] = $Open();
            $SilentRequest = $Make();
            $fields = [];
            $Silent->negotiate($SilentRequest, $fields);
            $Silent->upgrade($SilentConnection, $SilentRequest, $fields, '');
            if ($SilentConnection->decoded instanceof Session) {
               $Sessions[] = $SilentConnection->decoded;
            }
         }
         $Evidence['warnings'] = [
            count($Tap->Records),
            str_contains($Tap->Records[0]->message ?? '', 'no MessageReceived handler'),
         ];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ': ' . $Throwable->getMessage();
      }
      finally {
         foreach ($Sessions as $Session) {
            $Session->disconnect();
         }
         HTTP_Server_CLI::$Upgrades = $SavedUpgrades;
         Decoders::$Framing = $SavedFraming;
         Handshake::$compression = $previousCompression;
         TCP_Server_CLI::$connectionIdleTimeout = $previousIdle;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         Display::$segments = $previousSegments;
         Logger::$Tap = $PreviousTap;
         $Warned->setValue(null, $previousWarned);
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
         assertion: $Evidence['build'] === true,
         description: 'Handshake::build() places the extra header lines last in the 101'
      );
      yield assert(
         assertion: $Evidence['resolve'] === [[], true, true, []],
         description: "Handshake::resolve() follows the endpoint's compression, and the static without one: " . json_encode($Evidence['resolve'])
      );
      yield assert(
         assertion: $Evidence['wire'] === [101, true, true, true, true, true, WS::OPCODE_TEXT],
         description: 'the 101 carries the accept key, the subprotocol, the extensions and the cookies, then the Connected frame: ' . json_encode($Evidence['wire'])
      );
      yield assert(
         assertion: $Evidence['slots'] === [true, true, true, true, true],
         description: "the session takes the connection's slots, with the endpoint's Policy, established: " . json_encode($Evidence['slots'])
      );
      yield assert(
         assertion: $Evidence['identity'] === ['user', ['sub' => 'user'], ['alg' => 'HS256']],
         description: 'the session carries the identity the route authenticated: ' . json_encode($Evidence['identity'])
      );
      yield assert(
         assertion: $Evidence['echo'] === ['Complete', true],
         description: "the next bytes are frames, answered by the endpoint's handler: " . json_encode($Evidence['echo'])
      );
      yield assert(
         assertion: $Evidence['anonymous'] === [null, null, null],
         description: 'an anonymous session carries no identity, claims nor token headers: ' . json_encode($Evidence['anonymous'])
      );
      yield assert(
         assertion: $Evidence['warnings'] === [1, true],
         description: 'endpoints without a message handler warn once per worker: ' . json_encode($Evidence['warnings'])
      );
   }
);
