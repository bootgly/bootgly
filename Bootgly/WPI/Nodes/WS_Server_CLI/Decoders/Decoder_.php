<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;


use function time;
use Closure;
use SensitiveParameter;

use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


class Decoder_ extends Decoders
{
   /**
    * Absolute wall-second deadline for receiving a complete WebSocket
    * HTTP/1.1 upgrade head (mirrors `HTTP_Server_CLI\Decoders\Decoder_`).
    */
   private const int HEADER_READ_TIMEOUT = 5;

   // * Metadata
   /** @var null|Closure(TCP_Packages, int): (null|Connection) */
   private static null|Closure $ArmDeadline = null;
   /** @var null|Closure(Connection): void */
   private static null|Closure $EnrollCarry = null;

   /**
    * Decode the HTTP/1.1 upgrade head and answer the handshake.
    *
    * The buffer is the raw head — its `Authorization` and `Cookie` lines
    * included — and the guards, the upgrade predicate and the HTTP fallback
    * run under this frame: it never reaches a stack trace.
    */
   public function decode (Packages $Package, #[SensitiveParameter] string $buffer, int $size): States
   {
      /** @var TCP_Packages $Package */
      // ? Parse the HTTP/1.1 upgrade head — reuses the HTTP framing parser.
      //   `null` means the head is incomplete (wait) OR the parser already
      //   rejected it (it called `$Package->reject()`); disambiguate via
      //   `$Package->rejected`.
      $Frame = Frame::parse($Package, $buffer, $size);
      if ($Frame === null) {
         $Package->consumed = 0;
         if ($Package->rejected) {
            return States::Rejected;
         }

         self::arm($Package);

         return States::Incomplete;
      }

      // ? Plain HTTP request (no upgrade token) — serve the configured
      //   fallback (e.g. the WebSocket client page) instead of rejecting.
      if (
         Handshake::$fallback !== null
         && Handshake::check(Handshake::read($Frame->fields, 'upgrade'), 'websocket') === false
      ) {
         $result = (Handshake::$fallback)($Frame->URI, $Frame->fields);
         $Package->reject(
            $result === null
               ? Handshake::deny(404)
               : Handshake::serve($result[0], $result[1])
         );
         return States::Rejected;
      }

      // ? Validate the WebSocket upgrade.
      $code = Handshake::validate($Frame->method, $Frame->protocol, $Frame->fields);
      if ($code !== null) {
         $Package->reject(Handshake::deny($code));
         return States::Rejected;
      }

      // ? Enforce the configured Origin allowlist BEFORE authentication guards
      //   (H-WS-6): refuse cross-site browser handshakes with 403 before any
      //   guard runs.
      if (Handshake::admit($Frame->fields) === false) {
         $Package->reject(Handshake::deny(403));
         return States::Rejected;
      }

      // ? Authenticate the handshake against the configured guards, if any.
      $Authenticated = null;
      if (Handshake::$Guards !== []) {
         $Authenticated = Handshake::authenticate($Frame->fields, Handshake::$Guards);
         if ($Authenticated === null) {
            $challenge = Handshake::challenge(Handshake::$Guards);
            $Package->reject(Handshake::deny(401, $challenge));
            return States::Rejected;
         }
      }

      // ? Custom upgrade predicate (Events::HandshakeRequested);
      //   a `false` return rejects the upgrade with 403.
      if (Handshake::permit($Frame->fields) === false) {
         $Package->reject(Handshake::deny(403));
         return States::Rejected;
      }

      // ! Successful handshake
      $key = Handshake::read($Frame->fields, 'sec-websocket-key');
      $accept = Handshake::accept($key);
      $subprotocol = Handshake::negotiate(
         Handshake::read($Frame->fields, 'sec-websocket-protocol'),
         Handshake::$subprotocols
      );
      // @ permessage-deflate negotiation (RFC 7692).
      $extensions = Handshake::resolve(
         Handshake::read($Frame->fields, 'sec-websocket-extensions')
      );
      $response = Handshake::build($accept, $subprotocol, Handshake::extend($extensions));

      // @ Build the per-connection session and arm the 101 response.
      $Session = new Session($Package->Connection);
      $Session->subprotocol = $subprotocol;
      if ($Authenticated !== null) {
         $Session->identity = $Authenticated->identity;
         $Session->claims = $Authenticated->claims;
         $Session->tokenHeaders = $Authenticated->tokenHeaders;
      }
      if ($extensions !== []) {
         $Session->compress($extensions);
      }
      $Session->handshake = $response;

      // @ Swap to the shared (stateless) frame decoder; persist the session;
      //   mark the head as consumed. The read engine's pipeline loop then
      //   re-decodes any trailing bytes with this decoder in the SAME read
      //   cycle. `Decoders::$Framing` is installed by the node so this entry
      //   decoder never references its later sibling directly.
      $Package->decoded = $Session;
      $Package->Decoder = self::$Framing;
      $Package->consumed = $Frame->separatorPosition + 4;

      // :
      return States::Complete;
   }

   /** Arm the absolute upgrade head-read deadline once on `$Package`. */
   private static function arm (TCP_Packages $Package): void
   {
      self::$ArmDeadline ??= Closure::bind(
         static function (TCP_Packages $Package, int $timeout): null|Connection {
            if ($Package->carryStarted === 0) {
               $now = time();
               $Package->carryStarted = $now;
               $Package->carryDeadline = $now + $timeout;
            }

            return $Package->Peer ?? ($Package instanceof Connection ? $Package : null);
         },
         null,
         TCP_Packages::class
      );
      $Connection = (self::$ArmDeadline)($Package, self::HEADER_READ_TIMEOUT);

      if ($Connection !== null) {
         self::$EnrollCarry ??= Closure::bind(
            static function (Connection $Connection): void {
               Connections::enroll($Connection, false);
            },
            null,
            Connections::class
         );
         (self::$EnrollCarry)($Connection);
      }
   }
}
