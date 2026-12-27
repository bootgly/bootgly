<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\tests\HTTP2;


use function assert;
use function count;
use function pack;
use function str_repeat;
use function strlen;
use function substr;
use function unpack;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;


return new Test(
   description: 'HTTP/2 Session finishes 2xx uploads before completing, honors confirmWrite and RST_STREAM(NO_ERROR), and resets early 3xx/4xx/5xx uploads',
   test: function () {
      $parse = static function (string $raw): array {
         $frames = [];
         $length = strlen($raw);
         $offset = 0;
         while ($length - $offset >= 9) {
            /** @var array{word:int,flags:int,stream:int} $head */
            $head = unpack('Nword/Cflags/Nstream', $raw, $offset);
            $size = $head['word'] >> 8;
            $frames[] = [
               'type' => $head['word'] & 0xff,
               'flags' => $head['flags'],
               'stream' => $head['stream'] & 0x7fffffff,
               'payload' => substr($raw, $offset + 9, $size)
            ];
            $offset += 9 + $size;
         }
         return $frames;
      };
      $settle = static function (Session $Session): void {
         $Session->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()));
         $Session->outbox = '';
      };

      // # 1. Early 200 (END_STREAM) while buffered request tail remains:
      //      stays half-closed (remote), emits NO RST_STREAM, completes only
      //      after WINDOW_UPDATE drains the full body AND confirm() runs when confirmWrite is true
      $S = new Session;
      $S->confirmWrite = true;
      $settle($S);
      $body = str_repeat('A', 80_000);
      $id = $S->open('POST', 'https', 'example.com', '/200', [], $body);
      $firstFrames = $parse($S->outbox);
      $S->outbox = '';
      // Early 200 OK with END_STREAM while 14,465 bytes remain in $Stream->remaining
      $S->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $id, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $id, 'ok')
      );
      $heldAfter200 = isSet($S->Streams[$id])
         && $S->Streams[$id]->ended === true
         && isSet($S->done[$id]) === false
         && $S->outbox === '';

      // Sibling GET (no request body) completes immediately while POST finishes uploading
      $getId = $S->open('GET', 'https', 'example.com', '/fast', []);
      $S->outbox = '';
      $S->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $getId, HPACK::encode([[':status', '204']]))
      );
      $siblingImmediate = ($S->done[$getId]['code'] ?? 0) === 204 && isSet($S->Streams[$id]);

      // Peer grants remaining window -> final DATA(END_STREAM) is framed, still held until confirm()
      $S->feed(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 20_000))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $id, pack('N', 20_000))
      );
      $tailFrames = $parse($S->outbox);
      $S->outbox = '';
      $heldBeforeConfirm = isSet($S->Streams[$id])
         && $S->Streams[$id]->remaining === 0
         && isSet($S->done[$id]) === false;

      // confirm() proves final DATA(END_STREAM) reached the socket -> stream completes
      $uploaded = $S->confirm();
      $totalSent = '';
      foreach ([...$firstFrames, ...$tailFrames] as $f) {
         if ($f['type'] === HTTP2::FRAME_DATA && $f['stream'] === $id) {
            $totalSent .= $f['payload'];
         }
      }
      $done200 = $S->done[$id] ?? null;

      yield assert(
         assertion: $heldAfter200
            && $siblingImmediate
            && $heldBeforeConfirm
            && isSet($uploaded[$id])
            && $totalSent === $body
            && $done200 !== null
            && $done200['code'] === 200
            && $done200['body'] === 'ok'
            && $done200['error'] === null
            && isSet($S->Streams[$id]) === false,
         description: 'Early 200 finishes buffered upload and waits for confirm(), while sibling GET completes immediately'
      );

      // # 2. Early 200 with streaming source + confirmWrite=true: stays open until write() + end() + confirm()
      $Src = new Session;
      $Src->confirmWrite = true;
      $settle($Src);
      $sid = $Src->open('POST', 'https', 'example.com', '/src', [], source: true);
      $Src->outbox = '';
      $Src->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, HPACK::encode([[':status', '200']]))
      );
      $srcHeld = isSet($Src->Streams[$sid]) && $Src->Streams[$sid]->ended && isSet($Src->done[$sid]) === false && $Src->outbox === '';
      $Src->write($sid, 'chunk1', false);
      $Src->end($sid);
      $srcStillHeld = isSet($Src->Streams[$sid]) && isSet($Src->done[$sid]) === false;
      $Src->confirm();
      $srcHeldWhileInOutbox = isSet($Src->Streams[$sid]) && isSet($Src->done[$sid]) === false;
      $Src->outbox = '';
      $Src->confirm();
      $srcDone = $Src->done[$sid] ?? null;

      yield assert(
         assertion: $srcHeld
            && $srcStillHeld
            && $srcHeldWhileInOutbox
            && $srcDone !== null
            && $srcDone['code'] === 200
            && $srcDone['error'] === null,
         description: 'Early 200 on streaming source completes only after end(), outbox flush and confirm()'
      );

      // # 3. Early 200 followed by peer RST_STREAM(NO_ERROR) delivers 200;
      //      peer RST_STREAM(CANCEL) fails with Errors::Cancel;
      //      unexpected HEADERS or DATA after END_STREAM fails with Errors::Protocol;
      //      GOAWAY(last < id) after END_STREAM delivers 200 instead of replaying
      $Rst = new Session;
      $settle($Rst);
      $rNoErr = $Rst->open('POST', 'https', 'example.com', '/rst-ok', [], str_repeat('B', 80_000));
      $rCancel = $Rst->open('POST', 'https', 'example.com', '/rst-err', [], str_repeat('C', 80_000));
      $rHdr = $Rst->open('POST', 'https', 'example.com', '/hdr-after', [], str_repeat('D', 80_000));
      $rGoaway = $Rst->open('POST', 'https', 'example.com', '/goaway-after', [], str_repeat('E', 80_000));
      $Rst->outbox = '';

      foreach ([$rNoErr, $rCancel, $rHdr, $rGoaway] as $st) {
         $Rst->feed(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $st, HPACK::encode([[':status', '200']]))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $st, 'done')
         );
      }
      $Rst->feed(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $rNoErr, pack('N', Errors::None->value)));
      $Rst->feed(Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $rCancel, pack('N', Errors::Cancel->value)));
      $Rst->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $rHdr, HPACK::encode([['x-late', '1']])));
      $Rst->feed(Frame::pack(HTTP2::FRAME_GOAWAY, 0, 0, pack('NN', 0, Errors::None->value)));

      yield assert(
         assertion: isSet($Rst->done[$rNoErr])
            && $Rst->done[$rNoErr]['code'] === 200
            && $Rst->done[$rNoErr]['error'] === null
            && $Rst->done[$rNoErr]['body'] === 'done'
            && ($Rst->done[$rCancel]['error'] ?? null) === Errors::Cancel
            && ($Rst->done[$rHdr]['error'] ?? null) === Errors::Protocol
            && isSet($Rst->done[$rGoaway])
            && $Rst->done[$rGoaway]['code'] === 200
            && $Rst->done[$rGoaway]['error'] === null
            && $Rst->done[$rGoaway]['retryable'] === false,
         description: 'Half-closed (remote) handles RST_STREAM(NO_ERROR), RST_STREAM(CANCEL), late HEADERS and GOAWAY properly'
      );

      // # 4. Early 413 and 303 (>= 300) abort upload immediately with RST_STREAM(NO_ERROR) even under confirmWrite=true
      $Err = new Session;
      $Err->confirmWrite = true;
      $settle($Err);
      $e413 = $Err->open('POST', 'https', 'example.com', '/413', [], str_repeat('X', 80_000));
      $e303 = $Err->open('POST', 'https', 'example.com', '/303', [], str_repeat('Y', 80_000));
      $Err->outbox = '';
      $Err->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $e413, HPACK::encode([[':status', '413']]))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $e303, HPACK::encode([[':status', '303'], ['location', '/fim']]))
      );
      $errRsts = [];
      foreach ($parse($Err->outbox) as $f) {
         if ($f['type'] === HTTP2::FRAME_RST_STREAM && strlen($f['payload']) === 4) {
            $errRsts[$f['stream']] = unpack('Ncode', $f['payload'])['code'];
         }
      }

      yield assert(
         assertion: ($Err->done[$e413]['code'] ?? 0) === 413
            && ($Err->done[$e303]['code'] ?? 0) === 303
            && ($errRsts[$e413] ?? -1) === Errors::None->value
            && ($errRsts[$e303] ?? -1) === Errors::None->value
            && $Err->opened === 0,
         description: 'Early 413 and 303 abort upload immediately and queue RST_STREAM(NO_ERROR)'
      );

      // # 5. abandon() on half-closed (remote) stream (with and without reset) vs non-ended stream
      $Ab = new Session;
      $settle($Ab);
      $aReset = $Ab->open('POST', 'https', 'example.com', '/a1', [], source: true);
      $aQuiet = $Ab->open('POST', 'https', 'example.com', '/a2', [], source: true);
      $aOpen = $Ab->open('POST', 'https', 'example.com', '/a3', [], source: true);
      $Ab->outbox = '';
      $Ab->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $aReset, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $aQuiet, HPACK::encode([[':status', '200']]))
      );
      $ab1 = $Ab->abandon($aReset, reset: true);
      $abFrames1 = $parse($Ab->outbox);
      $Ab->outbox = '';
      $ab2 = $Ab->abandon($aQuiet, reset: false);
      $abFrames2 = $parse($Ab->outbox);
      $ab3 = $Ab->abandon($aOpen, reset: true);

      yield assert(
         assertion: $ab1 === true
            && count($abFrames1) === 1
            && $abFrames1[0]['type'] === HTTP2::FRAME_RST_STREAM
            && $abFrames1[0]['stream'] === $aReset
            && ($Ab->done[$aReset]['code'] ?? 0) === 200
            && $ab2 === true
            && $abFrames2 === []
            && ($Ab->done[$aQuiet]['code'] ?? 0) === 200
            && $ab3 === false
            && isSet($Ab->Streams[$aOpen]),
         description: 'abandon() emits ended streams with optional RST_STREAM(NO_ERROR) and refuses non-ended streams'
      );

      // # 6. Small single-frame body under confirmWrite=true: early 200 waits for
      //      confirm(), while early 413 emits immediately with NO RST_STREAM (body already framed)
      $Small = new Session;
      $Small->confirmWrite = true;
      $settle($Small);
      $sm200 = $Small->open('POST', 'https', 'example.com', '/sm-200', [], 'tiny');
      $sm413 = $Small->open('POST', 'https', 'example.com', '/sm-413', [], 'tiny');
      $Small->outbox = '';
      $Small->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sm200, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sm413, HPACK::encode([[':status', '413']]))
      );
      $smHeld = isSet($Small->Streams[$sm200]) && isSet($Small->done[$sm200]) === false;
      $sm413NoRst = ($Small->done[$sm413]['code'] ?? 0) === 413 && $parse($Small->outbox) === [];
      $Small->confirm();
      $smReleased = ($Small->done[$sm200]['code'] ?? 0) === 200 && $Small->opened === 0;

      yield assert(
         assertion: $smHeld && $sm413NoRst && $smReleased,
         description: 'Small single-frame body waits for confirm() on early 200 and emits no RST_STREAM on early 413'
      );

      // # 7. Empty source end() under confirmWrite=true vs standalone confirmWrite=false
      //      (both empty source and drained tail emit immediately without confirm())
      $EmptyTrue = new Session;
      $EmptyTrue->confirmWrite = true;
      $settle($EmptyTrue);
      $etId = $EmptyTrue->open('POST', 'https', 'example.com', '/et', [], source: true);
      $EmptyTrue->outbox = '';
      $EmptyTrue->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $etId, HPACK::encode([[':status', '200']])));
      $EmptyTrue->end($etId);
      $EmptyTrue->outbox = '';
      $etHeld = isSet($EmptyTrue->Streams[$etId]) && isSet($EmptyTrue->done[$etId]) === false;
      $EmptyTrue->confirm();
      $etDone = ($EmptyTrue->done[$etId]['code'] ?? 0) === 200;

      $Standalone = new Session;
      $settle($Standalone);
      $stEmpty = $Standalone->open('POST', 'https', 'example.com', '/st-empty', [], source: true);
      $stTail = $Standalone->open('POST', 'https', 'example.com', '/st-tail', [], str_repeat('Z', 80_000));
      $Standalone->outbox = '';
      $Standalone->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $stEmpty, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $stTail, HPACK::encode([[':status', '200']]))
      );
      $Standalone->end($stEmpty);
      $stEmptyImmediate = ($Standalone->done[$stEmpty]['code'] ?? 0) === 200;
      $Standalone->feed(
         Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 20_000))
         . Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $stTail, pack('N', 20_000))
      );
      $stTailImmediate = ($Standalone->done[$stTail]['code'] ?? 0) === 200 && $Standalone->opened === 0;

      yield assert(
         assertion: $etHeld && $etDone && $stEmptyImmediate && $stTailImmediate,
         description: 'Empty source honors confirmWrite=true and standalone confirmWrite=false emits immediately on end() and drain()'
      );

      // # 8. Per-stream write offset accounting: sibling backlog never starves an already-written stream
      $Sib = new Session;
      $Sib->confirmWrite = true;
      $settle($Sib);
      $sA = $Sib->open('POST', 'https', 'example.com', '/a', [], 'small');
      $lenA = strlen($Sib->outbox);
      $Sib->outbox = '';
      $sB = $Sib->open('POST', 'https', 'example.com', '/b', [], str_repeat('B', 30_000));
      $lenB = strlen($Sib->outbox);
      $Sib->outbox = '';
      // All of stream A left the transport socket while all of stream B is still pending
      $Sib->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $sA, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $sA, 'A'),
         $lenB
      );
      $sibADone = ($Sib->done[$sA]['code'] ?? 0) === 200 && ($Sib->done[$sA]['body'] ?? '') === 'A';
      // Stream B received early 200 while still pending -> stays held until its own bytes leave
      $Sib->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sB, HPACK::encode([[':status', '200']])),
         $lenB
      );
      $sibBHeld = isSet($Sib->Streams[$sB]) && isSet($Sib->done[$sB]) === false;
      $Sib->confirm(0);
      $sibBDone = ($Sib->done[$sB]['code'] ?? 0) === 200 && $Sib->opened === 0;

      yield assert(
         assertion: $lenA > 0 && $lenB > 0 && $sibADone && $sibBHeld && $sibBDone,
         description: 'Per-stream confirm($pending) completes an already-written stream while a sibling upload still fills transport output'
      );
   }
);
