<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


use function pack;

use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


/**
 * Entry decoder for HTTP/2-only listeners (`Protocols::HTTP2`).
 *
 * Installed on `Server::$Decoder` when HTTP/1.x is disabled: on cleartext TCP,
 * the first read replaces itself on the connection with a stateful
 * `Decoder_HTTP2` instance and delegates directly, so non-HTTP/2 traffic
 * receives `GOAWAY(PROTOCOL_ERROR)` instead of falling back to HTTP/1.1. Over
 * TLS, `HTTP_Server_CLI::$Protocols['h2']` attaches `Decoder_HTTP2` only when
 * ALPN selects `h2`; any encrypted connection that reaches this decoder did not
 * negotiate `h2` and is rejected immediately with `GOAWAY(PROTOCOL_ERROR)`
 * (RFC 9113 §3.2).
 */
class Decoder_HTTP2_Only extends Decoders
{
   public function decode (Packages $Package, string $buffer, int $size): States
   {
      /** @var TCP_Packages $Package */
      // ? TLS without ALPN `h2` must never promote via cleartext prior knowledge.
      if ($Package->Connection->encrypted) {
         $Package->reject(
            Frame::pack(
               HTTP2::FRAME_GOAWAY,
               0,
               0,
               pack('NN', 0, Errors::Protocol->value) . 'ALPN h2 required'
            )
         );

         return States::Rejected;
      }

      $Decoder = new Decoder_HTTP2;
      $Package->Decoder = $Decoder;
      $Package->decoded = $Decoder;

      return $Decoder->decode($Package, $buffer, $size);
   }
}
