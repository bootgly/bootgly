<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * 300 small h2 requests in one burst, in TLS records of one request, then of 40.
 *
 * One read takes several of the records that wait, and the decoder answers 256
 * requests at most in one read, past which it ends the connection. The bytes a
 * read may hold with them (`Packages::PULL_BYTES`) keep it below: every request
 * is answered, and there is no GOAWAY.
 */
return new Test(
   description: 'It should answer every request of a burst of small TLS records',
   test: new Assertions(Case: function (): Generator {
      foreach ([1, 40] as $each) {
         $Client = new Client('ssl://127.0.0.1:8086', [
            'ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false,
               'allow_self_signed' => true,
               'alpn_protocols' => 'h2',
            ],
         ]);
         fwrite($Client->Socket, HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0));

         // ! The smallest request there is: GET, https, `/` (the static table), and an authority of one octet
         $records = array_fill(0, (int) ceil(300 / $each), '');
         for ($request = 0; $request < 300; $request++) {
            $records[intdiv($request, $each)] .= Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
               2 * $request + 1,
               "\x82\x87\x84\x01\x01a"
            );
         }
         // @@ One write, one record
         foreach ($records as $record) {
            fwrite($Client->Socket, $record);
         }

         // @@ Every frame, until the last answer
         $answered = [];
         $away = 0;
         $deadline = microtime(true) + 5.0;
         while (count($answered) < 300 && microtime(true) < $deadline) {
            $frame = $Client->frame(1.0);
            if ($frame === null) {
               break;
            }
            if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
               $away++;
            }
            else if ($frame['stream'] > 0 && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $answered[$frame['stream']] = true;
            }
         }
         $Client->close();

         yield new Assertion(
            description: "300 requests, {$each} in a record → 300 answers and no GOAWAY",
         )
            ->expect([count($answered), $away])
            ->to->be([300, 0])
            ->assert();
      }
   })
);
