<?php


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


return new Test(
   description: 'It should reject prior-knowledge HTTP/2 preface over TLS when ALPN did not negotiate h2 (DEC-4)',
   test: new Assertions(Case: function (): Generator {
      $ReadRaw = static function (Client $Client): string {
         $deadline = microtime(true) + 2.0;
         $raw = '';
         while (microtime(true) < $deadline) {
            $chunk = @fread($Client->Socket, 65536);
            if ($chunk !== false && $chunk !== '') {
               $raw .= $chunk;
               if (str_contains($raw, "\r\n\r\n")) {
                  break;
               }
            }
            if (@feof($Client->Socket)) {
               break;
            }
            usleep(10000);
         }
         return $raw;
      };

      // @ ALPN negotiates http/1.1 → preface must fall through to HTTP/1.1 (505), never h2 SETTINGS
      $Client = new Client('ssl://127.0.0.1:8086', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'http/1.1',
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $alpn = $meta['crypto']['alpn_protocol'] ?? '';
      $Client->preface();
      $response = $ReadRaw($Client);
      $Client->close();

      yield new Assertion(
         description: 'TLS with ALPN http/1.1 rejects HTTP/2 preface as HTTP/1.1 505',
      )
         ->expect([
            $alpn,
            str_starts_with($response, 'HTTP/1.1 505'),
         ])
         ->to->be([
            'http/1.1',
            true,
         ])
         ->assert();

      // @ No ALPN offered → preface must also fall through to HTTP/1.1 (505)
      $Client = new Client('ssl://127.0.0.1:8086', [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
         ],
      ]);
      $meta = stream_get_meta_data($Client->Socket);
      $noAlpn = $meta['crypto']['alpn_protocol'] ?? '';
      $Client->send(HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, ''));
      $response = $ReadRaw($Client);
      $Client->close();

      yield new Assertion(
         description: 'TLS without ALPN rejects HTTP/2 preface as HTTP/1.1 505',
      )
         ->expect([
            $noAlpn,
            str_starts_with($response, 'HTTP/1.1 505'),
         ])
         ->to->be([
            '',
            true,
         ])
         ->assert();
   })
);
