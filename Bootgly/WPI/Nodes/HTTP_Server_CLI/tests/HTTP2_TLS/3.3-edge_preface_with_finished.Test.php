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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;
use Io\Poll\Context;


/**
 * Edge-triggered TLS 1.3 Finished + HTTP/2 preface + HEADERS in one flight
 * (`OL-POLL-1` Phase 2):
 *
 * Immediately after client TLS 1.3 handshake completes (the same flight as
 * client Finished), the client writes the HTTP/2 connection preface, empty
 * SETTINGS, and stream #1 HEADERS (`GET /edge-state`), then sends NOTHING
 * else. Under ET `Poll`, `Packages::reading()` finishes the server handshake
 * without reading app data; harvest rearm ensures the kernel-visible TLS
 * record is read on the next pass, returning `:status 200` and reporting
 * `scanning: false` on the worker's `Poll` loop.
 */
return new Test(
   description: 'It should answer h2 preface + HEADERS sent in the TLS 1.3 Finished flight with scanning=false on Poll',
   test: new Assertions(Case: function (): Generator {
      // ? BOOTGLY_REQUIRE_IO_POLL=1 must never fall back to Select silently
      //   (the server picks `Poll` exactly when this PHP has `Io\Poll`)
      if (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         yield new Assertion(
            description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it',
            fallback: 'BOOTGLY_REQUIRE_IO_POLL=1 asks for Io\\Poll (PHP 8.6+), but this PHP has none: the server runs Select',
         )
            ->expect(false)
            ->to->be(true)
            ->assert();

         return;
      }

      $context = [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'h2,http/1.1',
            'crypto_method' => defined('STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT')
               ? STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT
               : STREAM_CRYPTO_METHOD_TLS_CLIENT,
         ],
      ];

      $Client = new Client('ssl://127.0.0.1:8086', $context);
      $meta = stream_get_meta_data($Client->Socket);
      $alpn = $meta['crypto']['alpn_protocol'] ?? null;

      // @ Send preface + SETTINGS + stream #1 HEADERS immediately after client Finished, then silence
      $burst = HTTP2::PREFACE
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
         . Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', 'https'],
               [':path', '/edge-state'],
               [':authority', 'localhost:8086'],
            ])
         );
      $offset = 0;
      $len = strlen($burst);
      $deadline = microtime(true) + 2.0;
      while ($offset < $len && microtime(true) < $deadline) {
         $n = @fwrite($Client->Socket, substr($burst, $offset));
         if ($n === false) {
            break;
         }
         if ($n > 0) {
            $offset += $n;
            continue;
         }
         usleep(1_000);
      }

      // @ Collect stream #1 response frames (HEADERS + DATA with END_STREAM) without sending any more bytes
      $status = null;
      $body = '';
      $endStream = false;
      $readDeadline = microtime(true) + 3.0;
      while ($endStream === false && microtime(true) < $readDeadline) {
         $frame = $Client->frame(max(0.05, $readDeadline - microtime(true)));
         if ($frame === null) {
            break;
         }
         if ($frame['stream'] !== 1) {
            continue;
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $fields = (new HPACK)->decode($frame['payload'], PHP_INT_MAX);
            if (is_array($fields)) {
               foreach ($fields as [$name, $value]) {
                  if ($name === ':status') {
                     $status = $value;
                  }
               }
            }
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $endStream = true;
            }
         }
         else if ($frame['type'] === HTTP2::FRAME_DATA) {
            $body .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $endStream = true;
            }
         }
      }
      $Client->close();

      $state = json_decode($body, true);
      // ! The worker runs `Poll` exactly when this PHP has `Io\Poll`: a server that fell
      //   back to `Select` (`poll: false`) proves nothing about the edge-triggered path
      $poll = is_array($state) ? ($state['poll'] ?? null) : null;
      // ? Only an edge-triggered (Epoll) loop must stay scan-free; kqueue keeps level lists
      $scanning = is_array($state)
         ? (($state['edge'] ?? true) === true ? ($state['scanning'] ?? null) : false)
         : null;

      yield new Assertion(
         description: 'TLS 1.3 ALPN h2 preface + HEADERS in Finished flight answered 200 on the expected loop (Poll where Io\\Poll exists) with scanning=false',
      )
         ->expect([$alpn, $status, $endStream, $poll, $scanning])
         ->to->be(['h2', '200', true, class_exists(Context::class), false])
         ->assert();
   })
);
