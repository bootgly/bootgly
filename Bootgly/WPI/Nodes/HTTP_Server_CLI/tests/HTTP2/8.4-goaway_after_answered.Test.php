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
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * Wire order of a connection error that follows answered streams of the
 * same read (RFC 9113 §5.4.1, §6.8).
 *
 * The streams completed before the faulty frame are answered in full, then
 * the GOAWAY names the last of them, then the connection ends: the
 * responses, the GOAWAY and the EOF, in that order. A stream after the
 * faulty frame is never processed — the GOAWAY does not name it and it gets
 * no response. A transport that holds the responses of a read must send
 * them before the GOAWAY, and never drop them when it closes.
 */
return new Test(
   description: 'It should answer the streams before a connection error in full, then send GOAWAY naming the last, then close',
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
      //   pins (`:status` of a header block, a body, the GOAWAY last stream
      //   and error code)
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
                  if ($name === ':status') {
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
      //   `$quiet` seconds (or until the server closed): a late, extra or
      //   duplicated frame joins the list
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
      // ! A PING whose payload is not 8 octets: a connection error
      //   (FRAME_SIZE_ERROR), found after the streams before it completed
      $faulty = Frame::pack(HTTP2::FRAME_PING, 0, 0, 'short');
      $error = Errors::FrameSize->value;

      // --- The faulty frame after two streams

      // @ PREFACE + SETTINGS + HEADERS(1) + HEADERS(3) + faulty PING, in ONE write
      $Client = new Client;
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . $open(1, '/wire/1')
         . $open(3, '/wire/3')
         . $faulty
      );
      $frames = $collect($Client, 7);
      $closed = $Client->detect();
      yield new Assertion(
         description: 'Streams 1 and 3 answered in full, then GOAWAY(last 3, FRAME_SIZE_ERROR)',
      )
         ->expect($frames)
         ->to->be([
            'SETTINGS #0 0x00',
            'SETTINGS #0 0x01 size=0',
            'HEADERS #1 0x04 :status=200',
            "DATA #1 0x01 {$body('/wire/1')}",
            'HEADERS #3 0x04 :status=200',
            "DATA #3 0x01 {$body('/wire/3')}",
            "GOAWAY #0 0x00 last=3 error={$error}"
         ])
         ->assert();
      yield new Assertion(
         description: '...then EOF, with no partial frame left over',
      )
         ->expect([$closed, $Client->buffer])
         ->to->be([true, ''])
         ->assert();
      $Client->close();

      // --- The faulty frame between two streams

      // @ PREFACE + SETTINGS + HEADERS(1) + faulty PING + HEADERS(3), in ONE
      //   write: stream 3 is never processed
      $Client = new Client;
      $Client->send(
         HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0)
         . $open(1, '/wire/1')
         . $faulty
         . $open(3, '/wire/3')
      );
      $frames = $collect($Client, 5);
      $closed = $Client->detect();
      yield new Assertion(
         description: 'Stream 1 answered in full, then GOAWAY(last 1, FRAME_SIZE_ERROR); stream 3 gets nothing',
      )
         ->expect($frames)
         ->to->be([
            'SETTINGS #0 0x00',
            'SETTINGS #0 0x01 size=0',
            'HEADERS #1 0x04 :status=200',
            "DATA #1 0x01 {$body('/wire/1')}",
            "GOAWAY #0 0x00 last=1 error={$error}"
         ])
         ->assert();
      yield new Assertion(
         description: '...then EOF, with no partial frame left over',
      )
         ->expect([$closed, $Client->buffer])
         ->to->be([true, ''])
         ->assert();
      $Client->close();
   })
);
