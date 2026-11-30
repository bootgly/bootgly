<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * Over HTTP/2 (TLS-ALPN `h2`) the endpoint answers like over HTTP/1.1: the
 * scrape with the token gets the Prometheus text, one without it a `404`.
 */
return new Test(
   description: 'Metrics: an h2 scrape is served before the pipeline, refused without the token',
   test: function () {
      $E2E = $GLOBALS['BOOTGLY_METRICS_E2E'];
      $port = $E2E['port'];
      $Context = ['ssl' => [
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
         'alpn_protocols' => 'h2',
      ]];
      $Scrape = static function (array $fields) use ($port, $Context): array {
         $Client = new Client("ssl://127.0.0.1:{$port}", $Context);
         $Client->preface();
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'https'],
               [':path', '/metrics'],
               [':authority', "localhost:{$port}"],
               ...$fields,
            ])
         ));
         $Headers = $Client->expect(HTTP2::FRAME_HEADERS, 5.0);
         $Fields = $Headers === null ? null : new HPACK()->decode($Headers['payload'], 65536);
         $status = 0;
         foreach ($Fields ?? [] as [$name, $value]) {
            if ($name === ':status') {
               $status = (int) $value;
            }
         }
         $body = '';
         $ended = $Headers !== null && ($Headers['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
         while ($ended === false) {
            $Data = $Client->expect(HTTP2::FRAME_DATA, 5.0);
            if ($Data === null) {
               break;
            }
            $body .= $Data['payload'];
            $ended = ($Data['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
         }
         $Client->close();

         return [$status, $body];
      };

      [$status, $body] = $Scrape([['authorization', "Bearer {$E2E['token']}"]]);
      yield assert(
         assertion: $status === 200 && str_contains($body, '# TYPE http_requests_total counter'),
         description: "h2 GET /metrics with the token: 200 and the Prometheus text — got {$status}"
      );

      [$status, $body] = $Scrape([]);
      yield assert(
         assertion: $status === 404 && $body === '',
         description: "h2 GET /metrics without the token: 404, empty — got {$status}"
      );
   }
);
