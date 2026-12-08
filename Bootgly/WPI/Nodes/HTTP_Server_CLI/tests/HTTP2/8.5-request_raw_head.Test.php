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
 * An HTTP/2 head keeps no raw block: HPACK carries none, so `Header->raw` is
 * `''` and `Header->length` is `0`, and `Request->raw` builds the field lines
 * from the current field map when it is read — one line per value of a
 * repeated field (a split `cookie` included), the body bytes after the head
 * whether or not `input` was read. A field a middleware removed before the
 * read is absent from it, where HTTP/1 keeps the header block as received;
 * a deferred snapshot (`capture()`) of an HTTP/2 request holds no raw block
 * either.
 */
return new Test(
   description: 'An HTTP/2 Request keeps no raw header block and builds Request->raw from its fields',
   test: new Assertions(Case: function (): Generator {
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
      $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
      // ! One decoder for the whole connection: HEADERS blocks decode in order
      $HPACK = new HPACK(4096);
      // ! One request on its own stream: its `:status` and the JSON report
      //   the `/raw-*` routes answer with
      $exchange = static function (int $stream, array $fields, string $body = '') use ($Client, $HPACK): array {
         $Client->send(
            Frame::pack(
               HTTP2::FRAME_HEADERS,
               HTTP2::FLAG_END_HEADERS | ($body === '' ? HTTP2::FLAG_END_STREAM : 0),
               $stream,
               HPACK::encode($fields)
            )
            . ($body === '' ? '' : Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, $body))
         );

         $status = '';
         $data = '';
         $deadline = microtime(true) + 5.0;
         // @@ Until the stream ends
         while (microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  if ($name === ':status') {
                     $status = $value;
                  }
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA && $frame['stream'] === $stream) {
               $data .= $frame['payload'];
            }
            if ($frame['stream'] === $stream && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               break;
            }
         }

         return [$status, json_decode($data, true) ?? $data];
      };
      $head = [
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/raw-head'],
         [':authority', 'localhost:8085'],
         ['accept', 'text/html'],
         ['accept', 'application/json'],
         ['cookie', 'a=1'],
         ['cookie', 'b=2'],
         ['x-drop', 'gone'],
         ['user-agent', 'spec/8.5']
      ];
      // ! The field lines of that head as the decoder maps it: repeated
      //   fields one line per value, `:authority` as the trailing `host`
      $lines = "accept: text/html\r\naccept: application/json\r\ncookie: a=1\r\ncookie: b=2\r\n"
         . "x-drop: gone\r\nuser-agent: spec/8.5\r\nhost: localhost:8085\r\n";

      // @ GET: the field lines, byte-exact
      [$status, $Report] = $exchange(1, $head);

      yield new Assertion(
         description: 'GET over HTTP/2 → Request->raw is the request line and the field lines of its map',
      )
         ->expect([$status, $Report['raw'] ?? $Report])
         ->to->be(['200', "GET /raw-head HTTP/2\r\n{$lines}\r\n"])
         ->assert();

      yield new Assertion(
         description: 'GET over HTTP/2 → Header->raw is "" and Header->length is 0 (no raw block)',
      )
         ->expect([$Report['header'] ?? null, $Report['length'] ?? null])
         ->to->be(['', 0])
         ->assert();

      // @ POST: the body follows the head before `input` is read
      $body = 'name=raw&x=1';
      $post = $head;
      $post[0] = [':method', 'POST'];
      $post[] = ['content-type', 'text/plain'];
      $post[] = ['content-length', (string) strlen($body)];
      [$status, $Report] = $exchange(3, $post, $body);
      $expected = "POST /raw-head HTTP/2\r\naccept: text/html\r\naccept: application/json\r\ncookie: a=1\r\n"
         . "cookie: b=2\r\nx-drop: gone\r\nuser-agent: spec/8.5\r\ncontent-type: text/plain\r\n"
         . "content-length: 12\r\nhost: localhost:8085\r\n\r\n{$body}";

      yield new Assertion(
         description: 'POST over HTTP/2 → Request->raw ends with the body while input is unread',
      )
         ->expect([$status, $Report['raw'] ?? $Report, $Report['unread'] ?? null])
         ->to->be(['200', $expected, true])
         ->assert();

      // @ A field removed before the read (as a middleware would) is absent
      $removed = $head;
      $removed[2] = [':path', '/raw-removed'];
      [$status, $Report] = $exchange(5, $removed);
      $kept = "accept: text/html\r\naccept: application/json\r\ncookie: a=1\r\ncookie: b=2\r\n"
         . "user-agent: spec/8.5\r\nhost: localhost:8085\r\n";

      yield new Assertion(
         description: 'HTTP/2: a field removed before the read is absent from Request->raw',
      )
         ->expect([$status, $Report['raw'] ?? $Report])
         ->to->be(['200', "GET /raw-removed HTTP/2\r\n{$kept}\r\n"])
         ->assert();

      // @ A deferred snapshot holds no raw block and builds the same lines
      $captured = $head;
      $captured[2] = [':path', '/raw-capture'];
      [$status, $Report] = $exchange(7, $captured);

      yield new Assertion(
         description: 'HTTP/2: a capture() snapshot builds Request->raw from its fields',
      )
         ->expect([$status, $Report['raw'] ?? $Report])
         ->to->be(['200', "GET /raw-capture HTTP/2\r\n{$lines}\r\n"])
         ->assert();

      yield new Assertion(
         description: 'HTTP/2: a capture() snapshot keeps Header->raw "" and Header->length 0',
      )
         ->expect([$Report['header'] ?? null, $Report['length'] ?? null])
         ->to->be(['', 0])
         ->assert();

      $Client->close();

      // @ HTTP/1.1 keeps the header block as received: the removed field stays
      $block = "Host: localhost:8085\r\nX-Drop: gone\r\nAccept: text/html\r\nConnection: close\r\n";
      $Socket = stream_socket_client('tcp://127.0.0.1:8085', $code, $message, 5);
      $response = '';
      if ($Socket !== false) {
         stream_set_timeout($Socket, 5);
         fwrite($Socket, "GET /raw-removed HTTP/1.1\r\n{$block}\r\n");
         // @@ Until the server closes the connection
         while (feof($Socket) === false) {
            $chunk = fread($Socket, 65536);
            if ($chunk === false || ($chunk === '' && stream_get_meta_data($Socket)['timed_out'])) {
               break;
            }
            $response .= $chunk;
         }
         fclose($Socket);
      }
      $separator = strpos($response, "\r\n\r\n");
      $Report = $separator === false ? null : json_decode(substr($response, $separator + 4), true);

      yield new Assertion(
         description: 'HTTP/1.1: the removed field stays in Request->raw and Header->raw (the block as received)',
      )
         ->expect([
            $Report['raw'] ?? $response,
            $Report['header'] ?? null,
            $Report['length'] ?? null
         ])
         ->to->be([
            "GET /raw-removed HTTP/1.1\r\n{$block}\r\n",
            $block,
            strlen($block)
         ])
         ->assert();
   })
);
