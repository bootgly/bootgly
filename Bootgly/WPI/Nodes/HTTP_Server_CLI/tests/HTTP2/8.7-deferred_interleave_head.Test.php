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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_Testing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * A deferral interleaved with a later stream of its connection: stream 1, a
 * deferred JSON POST with credentials and cookies, parks while stream 3, a
 * synchronous GET of its own, is answered first. When stream 1's work
 * resumes, the live Request its handler captured (`use ($Request)`) reads no
 * body fields, head, URI, credentials or cookies — the deferral exit dropped
 * them — and none of stream 3's values: every stream has a Request of its
 * own. The work's own snapshot still reads stream 1's request. One leg per
 * encoder, armed on another connection first (6.12's route).
 */
return new Test(
   description: 'An HTTP/2 deferral reads no head from its captured live Request, and none of a later stream\'s',
   test: new Assertions(Case: function (): Generator {
      $Connect = static function (): Client {
         $Client = new Client;
         $Client->preface();
         $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
         $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));

         return $Client;
      };
      // ! Read until every stream of `$data` ends: their statuses, bodies and
      //   end order
      $Await = static function (Client $Client, HPACK $HPACK, array $data): array {
         $status = [];
         $ended = [];
         $deadline = microtime(true) + 5.0;
         // @@ Until every stream ends
         while (count($ended) < count($data) && microtime(true) < $deadline) {
            $frame = $Client->frame($deadline - microtime(true));
            if ($frame === null) {
               break;
            }
            if ($frame['type'] === HTTP2::FRAME_HEADERS) {
               foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
                  if ($name === ':status') {
                     $status[$frame['stream']] = $value;
                  }
               }
            }
            else if ($frame['type'] === HTTP2::FRAME_DATA && isSet($data[$frame['stream']])) {
               $data[$frame['stream']] .= $frame['payload'];
            }
            if (isSet($data[$frame['stream']]) && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $ended[] = $frame['stream'];
            }
         }

         return [$status, $data, $ended];
      };
      $body = '{"secret":"s1"}';

      // @@ One leg per encoder (production last to restore the suite's Encoder_)
      foreach (['testing' => Encoder_Testing::class, 'production' => Encoder_::class] as $leg => $class) {
         // @ Arm the Received gate on this leg's encoder
         $Arming = $Connect();
         $HPACK = new HPACK(4096);
         $Arming->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', "/received-arm/{$leg}"],
            [':authority', 'localhost:8085']
         ])));
         [$status, $data] = $Await($Arming, $HPACK, [1 => '']);
         $Arming->close();

         yield new Assertion(
            description: "[{$leg}] The Received gate is armed on {$class}",
         )
            ->expect([$status[1] ?? null, $data[1]])
            ->to->be(['200', "armed:{$class}"])
            ->assert();

         // @ One write: stream 1 (deferred), then stream 3 (synchronous)
         $Client = $Connect();
         $HPACK = new HPACK(4096);
         $Client->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/hygiene/deferred?q=one'],
               [':authority', 'localhost:8085'],
               ['content-type', 'application/json'],
               ['content-length', (string) strlen($body)],
               ['authorization', 'Bearer tok-one'],
               ['cookie', 'c=one'],
               ['x-tag', 'one']
            ]))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $body)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/hygiene/sync?q=three'],
               [':authority', 'localhost:8085'],
               ['authorization', 'Bearer tok-three'],
               ['cookie', 'c=three'],
               ['x-tag', 'three']
            ]))
         );
         [$status, $data, $ended] = $Await($Client, $HPACK, [1 => '', 3 => '']);
         $Client->close();
         $Report = json_decode($data[1], true);

         yield new Assertion(
            description: "[{$leg}] Stream 3 is answered while stream 1 is parked: it ends first, both 200",
         )
            ->expect([$ended, $status[3] ?? null, $status[1] ?? null])
            ->to->be([[3, 1], '200', '200'])
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Stream 3 is a request of its own, answered by the synchronous echo",
         )
            ->expect($data[3])
            ->to->be('method=GET;uri=/hygiene/sync?q=three;protocol=HTTP/2;body=')
            ->assert();

         yield new Assertion(
            description: "[{$leg}] The captured live Request of stream 1 reads no fields, head, URI, credentials or cookies",
         )
            ->expect($Report['live'] ?? $data[1])
            ->to->be([
               'URI' => '',
               'method' => 'POST',
               'stream' => 1,
               'fields' => [],
               'header' => [],
               'authorization' => null,
               'token' => '',
               'cookies' => [],
               'query' => ''
            ])
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Stream 1's deferral reads none of stream 3's values",
         )
            ->expect(str_contains($data[1], 'three'))
            ->to->be(false)
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Stream 1's own snapshot still reads its URI, body fields, header and token",
         )
            ->expect($Report['snapshot'] ?? $data[1])
            ->to->be([
               'URI' => '/hygiene/deferred?q=one',
               'stream' => 1,
               'fields' => ['secret' => 's1'],
               'tag' => 'one',
               'token' => 'tok-one'
            ])
            ->assert();
      }
   })
);
