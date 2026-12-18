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

require_once __DIR__ . '/Client.php';


/**
 * Edge-triggered HTTP/2 DATA upload burst > 64 KiB (`OL-POLL-1` Phase 2):
 *
 * (a) Stream #1 sends HEADERS (padded with custom headers so the single burst
 *     exceeds `Packages::READ` = 65,536 bytes on the wire) + 65,535 bytes of
 *     DATA across 5 frames in ONE write burst followed by client silence →
 *     the server drains past 64 KiB via ET harvest rearm and echoes the whole
 *     65,535-byte body intact;
 * (b) Stream #3 uploads 128 KiB (131,072 bytes) across two 64 KiB bursts
 *     honoring server WINDOW_UPDATEs → echoed whole and intact.
 */
return new Test(
   description: 'It should receive HTTP/2 DATA upload bursts > 64 KiB intact without stalling under edge-triggered Poll',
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

      $writeAll = static function (Client $Client, string $raw): bool {
         $offset = 0;
         $total = strlen($raw);
         $deadline = microtime(true) + 3.0;
         while ($offset < $total && microtime(true) < $deadline) {
            $n = @fwrite($Client->Socket, substr($raw, $offset));
            if ($n === false) {
               return false;
            }
            if ($n > 0) {
               $offset += $n;
               continue;
            }
            usleep(1_000);
         }

         return $offset === $total;
      };

      $Client = new Client('tcp://127.0.0.1:8085');
      // ! Raise client stream initial window & connection window so the echoed >64 KiB responses arrive freely
      $Client->preface(pack('nN', HTTP2::SETTINGS_INITIAL_WINDOW_SIZE, 512 * 1024));
      // @ Acknowledge server SETTINGS
      $serverSettings = $Client->frame(2.0);
      if ($serverSettings !== null && $serverSettings['type'] === HTTP2::FRAME_SETTINGS && ($serverSettings['flags'] & HTTP2::FLAG_ACK) === 0) {
         $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));
      }
      $Client->send(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 512 * 1024)));

      // # (a) Single burst > 65,536 wire bytes (HEADERS + 65,535 DATA bytes) then silence
      $payload1 = '';
      for ($offset = 0; $offset < 65_535; $offset += 8) {
         $payload1 .= sprintf('%08x', $offset);
      }
      $payload1 = substr($payload1, 0, 65_535);
      $headers1 = Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS,
         1,
         HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/edge-upload-1'],
            [':authority', 'localhost:8085'],
            ['content-length', '65535'],
            ['x-wire-pad', str_repeat('w', 512)],
         ])
      );
      $burst1 = $headers1;
      for ($pos = 0; $pos < 65_535; $pos += 16_000) {
         $chunk = substr($payload1, $pos, 16_000);
         $last = ($pos + strlen($chunk)) >= 65_535;
         $burst1 .= Frame::pack(
            HTTP2::FRAME_DATA,
            $last ? HTTP2::FLAG_END_STREAM : 0,
            1,
            $chunk
         );
      }
      $sent1 = $writeAll($Client, $burst1);

      $status1 = null;
      $body1 = '';
      $done1 = false;
      $deadline1 = microtime(true) + 3.0;
      while ($done1 === false && microtime(true) < $deadline1) {
         $frame = $Client->frame(max(0.05, $deadline1 - microtime(true)));
         if ($frame === null) {
            break;
         }
         if ($frame['stream'] !== 1) {
            continue;
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $fields = (new HPACK)->decode($frame['payload'], PHP_INT_MAX);
            if (is_array($fields)) {
               foreach ($fields as [$k, $v]) {
                  if ($k === ':status') {
                     $status1 = $v;
                  }
               }
            }
         }
         else if ($frame['type'] === HTTP2::FRAME_DATA) {
            $body1 .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $done1 = true;
            }
         }
      }
      $expected1 = "method=POST;uri=/edge-upload-1;protocol=HTTP/2;body={$payload1}";

      yield new Assertion(
         description: '(a) Single >64 KiB h2 DATA burst (65,535 payload + headers > 66 KiB wire) echoed intact',
      )
         ->expect([strlen($burst1) > 65_536, $sent1, $status1, $done1, hash('sha256', $body1) === hash('sha256', $expected1)])
         ->to->be([true, true, '200', true, true])
         ->assert();

      // # (b) 128 KiB upload across two 64 KiB bursts (exercising WINDOW_UPDATE + ET rearm)
      $payload2 = str_repeat('0123456789abcdef', 131_072 / 16);
      $headers3 = Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS,
         3,
         HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/edge-upload-2'],
            [':authority', 'localhost:8085'],
            ['content-length', '131072'],
         ])
      );
      $firstHalf = $headers3;
      for ($i = 0; $i < 4; $i++) {
         $firstHalf .= Frame::pack(HTTP2::FRAME_DATA, 0, 3, substr($payload2, $i * 16_384, 16_384));
      }
      $sent2a = $writeAll($Client, $firstHalf);

      // @ Wait for server WINDOW_UPDATE replenishment on stream 3 / connection 0
      $streamCredit = 0;
      $wuDeadline = microtime(true) + 2.0;
      while ($streamCredit < 65_536 && microtime(true) < $wuDeadline) {
         $frame = $Client->frame(max(0.05, $wuDeadline - microtime(true)));
         if ($frame === null) {
            break;
         }
         if ($frame['type'] === HTTP2::FRAME_WINDOW_UPDATE && $frame['stream'] === 3 && strlen($frame['payload']) === 4) {
            $inc = unpack('N', $frame['payload']);
            $streamCredit += is_array($inc) ? (int) $inc[1] : 0;
         }
      }

      $secondHalf = '';
      for ($i = 4; $i < 8; $i++) {
         $secondHalf .= Frame::pack(
            HTTP2::FRAME_DATA,
            $i === 7 ? HTTP2::FLAG_END_STREAM : 0,
            3,
            substr($payload2, $i * 16_384, 16_384)
         );
      }
      $sent2b = $writeAll($Client, $secondHalf);

      $status3 = null;
      $body3 = '';
      $done3 = false;
      $deadline3 = microtime(true) + 3.0;
      while ($done3 === false && microtime(true) < $deadline3) {
         $frame = $Client->frame(max(0.05, $deadline3 - microtime(true)));
         if ($frame === null) {
            break;
         }
         if ($frame['stream'] !== 3) {
            continue;
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $fields = (new HPACK)->decode($frame['payload'], PHP_INT_MAX);
            if (is_array($fields)) {
               foreach ($fields as [$k, $v]) {
                  if ($k === ':status') {
                     $status3 = $v;
                  }
               }
            }
         }
         else if ($frame['type'] === HTTP2::FRAME_DATA) {
            $body3 .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $done3 = true;
            }
         }
      }
      $Client->close();
      $expected3 = "method=POST;uri=/edge-upload-2;protocol=HTTP/2;body={$payload2}";

      yield new Assertion(
         description: '(b) 128 KiB h2 DATA upload across two >64 KiB bursts echoed intact',
      )
         ->expect([$sent2a, $sent2b, $status3, $done3, hash('sha256', $body3) === hash('sha256', $expected3)])
         ->to->be([true, true, '200', true, true])
         ->assert();
   })
);
