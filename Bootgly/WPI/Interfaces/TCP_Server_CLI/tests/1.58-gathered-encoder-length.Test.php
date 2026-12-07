<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function assert;
use function json_encode;
use function strlen;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Packages as Server_Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a response is held only when it is written whole: the
 * bytes its encoder reports are the bytes that leave.
 *
 * The second encode of a pipelined read returns `R2XX` while the first
 * response is held, and reports a length other than its buffer's:
 *
 * - 2 bytes: it is not held — only `R2` reaches the wire, behind the held
 *   first response and in front of the third;
 * - 9 bytes, past its buffer: the ordered writer refuses it and aborts the
 *   connection, and the held first response still leaves, as on any close.
 */
return new Test(
   description: 'TCP_Server_CLI: a response is held only when its encoder reports its whole buffer',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      // ! The second response is `R2XX`; the length its encoder reports is set per case
      $Lengths = new class implements Encoder {
         public static int $responses = 0;
         public static int $reported = 0;

         public static function encode (Server_Packages $Package, null|int &$length): string
         {
            $ordinal = ++self::$responses;
            $body = $ordinal === 2 ? 'R2XX' : "R{$ordinal}";
            $length = $ordinal === 2 ? self::$reported : strlen($body);

            return $body;
         }
      };

      /**
       * Read three pipelined requests, the second encode reporting
       * `$reported` bytes.
       *
       * @return array{0:string,1:bool}
       */
      $read = static function (int $reported) use ($Bench, $Lengths): array {
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         $Lengths::$responses = 0;
         $Lengths::$reported = $reported;
         TCPServer::$Encoder = $Lengths;

         try {
            // @
            $Connection->reading($Socket);
         }
         finally {
            TCPServer::$Encoder = new Responder;
         }

         // :
         return [Wire::$written, $Connection->status === Connections::STATUS_CLOSED];
      };

      try {
         // # Fewer bytes than the buffer
         $fewer = $read(2);

         yield assert(
            assertion: $fewer === ['R1R2R3', false],
            description: "fewer bytes: only the reported ones leave, in order (got: {$show($fewer)})"
         );

         // # More bytes than the buffer
         $more = $read(9);

         yield assert(
            assertion: $more === ['R1', true],
            description: "past its buffer: the connection aborts, and the held response still leaves (got: {$show($more)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
