<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;


return new Test(
   description: 'It should serialize HTTP/2 frames per RFC 9113 §4.1',
   test: new Assertions(Case: function (): Generator {
      // @ Empty SETTINGS frame: length=0, type=0x4, flags=0, stream=0
      yield new Assertion(
         description: 'Empty SETTINGS frame is 9 bytes: 00 00 00 04 00 00 00 00 00',
      )
         ->expect(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0))
         ->to->be("\x00\x00\x00\x04\x00\x00\x00\x00\x00")
         ->assert();

      // @ SETTINGS ACK: flags=0x01
      yield new Assertion(
         description: 'SETTINGS ACK sets the ACK flag byte',
      )
         ->expect(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0))
         ->to->be("\x00\x00\x00\x04\x01\x00\x00\x00\x00")
         ->assert();

      // @ DATA frame with payload on stream 1: 24-bit length prefix
      yield new Assertion(
         description: 'DATA "Hi" on stream 1: length=2, type=0x0, END_STREAM, id=1',
      )
         ->expect(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'Hi'))
         ->to->be("\x00\x00\x02\x00\x01\x00\x00\x00\x01Hi")
         ->assert();

      // @ PING payload is exactly 8 opaque bytes
      yield new Assertion(
         description: 'PING frame carries its 8-byte payload verbatim',
      )
         ->expect(Frame::pack(HTTP2::FRAME_PING, 0, 0, "\x01\x02\x03\x04\x05\x06\x07\x08"))
         ->to->be("\x00\x00\x08\x06\x00\x00\x00\x00\x00\x01\x02\x03\x04\x05\x06\x07\x08")
         ->assert();

      // @ Large stream id keeps the reserved bit clear (uint31)
      yield new Assertion(
         description: 'Stream id 2147483647 (2^31-1) packs into the last 4 header bytes',
      )
         ->expect(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 2147483647, pack('N', 65535)))
         ->to->be("\x00\x00\x04\x08\x00\x7f\xff\xff\xff\x00\x00\xff\xff")
         ->assert();

      // @ RST_STREAM with error code payload
      yield new Assertion(
         description: 'RST_STREAM(stream 3, CANCEL=0x8): length=4, type=0x3',
      )
         ->expect(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 3, pack('N', 0x8)))
         ->to->be("\x00\x00\x04\x03\x00\x00\x00\x00\x03\x00\x00\x00\x08")
         ->assert();

      // @ 24-bit length field: 16384-byte payload → length bytes 00 40 00
      yield new Assertion(
         description: 'Length 16384 encodes as 0x004000 in the 24-bit prefix',
      )
         ->expect(substr(Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('a', 16384)), 0, 3))
         ->to->be("\x00\x40\x00")
         ->assert();

      // @ H2-1 (BUGS): 24-bit maximum boundary (16,777,215 passes; 16,777,216 throws)
      $maxFrame = Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('x', 16777215));
      yield new Assertion(
         description: 'Length 16777215 (2^24-1) packs cleanly with 0xffffff length prefix',
      )
         ->expect([substr($maxFrame, 0, 3), strlen($maxFrame)])
         ->to->be(["\xff\xff\xff", 16777224])
         ->assert();
      unset($maxFrame);

      $overThrew = false;
      try {
         Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('x', 16777216));
      }
      catch (InvalidArgumentException) {
         $overThrew = true;
      }
      yield new Assertion(
         description: 'Length 16777216 (2^24) throws InvalidArgumentException (RFC 9113 §4.1)',
      )
         ->expect($overThrew)
         ->to->be(true)
         ->assert();

      // @ H2-2 (COMPLIANCE): bit 31 (reserved bit) MUST remain unset on the wire
      yield new Assertion(
         description: 'Stream id 2147483649 (0x80000001) clears bit 31 → 00000001',
      )
         ->expect(bin2hex(substr(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 2147483649, "\x82"), 5, 4)))
         ->to->be('00000001')
         ->assert();

      yield new Assertion(
         description: 'Stream id 4294967295 (0xffffffff) clears bit 31 → 7fffffff',
      )
         ->expect(bin2hex(substr(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 4294967295, "\x82"), 5, 4)))
         ->to->be('7fffffff')
         ->assert();

      // @ L3 (D33): Frame::pack($payload) carries #[SensitiveParameter] and keeps payload secrets out of exception traces
      $PayloadParam = new ReflectionParameter([Frame::class, 'pack'], 'payload');
      $hasSensitive = $PayloadParam->getAttributes(SensitiveParameter::class) !== [];
      $oldIgnore = ini_get('zend.exception_ignore_args');
      $oldMaxLen = ini_get('zend.exception_string_param_max_len');
      ini_set('zend.exception_ignore_args', '0');
      ini_set('zend.exception_string_param_max_len', '1000000');
      $traceRedacted = false;
      try {
         $secretMarker = 'SYNTH-H2-FRAME-PAYLOAD-SECRET';
         $oversize = $secretMarker . str_repeat('x', 16777216 - strlen($secretMarker));
         try {
            Frame::pack(HTTP2::FRAME_DATA, 0, 1, $oversize);
         }
         catch (InvalidArgumentException $E) {
            $traceRedacted = str_contains($E->getTraceAsString(), $secretMarker) === false;
         }
         unset($oversize);
      }
      finally {
         ini_set('zend.exception_ignore_args', (string) $oldIgnore);
         ini_set('zend.exception_string_param_max_len', (string) $oldMaxLen);
      }
      yield new Assertion(
         description: 'L3: Frame::pack($payload) annotates $payload with #[SensitiveParameter] and redacts secrets from traces',
      )
         ->expect([$hasSensitive, $traceRedacted])
         ->to->be([true, true])
         ->assert();
   })
);
