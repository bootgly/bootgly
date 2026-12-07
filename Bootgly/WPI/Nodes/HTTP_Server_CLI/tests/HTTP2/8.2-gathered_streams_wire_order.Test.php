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
 * Wire order of one read that carries control frames between streams.
 *
 * Every frame the server owes for one read leaves in the order the read
 * produced it: the control frames the decoder queued before a stream
 * completed (SETTINGS, its ACK, a PING ACK) precede that stream's response,
 * the responses follow stream completion order, and a control frame queued
 * after a stream (a PING ACK, flushed by the decoder or by a WINDOW_UPDATE's
 * pump) follows that stream's response and precedes the next one. A
 * transport that holds the responses of a read to send them together must
 * keep that order for every writer that bypasses it.
 *
 * Write boundaries are not observable — the base server sends one write per
 * response — so the spec pins the parse of the byte stream instead: exactly
 * these frames, in this order, nothing after them and no partial frame left
 * over (a frame split or interleaved across writes would parse as others).
 */
return new Test(
   description: 'It should keep the wire order of control frames and stream responses produced by one read',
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
      //   pins (`:status` and `link` of a header block, a body, a PING payload)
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
            case HTTP2::FRAME_PING:
               // :
               return "PING #{$stream} {$flags} {$payload}";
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
            case HTTP2::FRAME_GOAWAY:
               // ?: The fixed part — last stream id and error code — comes first
               if ($size < 8) {
                  // :
                  return "GOAWAY #{$stream} {$flags} size={$size}";
               }
               /** @var array{last: int, error: int} $parts */
               $parts = unpack('Nlast/Nerror', $payload);

               // :
               return "GOAWAY #{$stream} {$flags} last={$parts['last']} error={$parts['error']}";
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

      // --- One read opens the connection

      // @ PREFACE + SETTINGS + PING + HEADERS(1) + HEADERS(3) + PING +
      //   WINDOW_UPDATE(0) + HEADERS(5), in ONE write
      $Client = new Client;
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'before-1')
         . $open(1, '/wire/1')
         . $open(3, '/wire/3')
         . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'before-5')
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1024))
         . $open(5, '/wire/5')
      );
      $frames = $collect($Client, 10);
      yield new Assertion(
         description: 'SETTINGS, its ACK and the first PING ACK precede stream 1; the second PING ACK sits between streams 3 and 5',
      )
         ->expect($frames)
         ->to->be([
            'SETTINGS #0 0x00',
            'SETTINGS #0 0x01 size=0',
            'PING #0 0x01 before-1',
            'HEADERS #1 0x04 :status=200',
            "DATA #1 0x01 {$body('/wire/1')}",
            'HEADERS #3 0x04 :status=200',
            "DATA #3 0x01 {$body('/wire/3')}",
            'PING #0 0x01 before-5',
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

      // --- One read on the open connection

      // @ PING + HEADERS(7) + SETTINGS + HEADERS(9) + PING + HEADERS(11), in
      //   ONE write: every control frame is flushed at a stream's completion
      $Client->send(
         Frame::pack(HTTP2::FRAME_PING, 0, 0, 'before-7')
         . $open(7, '/wire/7')
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . $open(9, '/wire/9')
         . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'before11')
         . $open(11, '/wire/11')
      );
      $frames = $collect($Client, 9);
      yield new Assertion(
         description: 'On an open connection each ACK leaves between the responses it was queued between',
      )
         ->expect($frames)
         ->to->be([
            'PING #0 0x01 before-7',
            'HEADERS #7 0x04 :status=200',
            "DATA #7 0x01 {$body('/wire/7')}",
            'SETTINGS #0 0x01 size=0',
            'HEADERS #9 0x04 :status=200',
            "DATA #9 0x01 {$body('/wire/9')}",
            'PING #0 0x01 before11',
            'HEADERS #11 0x04 :status=200',
            "DATA #11 0x01 {$body('/wire/11')}"
         ])
         ->assert();
      yield new Assertion(
         description: '...and again no partial frame is left over',
      )
         ->expect($Client->buffer)
         ->to->be('')
         ->assert();

      $Client->close();
   })
);
