<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI\Encoders;


use function is_string;
use function strlen;
use Throwable;

use Bootgly\ABI\Debugging\Data\Throwables;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Server_CLI\Encoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


class Encoder_ extends Encoders
{
   /**
    * @param int<0, max>|null $length
    * @param-out int<0, max>|null $length
    */
   public static function encode (Packages $Package, null|int &$length): string
   {
      $Session = $Package->decoded;

      // ? No session yet (decoder still in the handshake state).
      if ($Session instanceof Session === false) {
         $length = 0;
         return '';
      }

      // # Handshake phase — flush the 101 first, THEN establish. A Connected
      //   handler may send frames during establish(); writing the 101 here
      //   keeps it ahead of those frames on the wire.
      if ($Session->handshake !== '') {
         $response = $Session->handshake;
         $Session->handshake = '';

         $Session->deliver($response);
         $Session->establish();

         $length = 0;
         return '';
      }

      // # Control echoes (pong / close) queued by the decoder.
      if ($Session->outbox !== '') {
         $out = $Session->outbox;
         $Session->outbox = '';

         $length = strlen($out);
         return $out;
      }

      // # Completed data message — dispatch the user handler and frame the reply.
      $Message = $Session->Message;
      if ($Message !== null) {
         $Session->Message = null;

         // ! The endpoint's handler (an HTTP route's upgrade), else the
         //   dedicated server's — never the HTTP handler of the same process
         $Policy = $Session->Policy;
         if ($Policy !== null) {
            $Handler = $Policy->Handler;
         }
         else if ( isSet(SAPI::$Handler) ) {
            $Handler = SAPI::$Handler;
         }
         else {
            $Handler = null;
         }

         $reply = null;
         if ($Handler !== null) {
            try {
               $reply = $Handler($Session, $Message);
            }
            catch (Throwable $Throwable) {
               // @ Report — the session goes on, so the failure must leave
               //   a trace of its own (the `exceptions` channel)
               Throwables::notify($Throwable, [
                  'interface' => 'WPI',
                  'phase' => 'Message',
                  'peer' => $Session->Connection->ip,
               ]);

               Throwables::debug($Throwable);
            }
         }

         // ?: Handler returned a string reply — frame it as one message,
         //    unless the handler closed the session (no data after its Close)
         if (is_string($reply) && $reply !== '' && $Session->disconnected === false) {
            $opcode = $Message->binary
               ? WS::OPCODE_BINARY
               : WS::OPCODE_TEXT;

            $rsv1 = 0;
            $payload = $reply;
            if ($Session->Deflator !== null) {
               [$payload, $rsv1] = $Session->deflate($reply);
            }

            $frame = Frame::encode($opcode, $payload, true, $rsv1);

            $length = strlen($frame);
            return $frame;
         }
      }

      // : Intermediate fragment / handler sent out-of-band / nothing to write.
      $length = 0;
      return '';
   }
}
