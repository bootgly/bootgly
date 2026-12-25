<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\Atomic;


use function assert;
use function dechex;
use function ob_get_clean;
use function ob_start;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr;
use function var_dump;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Stream as RequestStream;


return new Test(
   description: 'Decoder_Chunked screens chunk extensions (H-HCLI-2), emits mid-chunk streaming slices, validates/caps trailers and Response redacts/resets them',
   test: function () {
      // @ H-HCLI-2: malformed chunk extensions rejected
      $badExtensions = [
         "1;a=\x00b\r\nx\r\n0\r\n\r\n",
         "1;a=\x0bb\r\nx\r\n0\r\n\r\n",
         "1;a=\x7fb\r\nx\r\n0\r\n\r\n",
         "1;foo=\"unterminated\r\nx\r\n0\r\n\r\n",
         "1;foo \r\nx\r\n0\r\n\r\n",
         "1;=bar\r\nx\r\n0\r\n\r\n",
         "1;a=1;b=\r\nx\r\n0\r\n\r\n",
         "1;a=\"\x00\"\r\nx\r\n0\r\n\r\n",
      ];
      $allRejected = true;
      foreach ($badExtensions as $wire) {
         $Decoder = new Decoder_Chunked;
         $Decoder->init();
         $res = $Decoder->decode($wire, strlen($wire), 'GET');
         if ($res === null || ($res['failed'] ?? false) !== true || ($res['status'] ?? '') !== 'Invalid Chunked Encoding') {
            $allRejected = false;
         }
      }
      // Also verify Decoder_Chunked::drain() rejects BOTH syntax-invalid and quoted-CTL chunk extensions while accepting valid ones
      $DrainBadSyntax = new Decoder_Chunked;
      $DrainBadSyntax->init();
      $DrainBadSyntax->feed("5;=bar\r\nhello");
      $DrainBadCtl = new Decoder_Chunked;
      $DrainBadCtl->init();
      $DrainBadCtl->feed("5;a=\"\x00\"\r\nhello");
      $DrainGood = new Decoder_Chunked;
      $DrainGood->init();
      $DrainGood->feed("5;a=1\r\nhello");
      if (
         $DrainBadSyntax->drain()['body'] !== ''
         || $DrainBadCtl->drain()['body'] !== ''
         || $DrainGood->drain()['body'] !== 'hello'
      ) {
         $allRejected = false;
      }

      // @ Valid RFC 9112 §7.1.1 chunk extensions accepted
      $Good = new Decoder_Chunked;
      $Good->init();
      $goodWire = "5 ;ext1=val;ext2=\"q\\\"u\"\r\nhello\r\n0\r\n\r\n";
      $goodRes = $Good->decode($goodWire, strlen($goodWire), 'GET');
      yield assert(
         assertion: $allRejected && ($goodRes['body'] ?? null) === 'hello',
         description: 'H-HCLI-2: invalid chunk extensions fail with Invalid Chunked Encoding while valid ones pass'
      );

      // @ Streaming incremental decode: 1 MiB single chunk fed in 8 KiB slices emits immediately
      $payload = str_repeat('M', 1_048_576);
      $wire = dechex(1_048_576) . "\r\n{$payload}\r\n0\r\nX-Checksum: sha256=abc\r\nX-Tag: a\r\nX-Tag: b\r\n\r\n";
      $Stream = new Decoder_Chunked(maxSize: 65_536, streaming: true, headBytes: 128);
      $Stream->init();
      $assembled = '';
      $slices = 0;
      $final = null;
      for ($off = 0, $len = strlen($wire); $off < $len; $off += 8192) {
         $part = substr($wire, $off, 8192);
         $final = $Stream->decode($part, strlen($part), 'GET');
         $emitted = $Stream->pull();
         if ($emitted !== '') {
            $assembled .= $emitted;
            $slices++;
         }
      }
      yield assert(
         assertion: $final !== null
            && ($final['complete'] ?? false) === true
            && $slices >= 100
            && $assembled === $payload
            && $Stream->trailerBytes > 0
            && ($final['trailers'] ?? []) === ['x-checksum' => 'sha256=abc', 'x-tag' => ['a', 'b']],
         description: 'Streaming Decoder_Chunked emits 1 MiB single chunk incrementally past 64 KiB cap and returns validated trailers'
      );

      // @ Split trailer ending on trailing CR across two decode() calls succeeds
      $Split = new Decoder_Chunked(maxSize: 4096, streaming: true);
      $Split->init();
      $p1 = "1\r\nx\r\n0\r\nX-A: 1\r";
      $p2 = "\n\r\n";
      $r1 = $Split->decode($p1, strlen($p1), 'GET');
      $r2 = $Split->decode($p2, strlen($p2), 'GET');
      yield assert(
         assertion: $r1 === null
            && $r2 !== null
            && ($r2['complete'] ?? false) === true
            && ($r2['trailers'] ?? []) === ['x-a' => '1'],
         description: 'Decoder_Chunked accepts a trailer line split right between CR and LF across reads'
      );

      // @ Oversized trailer past maxSize in streaming & buffered modes (including decodedBytes) fails with Response Too Large
      $CapTr = new Decoder_Chunked(maxSize: 256, streaming: true, headBytes: 64);
      $CapTr->init();
      $bigTr = "1\r\nx\r\n0\r\nX-Big: " . str_repeat('A', 300) . "\r\n\r\n";
      $capRes = $CapTr->decode($bigTr, strlen($bigTr), 'GET');

      $CapBuf = new Decoder_Chunked(maxSize: 100, streaming: false, headBytes: 20);
      $CapBuf->init();
      $bufWire = dechex(70) . "\r\n" . str_repeat('B', 70) . "\r\n0\r\nX-Tr: " . str_repeat('C', 25) . "\r\n\r\n";
      $capBufRes = $CapBuf->decode($bufWire, strlen($bufWire), 'GET');

      // @ Incomplete split trailer secret in `$leftover` is redacted in `var_dump()`
      $RedactD = new Decoder_Chunked;
      $RedactD->init();
      $partialSecret = "0\r\nX-Auth-Token: SPLIT_TRAILER_SECRET\r\n";
      $RedactD->decode($partialSecret, strlen($partialSecret), 'GET');
      ob_start();
      var_dump($RedactD);
      $decDump = (string) ob_get_clean();

      yield assert(
         assertion: $capRes !== null
            && ($capRes['failed'] ?? false) === true
            && ($capRes['status'] ?? '') === 'Response Too Large'
            && $capBufRes !== null
            && ($capBufRes['failed'] ?? false) === true
            && ($capBufRes['status'] ?? '') === 'Response Too Large'
            && str_contains($decDump, 'SPLIT_TRAILER_SECRET') === false,
         description: 'Decoder_Chunked rejects trailers exceeding maxSize (streaming & buffered) and redacts split trailer secrets in leftover dumps'
      );

      // @ Invalid/forbidden trailers rejected (framing + auth/cookie + obs-fold + CTL + bare LF)
      $badTrailers = [
         "1\r\nx\r\n0\r\nContent-Length: 1\r\n\r\n",
         "1\r\nx\r\n0\r\nTransfer-Encoding: chunked\r\n\r\n",
         "1\r\nx\r\n0\r\nSet-Cookie: sid=evil\r\n\r\n",
         "1\r\nx\r\n0\r\nAuthorization: Bearer x\r\n\r\n",
         "1\r\nx\r\n0\r\n obs-fold: x\r\n\r\n",
         "1\r\nx\r\n0\r\nX-Bad: a\x01b\r\n\r\n",
         "1\r\nx\r\n0\r\nX-Bare: a\nX-Two: b\r\n\r\n",
      ];
      $trailersRejected = true;
      foreach ($badTrailers as $wire) {
         $D = new Decoder_Chunked;
         $D->init();
         $r = $D->decode($wire, strlen($wire), 'GET');
         if ($r === null || ($r['failed'] ?? false) !== true || ($r['status'] ?? '') !== 'Invalid Chunked Encoding') {
            $trailersRejected = false;
         }
      }
      yield assert(
         assertion: $trailersRejected,
         description: 'Forbidden framing/auth/cookie trailers, obs-fold, bare LF and CTLs in trailers fail with Invalid Chunked Encoding'
      );

      // @ Response::$trailers attach(), clone, reset(), and secret redaction in var_dump() (including Request\Stream::$pendingTrailers)
      $Resp = new Response;
      $Resp->attach(['x-api-key' => 'SUPER_SECRET_TRAILER_KEY', 'x-ok' => 'visible']);
      $Cloned = clone $Resp;
      ob_start();
      var_dump($Resp);
      $dump = (string) ob_get_clean();
      $Resp->reset();

      $ReqStream = new RequestStream;
      $ReqStream->pendingTrailers = ['authorization' => 'PENDING_TRAILER_SECRET', 'x-vis' => 'pending-ok'];
      ob_start();
      var_dump($ReqStream);
      $streamDump = (string) ob_get_clean();

      yield assert(
         assertion: $Cloned->trailers === ['x-api-key' => 'SUPER_SECRET_TRAILER_KEY', 'x-ok' => 'visible']
            && $Resp->trailers === []
            && str_contains($dump, 'SUPER_SECRET_TRAILER_KEY') === false
            && str_contains($dump, 'visible')
            && str_contains($streamDump, 'PENDING_TRAILER_SECRET') === false
            && str_contains($streamDump, 'pending-ok'),
         description: 'Response preserves trailers on clone, clears them on reset() and redacts secret trailer keys in Response and Request\Stream dumps'
      );
   }
);
