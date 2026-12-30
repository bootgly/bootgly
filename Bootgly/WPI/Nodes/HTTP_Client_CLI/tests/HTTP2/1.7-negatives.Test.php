<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;


return new Test(
   description: 'It should reject protocol abuse (PUSH_PROMISE, oversized frames, bad HPACK, dirty ACKs) and cap responses',
   test: new Assertions(Case: function (): Generator {
      // ! Outbox frame parser — the inline unpack idiom, under test control
      $parse = static function (string $raw): array {
         $frames = [];
         $length = strlen($raw);
         $offset = 0;
         while ($length - $offset >= 9) {
            $head = unpack('Nword/Cflags/Nstream', $raw, $offset);
            $size = $head['word'] >> 8;
            $frames[] = [
               'type' => $head['word'] & 0xff,
               'flags' => $head['flags'],
               'stream' => $head['stream'] & 0x7fffffff,
               'payload' => substr($raw, $offset + 9, $size)
            ];
            $offset += 9 + $size;
         }
         return $frames;
      };
      $settle = static function (Session $Session): void {
         $Session->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
         $Session->outbox = '';
      };

      // @ PUSH_PROMISE — we advertise ENABLE_PUSH=0 (RFC 9113 §6.6)
      $Session = new Session;
      $settle($Session);
      $fed = $Session->feed(Frame::pack(
         HTTP2::FRAME_PUSH_PROMISE, HTTP2::FLAG_END_HEADERS, 1,
         pack('N', 2) . HPACK::encode([[':method', 'GET']])
      ));
      yield new Assertion(
         description: 'PUSH_PROMISE → feed() false + Errors::Protocol',
      )
         ->expect([$fed, $Session->error])
         ->to->be([false, Errors::Protocol])
         ->assert();

      // @ A frame header claiming more than our SETTINGS_MAX_FRAME_SIZE
      $Session = new Session;
      $fed = $Session->feed(pack('NcN', (16385 << 8) | HTTP2::FRAME_DATA, 0, 1));
      yield new Assertion(
         description: 'Declared frame length 16385 > 16384 → Errors::FrameSize (no payload needed)',
      )
         ->expect([$fed, $Session->error])
         ->to->be([false, Errors::FrameSize])
         ->assert();

      // @ Garbage HPACK block — compression state is connection state
      $Session = new Session;
      $settle($Session);
      $id = $Session->open('GET', 'https', 'example.com', '/', []);
      $fed = $Session->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $id, "\x80"
      ));
      yield new Assertion(
         description: 'Undecodable HEADERS block → Errors::Compression; the unheaded stream fails retryable',
      )
         ->expect([
            $fed,
            $Session->error,
            $Session->done[$id]['error'] ?? null,
            $Session->done[$id]['retryable'] ?? false
         ])
         ->to->be([false, Errors::Compression, Errors::Compression, true])
         ->assert();

      // @ SETTINGS ACK must be empty (RFC 9113 §6.5)
      $Session = new Session;
      $settle($Session);
      $fed = $Session->feed(Frame::pack(
         HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, str_repeat("\x00", 6)
      ));
      yield new Assertion(
         description: 'SETTINGS ACK with payload → Errors::FrameSize',
      )
         ->expect([$fed, $Session->error])
         ->to->be([false, Errors::FrameSize])
         ->assert();

      // @ PING → PING ACK with the same opaque 8 octets
      $Session = new Session;
      $settle($Session);
      $fed = $Session->feed(Frame::pack(HTTP2::FRAME_PING, 0, 0, 'abcdefgh'));
      $frames = $parse($Session->outbox);
      yield new Assertion(
         description: 'PING is answered with ACK + identical payload',
      )
         ->expect([
            $fed,
            $frames[0]['type'] ?? 0,
            $frames[0]['flags'] ?? 0,
            $frames[0]['payload'] ?? ''
         ])
         ->to->be([true, HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 'abcdefgh'])
         ->assert();

      // @ Per-stream response byte cap: $limit octets of head+body maximum
      $Session = new Session;
      $settle($Session);
      $Session->limit = 5;
      $id = $Session->open('GET', 'https', 'example.com', '/', []);
      $Session->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $id,
         HPACK::encode([[':status', '200']])
      ));
      $Session->outbox = '';
      $fed = $Session->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, 'abcdefgh'));
      $frames = $parse($Session->outbox);
      $reason = unpack('N', $frames[0]['payload'] ?? pack('N', 255));
      yield new Assertion(
         description: '8-byte body over limit=5 → local RST_STREAM(Cancel) + Cancel record, connection alive',
      )
         ->expect([
            $fed,
            $Session->done[$id]['error'] ?? null,
            $Session->done[$id]['retryable'] ?? true,
            $frames[0]['type'] ?? 0,
            $frames[0]['stream'] ?? 0,
            $reason[1],
            $Session->error === null
         ])
         ->to->be([true, Errors::Cancel, false, HTTP2::FRAME_RST_STREAM, $id, Errors::Cancel->value, true])
         ->assert();

      // @ H-HCLI-10: empty CONTINUATION flood (> 64 CONTINUATION frames) → GOAWAY(ENHANCE_YOUR_CALM)
      $Session = new Session;
      $settle($Session);
      $id = $Session->open('GET', 'https', 'example.com', '/', []);
      $Session->outbox = '';
      $flood = Frame::pack(HTTP2::FRAME_HEADERS, 0, $id, "\x88")
         . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, $id, ''), 65);
      $fed = $Session->feed($flood);
      $frames = $parse($Session->outbox);
      $goaway = null;
      foreach ($frames as $fr) {
         if ($fr['type'] === HTTP2::FRAME_GOAWAY && strlen($fr['payload']) >= 8) {
            /** @var array{1: int, 2: int} $ga */
            $ga = unpack('N2', $fr['payload']);
            $goaway = $ga[2];
         }
      }
      yield new Assertion(
         description: 'H-HCLI-10: 1 HEADERS (no END_HEADERS) + 65 empty CONTINUATION → GOAWAY(ENHANCE_YOUR_CALM)',
      )
         ->expect([
            $fed,
            $Session->error,
            $Session->done[$id]['error'] ?? null,
            $Session->done[$id]['status'] ?? null,
            $goaway,
         ])
         ->to->be([
            false,
            Errors::EnhanceYourCalm,
            Errors::EnhanceYourCalm,
            'Too Many Continuation Frames',
            Errors::EnhanceYourCalm->value,
         ])
         ->assert();

      // @ H-HCLI-10 control + F10b: TWO sequential 64-CONTINUATION responses on
      //   the SAME Session succeed (proves `$continuations` resets cleanly on END_HEADERS)
      $Session = new Session;
      $settle($Session);
      $id = $Session->open('GET', 'https', 'example.com', '/', []);
      $Session->outbox = '';
      $okCont = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, $id, "\x88")
         . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, $id, ''), 63)
         . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, $id, '');
      $fedOk = $Session->feed($okCont);
      $id2 = $Session->open('GET', 'https', 'example.com', '/second', []);
      $Session->outbox = '';
      $okCont2 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, $id2, "\x88")
         . str_repeat(Frame::pack(HTTP2::FRAME_CONTINUATION, 0, $id2, ''), 63)
         . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, $id2, '');
      $fedOk2 = $Session->feed($okCont2);
      yield new Assertion(
         description: 'H-HCLI-10 boundary: two sequential 64-CONTINUATION responses on the same Session both succeed (200)',
      )
         ->expect([
            $fedOk,
            $Session->done[$id]['code'] ?? 0,
            $fedOk2,
            $Session->error,
            $Session->done[$id2]['code'] ?? 0,
         ])
         ->to->be([true, 200, true, null, 200])
         ->assert();

      // @ H2-2 (COMPLIANCE §5.1.1): 31-bit stream ID exhaustion refuses allocation past 2^31-1
      $Session = new Session;
      $settle($Session);
      (new ReflectionProperty(Session::class, 'next'))->setValue($Session, 0x7fffffff);
      $Session->outbox = '';
      $lastId = $Session->open('GET', 'https', 'example.com', '/last', []);
      $lastFrames = $parse($Session->outbox);
      $wireStreamField = bin2hex(substr($Session->outbox, 5, 4));
      $Session->outbox = '';
      $capAfter = $Session->capacity;
      $exhaustedId = $Session->open('GET', 'https', 'example.com', '/over', []);
      yield new Assertion(
         description: 'H2-2 §5.1.1: stream 0x7fffffff succeeds with R=0 (7fffffff); next open() returns 0 with capacity 0',
      )
         ->expect([
            $lastId,
            $wireStreamField,
            count($lastFrames) >= 1,
            $capAfter,
            $exhaustedId,
            $Session->outbox,
         ])
         ->to->be([
            0x7fffffff,
            '7fffffff',
            true,
            0,
            0,
            '',
         ])
         ->assert();

      // @ H2-1 (COMPLIANCE): over-cap response headers reset ONLY the offending stream while
      //   keeping HPACK dynamic table synchronized and healthy sibling streams alive
      $Session = new Session;
      $settle($Session);
      $s1 = $Session->open('GET', 'https', 'example.com', '/healthy', []);
      $s3 = $Session->open('GET', 'https', 'example.com', '/oversized', []);
      $Session->outbox = '';
      // ! Stream 3 carries `:status 200`, a 17 KiB header that crosses self::$list
      //   (16384), and an incrementally-indexed custom header `x-sync: ok` STRICTLY
      //   AFTER the overflow (proving HPACK continues decoding to keep dynamic index 62
      //   synchronized with the peer, F1). Split across HEADERS + CONTINUATION so both
      //   frames fit MAX_FRAME_SIZE (16384).
      $bigVal = str_repeat('h', 17_000);
      $overBlock = "\x88"
         . HPACK::encode([['x-huge', $bigVal]])
         . "\x40\x06x-sync\x02ok";
      $part1 = substr($overBlock, 0, 10_000);
      $part2 = substr($overBlock, 10_000);
      $fedOver = $Session->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, $s3, $part1)
         . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, $s3, $part2)
      );
      $overOut = $parse($Session->outbox);
      $rstCode = null;
      $rstStream = null;
      foreach ($overOut as $fr) {
         if ($fr['type'] === HTTP2::FRAME_RST_STREAM && strlen($fr['payload']) >= 4) {
            /** @var array{1: int} $rc */
            $rc = unpack('N', $fr['payload']);
            $rstCode = $rc[1];
            $rstStream = $fr['stream'];
         }
      }
      // ! Stream 1 now references dynamic index 62 (`\xbe` → `x-sync: ok`) inserted by stream 3!
      $fedSib = $Session->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $s1, "\x88\xbe")
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $s1, 'sibling-ok')
      );
      yield new Assertion(
         description: 'H2-1 COMPLIANCE: over-cap headers reset only stream 3 (Cancel / Response Headers Too Large) while dynamic table stays synced and sibling stream 1 completes 200',
      )
         ->expect([
            $fedOver,
            $Session->error,
            $rstStream,
            $rstCode,
            $Session->done[$s3]['error'] ?? null,
            $Session->done[$s3]['status'] ?? null,
            $fedSib,
            $Session->done[$s1]['code'] ?? 0,
            str_contains($Session->done[$s1]['headerRaw'] ?? '', "x-sync: ok\r\n"),
            $Session->done[$s1]['body'] ?? '',
         ])
         ->to->be([
            true,
            null,
            $s3,
            Errors::Cancel->value,
            Errors::Cancel,
            'Response Headers Too Large',
            true,
            200,
            true,
            'sibling-ok',
         ])
         ->assert();
   })
);
