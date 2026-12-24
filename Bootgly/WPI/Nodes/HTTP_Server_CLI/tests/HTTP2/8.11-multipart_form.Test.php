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

require_once __DIR__ . '/Client.php';


/**
 * A `multipart/form-data` body over HTTP/2 is parsed as over HTTP/1.1: the fields and the files
 * reach the handler, the files through the disk, each stream with a parser of its own.
 *
 * `/form` answers what the handler got; `/form/temporaries`, how many upload files the worker
 * holds on disk.
 */
return new Test(
   description: 'It should parse a multipart/form-data body over HTTP/2: fields and files, per stream, refused and cleaned as over HTTP/1.1',
   test: new Assertions(Case: function (): Generator {
      $Client = new Client('tcp://127.0.0.1:8085');
      $Client->preface();

      $Open = static function (int $stream, null|int $length, string $type = 'multipart/form-data; boundary=XB', string $path = '/form', string ...$types): string {
         $fields = [
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', $path],
            [':authority', 'localhost:8085'],
            ['content-type', $type],
         ];
         foreach ($types as $type) {
            $fields[] = ['content-type', $type];
         }
         if ($length !== null) {
            $fields[] = ['content-length', (string) $length];
         }

         return Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $stream, HPACK::encode($fields));
      };
      $Data = static fn (int $stream, string $bytes, bool $end = false): string => Frame::pack(
         HTTP2::FRAME_DATA, $end ? HTTP2::FLAG_END_STREAM : 0, $stream, $bytes
      );
      $Form = static fn (string $name, string $file): string => "--XB\r\nContent-Disposition: form-data; name=\"name\"\r\n\r\n{$name}\r\n"
         . "--XB\r\nContent-Disposition: form-data; name=\"tags[]\"\r\n\r\nfirst\r\n"
         . "--XB\r\nContent-Disposition: form-data; name=\"file\"; filename=\"{$name}.bin\"\r\nContent-Type: application/octet-stream\r\n\r\n{$file}\r\n--XB--\r\n";
      /**
       * The answers of `$count` streams: status and body, or `RST <code>`.
       *
       * @return array<int,string>
       */
      $Answers = static function (int $count) use ($Client): array {
         $answers = [];
         $open = [];
         $deadline = microtime(true) + 5.0;
         while (count($answers) < $count && microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            $stream = $frame['stream'];
            if ($frame['type'] === HTTP2::FRAME_RST_STREAM && isSet($answers[$stream]) === false) {
               $answers[$stream] = 'RST ' . unpack('N', $frame['payload'])[1];
               continue;
            }
            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ((new HPACK)->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  if ($name === ':status') {
                     $open[$stream] = $value;
                  }
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA) {
               $open[$stream] = ($open[$stream] ?? '') . " {$frame['payload']}";
            }
            else {
               continue;
            }
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $answers[$stream] = $open[$stream] ?? '';
            }
         }
         ksort($answers);

         return $answers;
      };
      /** Sends DATA within what the windows always allow, each round read by the server before the next. */
      $Feed = static function (Client $Peer, int $stream, string $bytes, int $slice) use ($Data): void {
         foreach (str_split($bytes, $slice * intdiv(30_000, $slice)) as $round) {
            $wire = '';
            foreach (str_split($round, $slice) as $part) {
               $wire .= $Data($stream, $part);
            }
            $Peer->send($wire . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'multipar'));
            $Peer->expect(HTTP2::FRAME_PING);
         }
      };
      /** How many upload files the worker holds, once `$expected` are seen or 3 s went by. */
      $next = 1_001;
      $Temporaries = static function (int $expected) use ($Client, $Answers, &$next): int {
         $deadline = microtime(true) + 3.0;
         do {
            $Client->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $next, HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/form/temporaries'],
               [':authority', 'localhost:8085'],
            ])));
            $held = (int) substr($Answers(1)[$next] ?? '200 -1', 4);
            $next += 2;
         } while ($held !== $expected && microtime(true) < $deadline);

         return $held;
      };
      $Expect = static fn (string $name, string $file): string => '200 ' . json_encode([
         'fields' => ['name' => $name, 'tags' => ['first']],
         'file' => ["{$name}.bin", strlen($file), sha1($file)],
         'input' => 0,
         'length' => strlen($Form($name, $file))
      ]);
      // ! The parser gets a form 64 KiB at a time: frames of 7,001 octets make
      //   its second batch end at 140,020, two octets into the last delimiter
      $big = random_bytes(140_018 - strlen($Form('alone', '')) + strlen("\r\n--XB--\r\n"));
      $small = "line\r\n--X\r\n--xB\r\n-- XB";
      $other = random_bytes(3_000);

      // # One form over several batches, the frames cut anywhere, an empty one among them
      $form = $Form('alone', $big);
      $Client->send($Open(1, strlen($form)) . $Data(1, ''));
      $Feed($Client, 1, $form, 7_001);
      $Client->send($Data(1, '', true));
      $answers = $Answers(1);
      yield new Assertion(
         description: 'The fields and the file reach the handler, and the raw body stays out of memory',
         fallback: 'It got ' . json_encode($answers)
      )
         ->expect($answers)
         ->to->be([1 => $Expect('alone', $big)])
         ->assert();

      // # Two forms interleaved byte range by byte range, one with no content-length
      $left = str_split($Form('left', $other), 31);
      $right = str_split($Form('right', "{$other}{$small}"), 37);
      $Client->send($Open(3, null) . $Open(5, strlen(implode('', $right))));
      $wire = '';
      for ($index = 0, $last = max(count($left), count($right)); $index < $last; $index++) {
         $wire .= isSet($left[$index]) ? $Data(3, $left[$index], $index === count($left) - 1) : '';
         $wire .= isSet($right[$index]) ? $Data(5, $right[$index], $index === count($right) - 1) : '';
      }
      $Client->send($wire);
      $answers = $Answers(2);
      yield new Assertion(
         description: 'Two uploads interleaved on one connection keep their own fields and files',
         fallback: 'They got ' . json_encode($answers)
      )
         ->expect($answers)
         ->to->be([3 => $Expect('left', $other), 5 => $Expect('right', "{$other}{$small}")])
         ->assert();

      // # The type in any case, the last of two, and padded frames, whose padding is no part of the form
      $form = $Form('typed', $other);
      $padded = static fn (int $stream, string $bytes, int $pad, bool $end): string => Frame::pack(
         HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED | ($end ? HTTP2::FLAG_END_STREAM : 0), $stream, chr($pad) . $bytes . str_repeat("\0", $pad)
      );
      $Client->send(
         $Open(601, strlen($form), 'Multipart/Form-Data; boundary=XB') . $Data(601, $form, true)
         . $Open(603, strlen($form), 'text/plain', '/form', 'multipart/form-data; boundary=XB') . $Data(603, $form, true)
         . $Open(605, strlen($form)) . $padded(605, substr($form, 0, 60), 20, false) . $padded(605, substr($form, 60), 255, true)
         . $Open(607, strlen($form), 'text/plain; multipart/form-data; boundary=XB') . $Data(607, $form, true)
      );
      $answers = $Answers(4);
      yield new Assertion(
         description: 'A type in capitals, a repeated one and padded frames give the same form; the name of the type inside another is no form',
         fallback: 'They got ' . json_encode($answers)
      )
         ->expect($answers)
         ->to->be([601 => $Expect('typed', $other), 603 => $Expect('typed', $other), 605 => $Expect('typed', $other), 607 => '200 ' . json_encode([
            'fields' => [], 'file' => null, 'input' => strlen($form), 'length' => strlen($form)
         ])])
         ->assert();

      // # The body limit of a route measures a form by what came, declared or not
      $form = $Form('limited', str_repeat('x', 20_000));
      $Limit = static fn (int $stream, null|int $length, string $body): string =>
         $Open($stream, $length, path: '/form/limited') . $Data($stream, substr($body, 0, 16_000)) . $Data($stream, substr($body, 16_000), true);
      $Client->send($Limit(611, strlen($form), $form) . $Limit(613, null, $form) . $Limit(615, null, $Form('limited', $other)));
      $answers = $Answers(3);
      $wire = "POST /form/limited HTTP/1.1\r\nHost: localhost:8085\r\nContent-Type: multipart/form-data; boundary=XB\r\n"
         . "Transfer-Encoding: chunked\r\nConnection: close\r\n\r\n";
      foreach (['chunked, over' => $form, 'chunked, under' => $Form('limited', $other)] as $name => $body) {
         $Socket = stream_socket_client('tcp://127.0.0.1:8085');
         stream_set_timeout($Socket, 3);
         fwrite($Socket, $wire . dechex(strlen($body)) . "\r\n{$body}\r\n0\r\n\r\n");
         $answers[$name] = substr((string) stream_get_contents($Socket), 9, 3);
         fclose($Socket);
      }
      yield new Assertion(
         description: 'BodyParser refuses a form over its size with 413, with no content-length too, over HTTP/2 and in HTTP/1.1 chunks',
         fallback: 'They got ' . json_encode($answers)
      )
         ->expect($answers)
         ->to->be([
            611 => '413 Payload Too Large', 613 => '413 Payload Too Large', 615 => '200 handled',
            'chunked, over' => '413', 'chunked, under' => '200'
         ])
         ->assert();

      // # Refused with all its credit in flight, in 590 frames: the others go on
      $Late = new Client('tcp://127.0.0.1:8085');
      $Late->preface();
      $form = $Form('sibling', $other);
      $wire = $Open(1, strlen($form)) . $Data(1, substr($form, 0, 500)) . $Open(3, null);
      $flight = "--XB\r\nContent-Disposition: nonsense\r\n\r\n" . str_repeat('x', 65_535 + 512 * 1024 - 500);
      foreach (str_split(substr($flight, 0, 65_535 + 512 * 1024 - 500), 1_000) as $part) {
         $wire .= $Data(3, $part);
      }
      $Late->send($wire . $Data(1, substr($form, 500), true));
      $seen = [];
      while (isSet($seen[1]) === false && ($frame = $Late->frame(3.0)) !== null) {
         if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
            $seen['goaway'] = substr($frame['payload'], 8);
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $seen[$frame['stream']] = (new HPACK)->decode($frame['payload'], PHP_INT_MAX)[0][1] ?? '';
         }
      }
      $Late->close();
      yield new Assertion(
         description: 'A form refused with its whole window in flight takes neither the connection nor the other upload with it',
         fallback: 'It got ' . json_encode($seen)
      )
         ->expect($seen)
         ->to->be([3 => '400', 1 => '200'])
         ->assert();

      // # What HTTP/1.1 refuses is refused here, and the connection lives
      $cut = substr($Form('cut', $other), 0, -8);
      $Client->send(
         $Open(621, null, 'multipart/form-data') . $Data(621, 'x', true)
         . $Open(623, strlen($cut)) . $Data(623, $cut, true)
         . $Open(625, 600 * 1024 * 1024)
         . $Open(627, 10) . $Data(627, "--XB--\r\n", true)
      );
      $answers = $Answers(4);
      foreach ([621, 623, 625] as $stream) {
         $answers[$stream] = substr($answers[$stream] ?? '', 0, 3);
      }
      yield new Assertion(
         description: 'No boundary and a body cut before its end are 400, one past maxFileSize 413, a wrong content-length a stream error',
         fallback: 'They got ' . json_encode($answers)
      )
         ->expect($answers)
         ->to->be([621 => '400', 623 => '400', 625 => '413', 627 => 'RST ' . Errors::Protocol->value])
         ->assert();

      // # Past maxBodySize, a form still goes to the disk; its file goes away with its stream
      $settled = $Temporaries(0);
      $half = substr($Form('half', $big), 0, 90_000);
      $Client->send($Open(1_501, 11 * 1024 * 1024));
      $Feed($Client, 1_501, $half, 10_000);
      $next = 1_503;
      $during = $Temporaries(1);
      $Client->send(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1_501, pack('N', Errors::Cancel->value)));
      $after = $Temporaries(0);
      yield new Assertion(
         description: 'No upload file outlives its request, answered, refused or reset in the middle',
         fallback: 'Files on disk: ' . json_encode([$settled, $during, $after])
      )
         ->expect([$settled, $during, $after])
         ->to->be([0, 1, 0])
         ->assert();

      // # The same when the connection goes away
      $Lost = new Client('tcp://127.0.0.1:8085');
      $Lost->preface();
      $Lost->send($Open(1, null));
      $Feed($Lost, 1, $half, 10_000);
      $during = $Temporaries(1);
      $Lost->close();
      $after = $Temporaries(0);
      yield new Assertion(
         description: 'No upload file outlives a connection lost in the middle',
         fallback: 'Files on disk: ' . json_encode([$during, $after])
      )
         ->expect([$during, $after])
         ->to->be([1, 0])
         ->assert();

      $Client->close();
   })
);
