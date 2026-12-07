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
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * Wire order of an interim 103 among the streams of one read.
 *
 * `Response::hint()` writes its interim HEADERS straight to the transport,
 * while the handler of its stream still runs. When the stream before it in
 * the same read is already answered, that response stays ahead of the 103:
 * stream 1 complete, then the 103 of stream 3, then the final 200 and DATA
 * of stream 3, then stream 5. A transport that holds the responses of a read
 * must send what it holds before the interim bytes, and the interim bytes
 * before the final response.
 */
return new Test(
   description: 'It should send a hinted stream\'s 103 after the responses before it and before its final response',
   test: new Assertions(Case: function (): Generator {
      $open = static fn (int $stream, string $path): string => Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         $stream,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'localhost:8085']
         ])
      );
      // ! One line per frame: type, stream, flags and the octets this spec
      //   pins (`:status` and `link` of a header block, a body)
      $describe = static function (array $frame): string {
         $type = $frame['type'];
         $stream = $frame['stream'];
         $flags = sprintf('0x%02x', $frame['flags']);
         $payload = $frame['payload'];
         $size = strlen($payload);

         switch ($type) {
            case HTTP2::FRAME_SETTINGS:
               // :
               return ($frame['flags'] & HTTP2::FLAG_ACK) !== 0
                  ? "SETTINGS #{$stream} {$flags} size={$size}"
                  : "SETTINGS #{$stream} {$flags}";
            case HTTP2::FRAME_HEADERS:
               $fields = (new HPACK)->decode($payload, PHP_INT_MAX);
               if ($fields === null) {
                  // :
                  return "HEADERS #{$stream} {$flags} undecodable";
               }
               $pinned = '';
               foreach ($fields as [$name, $value]) {
                  if ($name === ':status' || $name === 'link') {
                     $pinned .= " {$name}={$value}";
                  }
               }

               // :
               return "HEADERS #{$stream} {$flags}{$pinned}";
            case HTTP2::FRAME_DATA:
               // :
               return "DATA #{$stream} {$flags} {$payload}";
            default:
               // :
               return "TYPE{$type} #{$stream} {$flags} size={$size}";
         }
      };
      // ! Every frame until `$count` arrived, then whatever follows within
      //   `$quiet` seconds: a late, extra or duplicated frame joins the list
      $collect = static function (Client $Client, int $count, float $quiet = 0.3) use ($describe): array {
         $frames = [];
         $deadline = microtime(true) + 3.0;

         // @@ The expected frames
         while (count($frames) < $count) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
               break;
            }
            $frame = $Client->frame($left);
            if ($frame === null) {
               break;
            }
            $frames[] = $describe($frame);
         }
         // @@ Anything past them
         while (($frame = $Client->frame($quiet)) !== null) {
            $frames[] = $describe($frame);
         }

         // :
         return $frames;
      };
      $body = static fn (string $path): string => "method=GET;uri={$path};protocol=HTTP/2;body=";

      // @ PREFACE + SETTINGS + HEADERS(1) plain + HEADERS(3) hinted +
      //   HEADERS(5) plain, in ONE write
      $Client = new Client;
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . $open(1, '/wire/1')
         . $open(3, '/hints')
         . $open(5, '/wire/5')
      );
      $frames = $collect($Client, 9);
      yield new Assertion(
         description: 'Stream 1 complete, then the 103 of stream 3, then its 200 and DATA, then stream 5',
      )
         ->expect($frames)
         ->to->be([
            'SETTINGS #0 0x00',
            'SETTINGS #0 0x01 size=0',
            'HEADERS #1 0x04 :status=200',
            "DATA #1 0x01 {$body('/wire/1')}",
            'HEADERS #3 0x04 :status=103 link=</app.css>; rel=preload; as=style',
            'HEADERS #3 0x04 :status=200',
            "DATA #3 0x01 {$body('/hints')}",
            'HEADERS #5 0x04 :status=200',
            "DATA #5 0x01 {$body('/wire/5')}"
         ])
         ->assert();
      yield new Assertion(
         description: '...and the byte stream parses into whole frames, no partial frame left over',
      )
         ->expect($Client->buffer)
         ->to->be('')
         ->assert();

      $Client->close();
   })
);
