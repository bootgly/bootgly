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
 * An undecodable header block is a connection error (RFC 9113 §4.3): the
 * server answers GOAWAY(COMPRESSION_ERROR) and closes the connection.
 *
 * - Control: a valid Huffman-coded `:authority` (RFC 7541 C.4.1) is served
 *   on stream 1; Huffman zero padding on stream 3 of the same connection
 *   then draws GOAWAY with last-stream-id 1, the stream it processed.
 * - Each block below opens stream 1 on a fresh connection:
 *   - Huffman padding that is not an EOS prefix (zero bits), padding longer
 *     than 7 bits, an EOS symbol inside the data, and a Huffman `:path`
 *     whose padding ends in a zero bit;
 *   - a string length cut mid-integer;
 *   - a dynamic table size update cut after its 5-bit prefix, and one cut
 *     after a continuation octet — only the integer-truncation guard refuses
 *     these: read as a partial value, either is a valid size and the block
 *     an empty header list;
 *   - an indexed field (62) the empty dynamic table does not hold.
 *
 *   Their GOAWAY carries last-stream-id 0, a deliberate pin: stream 1 is
 *   refused before any action is taken on it. RFC 9113 §6.8 sets the last
 *   stream id to the highest stream the server might have acted on, so 0 is
 *   the strict value.
 */
return new Test(
   description: 'It should answer an undecodable header block with GOAWAY(COMPRESSION_ERROR) and close (RFC 9113 §4.3)',
   test: new Assertions(Case: function (): Generator {
      // ! GOAWAY payload → [last stream id, error code]
      $parse = static function (null|array $frame): null|array {
         $payload = $frame['payload'] ?? '';
         if (strlen($payload) < 8) {
            return null;
         }
         /** @var array{last: int, error: int} $parts */
         $parts = unpack('Nlast/Nerror', $payload);

         // :
         return [$parts['last'], $parts['error']];
      };
      // ! :method GET, :scheme http, :path / (static indices), then :authority
      $prefix = "\x82\x86\x84";

      // @ Control: a valid Huffman :authority (RFC 7541 C.4.1) is served
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS);
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         hex2bin('828684418cf1e3c2e5f23a6ba0ab90f4ff')
      ));
      $headers = $Client->expect(HTTP2::FRAME_HEADERS);
      $fields = (new HPACK)->decode($headers['payload'] ?? '', PHP_INT_MAX) ?? [];
      $data = $Client->expect(HTTP2::FRAME_DATA);
      yield new Assertion(
         description: 'Valid Huffman :authority → :status 200 and the handler body on stream 1',
      )
         ->expect([$headers['stream'] ?? 0, $fields[0] ?? null, $data['payload'] ?? ''])
         ->to->be([1, [':status', '200'], 'method=GET;uri=/;protocol=HTTP/2;body='])
         ->assert();

      // @ Invalid Huffman on the same connection (stream 3): zero padding
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         3,
         "{$prefix}\x41\x81\x18"
      ));
      $goaway = $Client->expect(HTTP2::FRAME_GOAWAY);
      yield new Assertion(
         description: 'Huffman zero padding on stream 3 → GOAWAY(last 1, COMPRESSION_ERROR)',
      )
         ->expect($parse($goaway))
         ->to->be([1, Errors::Compression->value])
         ->assert();
      yield new Assertion(
         description: '...and the connection is closed',
      )
         ->expect($Client->detect())
         ->to->be(true)
         ->assert();
      $Client->close();

      // @ Fresh connections: each undecodable block is a connection error
      $blocks = [
         // # 'a' (00011) + 000 padding
         ["{$prefix}\x41\x81\x18", 'Huffman zero padding'],
         // # 8 ones of padding
         ["{$prefix}\x41\x81\xff", 'Huffman 8-bit padding'],
         // # EOS + 11 padding
         ["{$prefix}\x41\x84\xff\xff\xff\xff", 'Huffman EOS in the data'],
         // # Huffman :path value, padding 1111110
         ["\x82\x86\x44\x84\x00\x00\x00\x7e\x41\x01a", 'Huffman :path with a zero padding bit'],
         // # Value length continuation cut at the end of the block
         ["{$prefix}\x41\x7f", 'string length cut mid-integer'],
         // # Dynamic table size update (001xxxxx) cut after its 5-bit prefix
         ["\x3f", 'size update cut after its prefix'],
         // # ...and cut after a continuation octet
         ["\x3f\xff", 'size update cut mid-continuation'],
         // # Indexed field 62 with an empty dynamic table
         ["{$prefix}\xbe", 'unknown dynamic index']
      ];
      foreach ($blocks as [$block, $label]) {
         $Client = new Client;
         $Client->preface();
         $Client->expect(HTTP2::FRAME_SETTINGS);
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            $block
         ));
         $goaway = $Client->expect(HTTP2::FRAME_GOAWAY);
         $closed = $Client->detect();
         yield new Assertion(
            description: "{$label} → GOAWAY(last 0, COMPRESSION_ERROR) and close",
         )
            ->expect([$parse($goaway), $closed])
            ->to->be([[0, Errors::Compression->value], true])
            ->assert();
         $Client->close();
      }
   })
);
