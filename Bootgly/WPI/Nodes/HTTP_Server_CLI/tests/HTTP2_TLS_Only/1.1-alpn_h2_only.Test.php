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
   description: 'It should advertise only h2 via ALPN and answer non-h2 TLS requests with GOAWAY(PROTOCOL_ERROR)',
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

      // @ Client offering h2,http/1.1 negotiates h2 and serves request over https
      $Client = new Client('ssl://127.0.0.1:8110', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'h2,http/1.1',
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $Client->preface();
      $settings = $Client->expect(HTTP2::FRAME_SETTINGS);
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/tls-only'],
            [':authority', 'localhost:8110'],
         ])
      ));
      $data = $Client->expect(HTTP2::FRAME_DATA);
      $Client->close();

      yield new Assertion(
         description: 'TLS HTTP/2-only negotiates h2 and dispatches request',
      )
         ->expect([
            $meta['crypto']['alpn_protocol'] ?? '',
            $settings['type'] ?? null,
            $data['payload'] ?? '',
         ])
         ->to->be([
            'h2',
            HTTP2::FRAME_SETTINGS,
            'method=GET;uri=/tls-only;protocol=HTTP/2;scheme=https',
         ])
         ->assert();

      // @ Client offering only http/1.1 does NOT get http/1.1 ALPN and HTTP/1.1 request draws GOAWAY(PROTOCOL_ERROR)
      $Client = new Client('ssl://127.0.0.1:8110', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'http/1.1',
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $Client->send("GET / HTTP/1.1\r\nHost: localhost:8110\r\n\r\n");
      $goaway = $Client->expect(HTTP2::FRAME_GOAWAY);
      $Client->close();

      yield new Assertion(
         description: 'Client offering only http/1.1 gets no http/1.1 ALPN and HTTP/1.1 bytes draw GOAWAY(PROTOCOL_ERROR)',
      )
         ->expect([
            $meta['crypto']['alpn_protocol'] ?? '',
            $goaway['type'] ?? null,
            $errorCode($goaway),
         ])
         ->to->be([
            '',
            HTTP2::FRAME_GOAWAY,
            Errors::Protocol->value,
         ])
         ->assert();

      // @ Client offering only http/1.1 cannot escalate via cleartext prior-knowledge preface over TLS
      $Client = new Client('ssl://127.0.0.1:8110', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'http/1.1',
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $Client->preface();
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/tls-prior-knowledge'],
            [':authority', 'localhost:8110'],
         ])
      ));
      $frame = $Client->expect(HTTP2::FRAME_GOAWAY);
      $Client->close();

      yield new Assertion(
         description: 'Client offering http/1.1 cannot use HTTP/2 prior knowledge over TLS in HTTP2-only mode',
      )
         ->expect([
            $meta['crypto']['alpn_protocol'] ?? '',
            $frame['type'] ?? null,
            $errorCode($frame),
         ])
         ->to->be([
            '',
            HTTP2::FRAME_GOAWAY,
            Errors::Protocol->value,
         ])
         ->assert();

      // @ Client omitting ALPN cannot use HTTP/2 prior knowledge over TLS either
      $Client = new Client('ssl://127.0.0.1:8110', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $Client->preface();
      $Client->send(Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         1,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', '/tls-no-alpn'],
            [':authority', 'localhost:8110'],
         ])
      ));
      $frame = $Client->expect(HTTP2::FRAME_GOAWAY);
      $Client->close();

      yield new Assertion(
         description: 'Client without ALPN receives GOAWAY(PROTOCOL_ERROR) on prior knowledge over TLS in HTTP2-only mode',
      )
         ->expect([
            $meta['crypto']['alpn_protocol'] ?? '',
            $frame['type'] ?? null,
            $errorCode($frame),
         ])
         ->to->be([
            '',
            HTTP2::FRAME_GOAWAY,
            Errors::Protocol->value,
         ])
         ->assert();
   })
);
