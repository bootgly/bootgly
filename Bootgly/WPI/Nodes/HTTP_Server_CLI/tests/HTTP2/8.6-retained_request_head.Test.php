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
 * An answered HTTP/2 stream keeps no head: a Request kept past its stream —
 * by a handler that stores it, or by a `Received` listener whose refusal
 * answers the stream — reads no Authorization, cookies, field map, URI,
 * query, token, username, identity or claims once the stream is answered,
 * while its connection is still open, though it held all of them while it
 * ran. Behind a multiplexing proxy the streams of one connection belong to
 * different end users, and the worker keeps the last one (`WPI->Request`)
 * until its next dispatch.
 *
 * Both synchronous exits that run on HTTP/2 drop the head — the encoded
 * response and the Received refusal — on each encoder: every leg arms the
 * Received gate on the encoder it names (6.12's route). The route-cache
 * replay never runs on HTTP/2 (`replay()` and `stash()` take HTTP/1.1 only).
 */
return new Test(
   description: 'An answered HTTP/2 stream keeps no head: a Request kept past it reads no credentials, cookies or URI',
   test: new Assertions(Case: function (): Generator {
      // ! One request on its own stream of a connection: its `:status` and
      //   the body, decoded from JSON when it is JSON
      $Exchange = static function (Client $Client, HPACK $HPACK, int $stream, string $path, array $fields = []): array {
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', $path],
               [':authority', 'localhost:8085'],
               ...$fields
            ])
         ));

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
                  if ($frame['stream'] === $stream && $name === ':status') {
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
      $Connect = static function (): Client {
         $Client = new Client;
         $Client->preface();
         $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
         $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));

         return $Client;
      };
      // ! What a kept Request reads once its head is dropped: `raw` keeps the
      //   method and the protocol only (no URI, no field line, no body)
      $empty = [
         'authorization' => null,
         'raw' => "GET  HTTP/2\r\n\r\n",
         'fields' => [],
         'cookies' => [],
         'URI' => '',
         'query' => '',
         'token' => '',
         'username' => '',
         'password' => '',
         'identity' => null,
         'claims' => []
      ];
      $basic = base64_encode('alice:secret');

      // @@ One leg per encoder (production last to restore the suite's Encoder_)
      foreach (['testing' => Encoder_Testing::class, 'production' => Encoder_::class] as $leg => $class) {
         $Client = $Connect();
         $HPACK = new HPACK(4096);

         // @ Arm the Received gate on this leg's encoder
         [$status, $armed] = $Exchange($Client, $HPACK, 1, "/received-arm/{$leg}");

         yield new Assertion(
            description: "[{$leg}] Stream 1 arms the Received gate on {$class}",
         )
            ->expect([$status, $armed])
            ->to->be(['200', "armed:{$class}"])
            ->assert();

         // @ Kept by its handler — Basic credentials, two cookies, a query
         [$status, $Read] = $Exchange($Client, $HPACK, 3, '/hygiene/retain/basic?q=basic&n=1', [
            ['authorization', "Basic {$basic}"],
            ['cookie', 'sid=basic'],
            ['cookie', 'theme=dark'],
            ['x-secret', 'basic']
         ]);

         yield new Assertion(
            description: "[{$leg}] Stream 3 (Basic) → its handler read the username, cookies and query, then kept the Request",
         )
            ->expect([$status, $Read])
            ->to->be(['200', [
               'username' => 'alice',
               'token' => '',
               'cookies' => [['sid' => 'basic'], ['theme' => 'dark']],
               'query' => 'q=basic&n=1'
            ]])
            ->assert();

         // @ Kept by its handler — a Bearer token
         [$status, $Read] = $Exchange($Client, $HPACK, 5, '/hygiene/retain/bearer?q=bearer', [
            ['authorization', 'Bearer tok-retained'],
            ['cookie', 'sid=bearer']
         ]);

         yield new Assertion(
            description: "[{$leg}] Stream 5 (Bearer) → its handler read the token, cookie and query, then kept the Request",
         )
            ->expect([$status, $Read])
            ->to->be(['200', [
               'username' => '',
               'token' => 'tok-retained',
               'cookies' => [['sid' => 'bearer']],
               'query' => 'q=bearer'
            ]])
            ->assert();

         // @ Kept by the Received listener that refuses its stream
         [$status] = $Exchange($Client, $HPACK, 7, '/hygiene/refused?q=refused', [
            ['authorization', 'Bearer tok-refused'],
            ['cookie', 'sid=refused']
         ]);

         yield new Assertion(
            description: "[{$leg}] Stream 7 → the Received listener kept its Request and refused it (500)",
         )
            ->expect($status)
            ->to->be('500')
            ->assert();

         // @ Another connection reads what every kept Request reads now —
         //   while the connection that sent them is still open, so a head
         //   dropped only when its connection closes reads as kept
         $Other = $Connect();
         [$status, $Report] = $Exchange($Other, new HPACK(4096), 1, '/hygiene/report');
         $Other->close();
         $Client->close();

         yield new Assertion(
            description: "[{$leg}] The report lists the three kept Requests",
         )
            ->expect([$status, is_array($Report) ? array_keys($Report) : $Report])
            ->to->be(['200', ['basic', 'bearer', 'refused']])
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Encoded response exit: the kept Basic Request reads no head, credentials or cookies",
         )
            ->expect($Report['basic'] ?? null)
            ->to->be($empty)
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Encoded response exit: the kept Bearer Request reads no head, token or cookies",
         )
            ->expect($Report['bearer'] ?? null)
            ->to->be($empty)
            ->assert();

         yield new Assertion(
            description: "[{$leg}] Received refusal exit: the refused Request reads no head, token or cookies",
         )
            ->expect($Report['refused'] ?? null)
            ->to->be($empty)
            ->assert();
      }
   })
);
