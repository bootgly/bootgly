<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\HTTP2;


use function assert;
use function hrtime;
use function pack;
use function str_repeat;
use function strlen;
use function substr;
use function unpack;
use Closure;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session\Stream;


return new Test(
   description: 'HTTP/2 Session drains uploads by offset with outputLimit (HCLI-26), early-fails declared content-length (HCLI-27) and bounds 1xx interims (H-HCLI-5)',
   test: function () {
      $settle = static function (Session $Session, null|Settings $Server = null): void {
         $Session->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ($Server ?? new Settings)->pack()));
         $Session->outbox = '';
      };
      $extractData = static function (string $raw): string {
         $out = '';
         $len = strlen($raw);
         $off = 0;
         while ($len - $off >= 9) {
            /** @var array{word:int,flags:int,stream:int} $head */
            $head = unpack('Nword/Cflags/Nstream', $raw, $off);
            $size = $head['word'] >> 8;
            if (($head['word'] & 0xff) === HTTP2::FRAME_DATA) {
               $out .= substr($raw, $off + 9, $size);
            }
            $off += 9 + $size;
         }
         return $out;
      };
      $readOffset = Closure::bind(static fn (Stream $S): int => $S->offset, null, Stream::class);

      // @ HCLI-26 Part A: 4 MiB upload under 16 KiB credits advances offset across passes (never O(N²) substr per credit)
      $Session = new Session;
      $Server = new Settings;
      $Server->window = 16384;
      $settle($Session, $Server);
      $payload = str_repeat('0123456789abcdef', 262_144); // 4 MiB
      $t0 = hrtime(true);
      $id = $Session->open('POST', 'https', 'example.com', '/upload', [], $payload);
      $received = $extractData($Session->outbox);
      $Session->outbox = '';
      $offset1 = $readOffset($Session->Streams[$id]);
      $credit = Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 16384))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $id, pack('N', 16384));
      $Session->feed($credit);
      $received .= $extractData($Session->outbox);
      $Session->outbox = '';
      $offset2 = $readOffset($Session->Streams[$id]);
      $Session->feed($credit);
      $received .= $extractData($Session->outbox);
      $Session->outbox = '';
      $offset3 = $readOffset($Session->Streams[$id]);
      for ($i = 2; $i < 256; $i++) {
         $Session->feed($credit);
         $received .= $extractData($Session->outbox);
         $Session->outbox = '';
      }
      $elapsedMs = (hrtime(true) - $t0) / 1e6;
      yield assert(
         assertion: $received === $payload
            && ($Session->Streams[$id]->remaining ?? -1) === 0
            && $offset1 === 16_384
            && $offset2 === 32_768
            && $offset3 === 49_152
            && $elapsedMs < 300.0,
         description: "HCLI-26: 4 MiB small-credit upload advances offset across passes ({$offset1}->{$offset2}->{$offset3}) in O(N) time ({$elapsedMs}ms)"
      );

      // @ HCLI-26 Part B: outputLimit pauses framing until pump() resumes with lower queued backlog
      $Capped = new Session;
      $Big = new Settings;
      $Big->window = 1_048_576;
      $settle($Capped, $Big);
      $Capped->feed(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 1_048_576)));
      $Capped->outbox = '';
      $Capped->outputLimit = 65_536;
      $id2 = $Capped->open('POST', 'https', 'example.com', '/big', [], str_repeat('z', 262_144));
      $firstSlice = strlen($Capped->outbox);
      $rem1 = $Capped->Streams[$id2]->remaining ?? 0;
      $Capped->outbox = '';
      $Capped->pump(0);
      $secondSlice = strlen($Capped->outbox);
      $rem2 = $Capped->Streams[$id2]->remaining ?? 0;
      yield assert(
         assertion: $firstSlice > 0
            && $firstSlice <= 65_536 + 16_393
            && $rem1 > 0
            && $secondSlice > 0
            && $rem2 < $rem1,
         description: 'HCLI-26: outputLimit bounds outbox growth and pump(0) resumes framing cleanly'
      );

      // @ HCLI-27: early-fail declared content-length past limit on buffered GET; exempt streaming, HEAD, 204, 304
      $Lim = new Session;
      $settle($Lim);
      $Lim->limit = 100;
      $idCl = $Lim->open('GET', 'https', 'example.com', '/cl', []);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $idCl,
         HPACK::encode([[':status', '200'], ['content-length', '500']])
      ));
      $idExact = $Lim->open('GET', 'https', 'example.com', '/exact', []);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $idExact,
         HPACK::encode([[':status', '200']])
      ));
      $Lim->feed(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $idExact, str_repeat('a', 100)));
      // Streaming, HEAD, 204 and 304 are exempt from buffered declared content-length early-fail
      $idStreamCl = $Lim->open('GET', 'https', 'example.com', '/scl', [], streaming: true);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $idStreamCl,
         HPACK::encode([[':status', '200'], ['content-length', '500']])
      ));
      $idHead = $Lim->open('HEAD', 'https', 'example.com', '/head', []);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $idHead,
         HPACK::encode([[':status', '200'], ['content-length', '500']])
      ));
      $id204 = $Lim->open('GET', 'https', 'example.com', '/204', []);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $id204,
         HPACK::encode([[':status', '204'], ['content-length', '500']])
      ));
      $id304 = $Lim->open('GET', 'https', 'example.com', '/304', []);
      $Lim->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $id304,
         HPACK::encode([[':status', '304'], ['content-length', '500']])
      ));
      yield assert(
         assertion: ($Lim->done[$idCl]['status'] ?? null) === 'Response Too Large'
            && ($Lim->done[$idExact]['status'] ?? null) === 'Response Too Large'
            && isSet($Lim->Streams[$idStreamCl])
            && ($Lim->done[$idHead]['code'] ?? 0) === 200
            && ($Lim->done[$id204]['code'] ?? 0) === 204
            && ($Lim->done[$id304]['code'] ?? 0) === 304,
         description: 'HCLI-27: declared content-length fails buffered GET at HEADERS while exempting streaming, HEAD, 204 and 304'
      );

      // @ H-HCLI-5: default interimLimit === 64, 1xx count cap and byte charge
      $IntCount = new Session;
      $defaultInterimLimit = $IntCount->interimLimit;
      $settle($IntCount);
      $IntCount->interimLimit = 8;
      $IntCount->limit = 65_536;
      $idIc = $IntCount->open('GET', 'https', 'example.com', '/ic', []);
      $frame103 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $idIc, HPACK::encode([[':status', '103']]));
      for ($i = 0; $i < 9; $i++) {
         $IntCount->feed($frame103);
      }

      $IntBytes = new Session;
      $settle($IntBytes);
      $IntBytes->interimLimit = 64;
      $IntBytes->limit = 400;
      $idIb = $IntBytes->open('GET', 'https', 'example.com', '/ib', []);
      $big103 = Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $idIb,
         HPACK::encode([[':status', '103'], ['link', str_repeat('a', 150)]])
      );
      for ($i = 0; $i < 5; $i++) {
         $IntBytes->feed($big103);
      }
      yield assert(
         assertion: $defaultInterimLimit === 64
            && ($IntCount->done[$idIc]['status'] ?? null) === 'Invalid Response'
            && ($IntCount->done[$idIc]['error'] ?? null) === Errors::Cancel
            && ($IntBytes->done[$idIb]['status'] ?? null) === 'Response Too Large'
            && $IntCount->error === null
            && $IntBytes->error === null,
         description: 'H-HCLI-5: default interimLimit is 64; 1xx HEADERS enforce count cap and maxResponseBytes charge without killing connection'
      );
   }
);
