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
use function ob_get_clean;
use function ob_start;
use function pack;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr;
use function unpack;
use function var_dump;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\Settings;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;


return new Test(
   description: 'HTTP/2 Session supports consumption-driven stream flow control, incremental source writes and validated response trailers',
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

      // @ Streaming sink flow control: connection replenishes on receipt; stream waits for acknowledge()
      $Session = new Session;
      $settle($Session);
      $Session->limit = 50_000;
      $id = $Session->open('GET', 'https', 'example.com', '/stream', [], streaming: true);
      $Session->outbox = '';
      $Session->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $id, HPACK::encode([[':status', '200']])));
      $chunk = str_repeat('A', 16_384);
      $Session->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, $chunk));
      $Session->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, $chunk));

      $framesOnReceipt = $parse($Session->outbox);
      $connUpdates = 0;
      $streamUpdates = 0;
      foreach ($framesOnReceipt as $frame) {
         if ($frame['type'] === HTTP2::FRAME_WINDOW_UPDATE) {
            if ($frame['stream'] === 0) {
               $connUpdates++;
            }
            else if ($frame['stream'] === $id) {
               $streamUpdates++;
            }
         }
      }
      $Stream = $Session->Streams[$id];
      $undeliveredBefore = $Stream->undelivered;
      $chunksQueued = $Stream->chunks;
      $Stream->chunks = [];
      $Session->outbox = '';

      // @ Acknowledge consumption: frees undelivered cap charge and sends stream WINDOW_UPDATE
      $Session->acknowledge($id, 32_768);
      $framesAfterAck = $parse($Session->outbox);
      $streamAcked = 0;
      foreach ($framesAfterAck as $frame) {
         if ($frame['type'] === HTTP2::FRAME_WINDOW_UPDATE && $frame['stream'] === $id) {
            $streamAcked++;
         }
      }
      // @ Delivering 32 KiB more now stays within limit=50_000 because prior chunks were acknowledged
      $Session->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, $chunk));
      $Session->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, $chunk));
      $stillOpen = isSet($Session->Streams[$id]);

      yield assert(
         assertion: $connUpdates === 1
            && $streamUpdates === 0
            && $undeliveredBefore === 32_768
            && $chunksQueued === [$chunk, $chunk]
            && $streamAcked === 1
            && $stillOpen,
         description: 'Streaming sink replenishes connection window on receipt, stream window only on acknowledge(), and frees cap charge'
      );

      // @ Streaming source write() + end()
      $Src = new Session;
      $settle($Src);
      $sid = $Src->open('POST', 'https', 'example.com', '/bidi', [], source: true);
      $openFrames = $parse($Src->outbox);
      $Src->outbox = '';
      $Src->write($sid, 'part1', false);
      $Src->write($sid, 'part2', false);
      $Src->end($sid);
      $writeFrames = $parse($Src->outbox);
      yield assert(
         assertion: ($openFrames[0]['flags'] & HTTP2::FLAG_END_STREAM) === 0
            && $writeFrames[0]['payload'] === 'part1'
            && ($writeFrames[0]['flags'] & HTTP2::FLAG_END_STREAM) === 0
            && $writeFrames[1]['payload'] === 'part2'
            && ($writeFrames[1]['flags'] & HTTP2::FLAG_END_STREAM) === 0
            && $writeFrames[2]['payload'] === ''
            && ($writeFrames[2]['flags'] & HTTP2::FLAG_END_STREAM) !== 0,
         description: 'Streaming source keeps HEADERS open, writes DATA frames incrementally and closes on end()'
      );

      // @ Validated response trailers (never merged into headerRaw; forbidden/CTL/pseudo/uppercase/missing-END_STREAM/over-cap rejected)
      $Tr = new Session;
      $settle($Tr);
      $Tr->limit = 512;
      $tid = $Tr->open('GET', 'https', 'example.com', '/trailers', ['TE' => 'trailers']);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $tid, HPACK::encode([[':status', '200'], ['content-type', 'text/plain']])));
      $Tr->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $tid, 'payload'));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $tid,
         HPACK::encode([['grpc-status', '0'], ['x-tag', 'one'], ['x-tag', 'two'], ['x-api-key', 'H2_TRAILER_SECRET']])
      ));
      $rec = $Tr->done[$tid] ?? null;

      ob_start();
      var_dump($Tr);
      $trDump = (string) ob_get_clean();

      // Forbidden framing trailer (`content-length`) rejected with Protocol error
      $badId = $Tr->open('GET', 'https', 'example.com', '/bad-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $badId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $badId,
         HPACK::encode([['content-length', '0']])
      ));
      // Forbidden auth/cookie trailer (`set-cookie`) rejected with Protocol error
      $cookieId = $Tr->open('GET', 'https', 'example.com', '/cookie-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $cookieId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $cookieId,
         HPACK::encode([['set-cookie', 'sid=evil']])
      ));
      // CTL in trailer value rejected with Protocol error
      $ctlId = $Tr->open('GET', 'https', 'example.com', '/ctl-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $ctlId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $ctlId,
         HPACK::encode([['x-bad', "a\x01b"]])
      ));
      // Trailing HEADERS without END_STREAM rejected with Protocol error
      $noEndId = $Tr->open('GET', 'https', 'example.com', '/no-end-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $noEndId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $noEndId,
         HPACK::encode([['x-a', '1']])
      ));
      // Pseudo-header `:status` in trailers rejected with Protocol error
      $pseudoId = $Tr->open('GET', 'https', 'example.com', '/pseudo-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $pseudoId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $pseudoId,
         HPACK::encode([[':status', '200']])
      ));
      // Uppercase field name in HTTP/2 trailers rejected with Protocol error
      $upperId = $Tr->open('GET', 'https', 'example.com', '/upper-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $upperId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $upperId,
         HPACK::encode([['X-Upper', '1']])
      ));
      // Oversized trailer past Session::$limit fails with Response Too Large (buffered & streaming with undelivered chunks)
      $bigId = $Tr->open('GET', 'https', 'example.com', '/big-trailer', []);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $bigId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $bigId,
         HPACK::encode([['x-big', str_repeat('z', 600)]])
      ));
      $streamBigId = $Tr->open('GET', 'https', 'example.com', '/stream-big-trailer', [], streaming: true);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $streamBigId, HPACK::encode([[':status', '200']])));
      $Tr->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $streamBigId, str_repeat('u', 400)));
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $streamBigId,
         HPACK::encode([['x-big', str_repeat('v', 150)]])
      ));
      // Discarding streaming stream: even after acknowledge() zeroes undelivered, received + trailers > limit fails (pins R3-B5 resolve()!)
      $discBigId = $Tr->open('GET', 'https', 'example.com', '/disc-big-trailer', [], streaming: true);
      $Tr->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $discBigId, HPACK::encode([[':status', '302'], ['location', '/next']])));
      $DiscStream = $Tr->Streams[$discBigId];
      $DiscStream->discarding = true;
      $Tr->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $discBigId, str_repeat('d', 400)));
      $Tr->acknowledge($discBigId, 400, backlog: 0);
      $Tr->feed(Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $discBigId,
         HPACK::encode([['x-big', str_repeat('t', 150)]])
      ));

      // Healthy vs unflushed acknowledge() debt reconciliation (pins R2-B5 AND R3-B1!)
      $buildDebt = static function (): array {
         $S = new Session;
         $S->quota = 100;
         $S->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack())); // +9B
         for ($p = 0; $p < 4; $p++) {
            $S->feed(Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678')); // +68B -> 77B
         }
         $id = $S->open('GET', 'https', 'example.com', '/debt', [], streaming: true);
         $S->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $id, HPACK::encode([[':status', '200']])));
         $S->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, str_repeat('D', 16_384)));
         $S->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $id, str_repeat('D', 16_384))); // +13B conn WU -> 90B
         return [$S, $id];
      };
      // Case A: outbox NOT flushed yet — backlog: 0 MUST NOT erase unflushed outbox debt (90 + 13 = 103 > 100)
      [$DebtUnflushed, $uid] = $buildDebt();
      $debtBeforeUnflushed = $DebtUnflushed->debt;
      $ackUnflushed = $DebtUnflushed->acknowledge($uid, 32_768, backlog: 0);
      // Case B: outbox flushed & transport drained (backlog: 0) -> debt reconciles 90 -> 0 -> 13 <= 100
      [$DebtDrained, $did] = $buildDebt();
      $debtBeforeDrained = $DebtDrained->debt;
      $DebtDrained->outbox = '';
      $ackHealthy = $DebtDrained->acknowledge($did, 32_768, backlog: 0);
      // Case C: backlog: null keeps full debt (90 + 13 = 103 > 100 -> Control Flood)
      [$DebtNull, $nid] = $buildDebt();
      $DebtNull->outbox = '';
      $ackNull = $DebtNull->acknowledge($nid, 32_768, backlog: null);

      // Session::$progressed precision (pins R3-B4):
      // empty/padded-0 DATA and non-actionable SETTINGS/WINDOW_UPDATE do NOT mark progress;
      // non-empty DATA and actionable upload drain DO mark progress.
      $Prog = new Session;
      $PSet0 = new Settings;
      $PSet0->window = 0;
      $Prog->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()), 0);
      $pid1 = $Prog->open('POST', 'https', 'example.com', '/prog', [], body: str_repeat('P', 100_000), tracked: true);
      $Prog->feed(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $pid1, HPACK::encode([[':status', '200']])), 0);
      $Prog->collect(); // drain initial HEADERS progress
      // Empty 0-byte DATA (no END_STREAM) -> NO progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $pid1, ''), 0);
      $progEmptyData = $Prog->collect()['progressed'];
      // Padded 0-data DATA (padLen=3, 3 pad bytes, 0 payload, no END_STREAM) -> NO progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_PADDED, $pid1, "\x03AAA"), 0);
      $progPaddedZero = $Prog->collect()['progressed'];
      // Non-empty DATA -> YES progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_DATA, 0, $pid1, 'x'), 0);
      $progNonEmpty = $Prog->collect()['progressed'];
      // SETTINGS(window=0) pushes stream window negative (-65535); toggling to 1 leaves window -65534 <= 0 -> NO progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet0->pack()), 0);
      $Prog->collect();
      $PSet1 = new Settings;
      $PSet1->window = 1;
      $Prog->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet1->pack()), 0);
      $progToggleNeg = $Prog->collect()['progressed'];
      // Stream WINDOW_UPDATE alone while connection window is 0 -> NO progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, $pid1, pack('N', 100_000)), 0);
      $progSingleSide = $Prog->collect()['progressed'];
      // Connection WINDOW_UPDATE unblocks drain ($this->window > 0 && $Stream->window > 0) -> YES progress
      $Prog->feed(Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 0, pack('N', 100_000)), 0);
      $progActionable = $Prog->collect()['progressed'];

      // Coalesced SETTINGS(window=1) + SETTINGS(window=0) in one feed() clears $credited (pins Session.php:825!),
      // while net-positive shrink SETTINGS(100) + SETTINGS(50) keeps $credited set!
      $CredOsc = new Session;
      $CredOsc->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet0->pack()), 0);
      $oscSid = $CredOsc->open('POST', 'https', 'example.com', '/osc', [], source: true);
      $CredOsc->collect();
      $CredOsc->feed(
         Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet1->pack())
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet0->pack()),
         0
      );
      $credAfterCoalescedOsc = $CredOsc->collect()['credited'];
      $PSet100 = new Settings;
      $PSet100->window = 100;
      $PSet50 = new Settings;
      $PSet50->window = 50;
      $CredOsc->feed(
         Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet100->pack())
         . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, $PSet50->pack()),
         0
      );
      $credAfterNetPosShrink = $CredOsc->collect()['credited'];

      // R1-SC-5: whitespace-padded H2 trailer MUST charge raw value octets before OWS trim against $limit
      $PadTr = new Session;
      $PadTr->limit = 80;
      $PadTr->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()), 0);
      $padId = $PadTr->open('GET', 'https', 'example.com', '/pad-tr', []);
      $PadTr->feed(
         Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $padId, HPACK::encode([[':status', '200']]))
         . Frame::pack(HTTP2::FRAME_DATA, 0, $padId, 'ok')
         . Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $padId,
            HPACK::encode([['x-pad', str_repeat(' ', 100) . 'a']])
         ),
         0
      );

      // R1-SC-6: early response with content-length mismatch while $source is still open emits ONLY RST_STREAM(PROTOCOL_ERROR)
      $EarlyCl = new Session;
      $EarlyCl->feed(Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, (new Settings)->pack()), 0);
      $earlyClId = $EarlyCl->open('POST', 'https', 'example.com', '/early-cl', [], source: true);
      $EarlyCl->outbox = '';
      $EarlyCl->feed(
         Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $earlyClId,
            HPACK::encode([[':status', '200'], ['content-length', '100']])
         ),
         0
      );
      $rstCodes = [];
      $out = $EarlyCl->outbox;
      for ($off = 0, $len = strlen($out); $off + 9 <= $len;) {
         $hdr = unpack('Nword/Cflags/Nstream', substr($out, $off, 9));
         $fLen = $hdr['word'] >> 8;
         $fType = $hdr['word'] & 0xff;
         if ($fType === HTTP2::FRAME_RST_STREAM && $fLen === 4) {
            $err = unpack('Ncode', substr($out, $off + 9, 4));
            $rstCodes[] = $err['code'];
         }
         $off += 9 + $fLen;
      }

      yield assert(
         assertion: $rec !== null
            && $rec['error'] === null
            && $rec['body'] === 'payload'
            && $rec['trailers'] === ['grpc-status' => '0', 'x-tag' => ['one', 'two'], 'x-api-key' => 'H2_TRAILER_SECRET']
            && str_contains($rec['headerRaw'], 'grpc-status') === false
            && str_contains($trDump, 'H2_TRAILER_SECRET') === false
            && ($Tr->done[$badId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$cookieId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$ctlId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$noEndId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$pseudoId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$upperId]['error'] ?? null) === Errors::Protocol
            && ($Tr->done[$bigId]['status'] ?? null) === 'Response Too Large'
            && ($Tr->done[$streamBigId]['status'] ?? null) === 'Response Too Large'
            && ($Tr->done[$discBigId]['status'] ?? null) === 'Response Too Large'
            && ($PadTr->done[$padId]['status'] ?? null) === 'Response Too Large'
            && ($EarlyCl->done[$earlyClId]['error'] ?? null) === Errors::Protocol
            && $rstCodes === [Errors::Protocol->value]
            && $debtBeforeUnflushed === 90
            && $ackUnflushed === false
            && $DebtUnflushed->error === Errors::EnhanceYourCalm
            && $debtBeforeDrained === 90
            && $ackHealthy === true
            && $DebtDrained->error === null
            && $ackNull === false
            && $DebtNull->error === Errors::EnhanceYourCalm
            && $progEmptyData === []
            && $progPaddedZero === []
            && isSet($progNonEmpty[$pid1])
            && $progToggleNeg === []
            && $progSingleSide === []
            && isSet($progActionable[$pid1])
            && $credAfterCoalescedOsc === []
            && isSet($credAfterNetPosShrink[$oscSid]),
         description: 'HTTP/2 trailers (including raw-OWS cap & single RST_STREAM on early CL mismatch), debt reconciliation and $progressed precision all pass'
      );
   }
);
