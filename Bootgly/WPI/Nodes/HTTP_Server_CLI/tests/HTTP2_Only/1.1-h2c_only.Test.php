<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


return new Test(
   description: 'It should serve h2c-only in cleartext and fail any non-HTTP/2 preface with GOAWAY(PROTOCOL_ERROR)',
   test: new Assertions(Case: function (): Generator {
      $errorCode = static function (null|array $frame): null|int {
         $payload = $frame['payload'] ?? '';
         if (strlen($payload) < 8) {
            return null;
         }
         /** @var array{last: int, error: int} $parts */
         $parts = unpack('Nlast/Nerror', $payload);
         return $parts['error'];
      };

      // @ Exact h2spec http2/3.5/2 case: HTTP/1.1 GET on h2c-only port → GOAWAY(PROTOCOL_ERROR)
      $Client = new Client('tcp://127.0.0.1:8109');
      $Client->send("GET / HTTP/1.1\r\nHost: 127.0.0.1:8109\r\n\r\n");
      $goaway = $Client->expect(HTTP2::FRAME_GOAWAY);
      $Client->close();

      yield new Assertion(
         description: 'HTTP/1.1 GET on h2c-only listener draws GOAWAY(PROTOCOL_ERROR)',
      )
         ->expect([$goaway['type'] ?? null, $errorCode($goaway)])
         ->to->be([HTTP2::FRAME_GOAWAY, Errors::Protocol->value])
         ->assert();

      // @ Short (< 24-byte) invalid preface fails fast with GOAWAY(PROTOCOL_ERROR)
      $Client = new Client('tcp://127.0.0.1:8109');
      $Client->send("GET / HTTP/1.0\r\n\r\n");
      $goaway = $Client->expect(HTTP2::FRAME_GOAWAY, 1.0);
      $Client->close();

      yield new Assertion(
         description: 'Short (< 24-byte) HTTP/1.0 request fails fast with GOAWAY(PROTOCOL_ERROR)',
      )
         ->expect([$goaway['type'] ?? null, $errorCode($goaway)])
         ->to->be([HTTP2::FRAME_GOAWAY, Errors::Protocol->value])
         ->assert();

      // @ Request starting with 'P' (POST) is not HTTP/2 preface → GOAWAY(PROTOCOL_ERROR)
      $Client = new Client('tcp://127.0.0.1:8109');
      $Client->send("POST / HTTP/1.1\r\nHost: 127.0.0.1:8109\r\nContent-Length: 0\r\n\r\n");
      $goaway = $Client->expect(HTTP2::FRAME_GOAWAY);
      $Client->close();

      yield new Assertion(
         description: 'HTTP/1.1 POST starting with P draws GOAWAY(PROTOCOL_ERROR)',
      )
         ->expect([$goaway['type'] ?? null, $errorCode($goaway)])
         ->to->be([HTTP2::FRAME_GOAWAY, Errors::Protocol->value])
         ->assert();

      // @ Valid split preface (10 + 14 bytes) still connects and serves HTTP/2
      $Client = new Client('tcp://127.0.0.1:8109');
      $Client->send(substr(HTTP2::PREFACE, 0, 10));
      usleep(40000);
      $Client->send(substr(HTTP2::PREFACE, 10) . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0));
      $settings = $Client->expect(HTTP2::FRAME_SETTINGS);
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/split-only'],
            [':authority', '127.0.0.1:8109'],
         ])
      ));
      $data = $Client->expect(HTTP2::FRAME_DATA);
      $Client->close();

      yield new Assertion(
         description: 'Split valid preface (10 + 14) succeeds and dispatches request over HTTP/2',
      )
         ->expect([
            $settings['type'] ?? null,
            $data['payload'] ?? '',
         ])
         ->to->be([
            HTTP2::FRAME_SETTINGS,
            'method=GET;uri=/split-only;protocol=HTTP/2;body=',
         ])
         ->assert();

      // @ Built-in /health probe works over h2c-only
      $Client = new Client('tcp://127.0.0.1:8109');
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS);
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/health'],
            [':authority', '127.0.0.1:8109'],
         ])
      ));
      $headers = $Client->expect(HTTP2::FRAME_HEADERS);
      $fields = $headers === null ? [] : (new HPACK)->decode($headers['payload'], 16384);
      $status = null;
      foreach ($fields ?? [] as [$name, $value]) {
         if ($name === ':status') {
            $status = $value;
         }
      }
      $Client->close();

      yield new Assertion(
         description: 'Built-in /health responds 200 over h2c-only',
      )
         ->expect($status)
         ->to->be('200')
         ->assert();
   })
);
