<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP\Client\tests;


use const PHP_INT_MAX;
use function assert;
use function count;
use function str_repeat;
use function strlen;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP\Client\SSE;
use Bootgly\WPI\Modules\HTTP\Client\SSE\Event;
use Bootgly\WPI\Modules\HTTP\Server\SSE as ServerSSE;


return new Test(
   description: 'Client\SSE decodes WHATWG text/event-stream across arbitrary chunk splits, BOM, line endings, comments, id and retry rules',
   test: function () {
      // @ 1-byte chunk splits across UTF-8 BOM, CRLF, CR, LF, comments, multi-line data, single space strip
      $stream = "\xEF\xBB\xBF"
         . ": keepalive comment\r\n"
         . "id: 1\r\n"
         . "event: update\r\n"
         . "data: line1\r"
         . "data:  line2\n"
         . "data:\r\n"
         . "unknown: ignored\r\n"
         . "\r\n";

      $Decoder = new SSE;
      $Events = [];
      $len = strlen($stream);
      for ($i = 0; $i < $len; $i++) {
         foreach ($Decoder->feed($stream[$i]) as $Event) {
            $Events[] = $Event;
         }
      }

      yield assert(
         assertion: count($Events) === 1
            && $Events[0] instanceof Event
            && $Events[0]->event === 'update'
            && $Events[0]->data === "line1\n line2\n"
            && $Events[0]->id === '1'
            && $Events[0]->retry === null
            && $Decoder->lastEventId === '1',
         description: '1-byte splits strip leading BOM, preserve CR/LF/CRLF, strip single space only and join data lines'
      );

      // @ Public MIME type constant matches WHATWG text/event-stream
      yield assert(
         assertion: SSE::TYPE === 'text/event-stream',
         description: 'Client\SSE::TYPE exposes canonical text/event-stream MIME type'
      );

      // @ Second BOM at stream start or mid-stream (same call OR separate feed() call) is NOT stripped
      $TwoBOM = new SSE;
      $Events2 = $TwoBOM->feed("\xEF\xBB\xBF\xEF\xBB\xBFdata: x\n\n");
      $MidBOM = new SSE;
      $EventsMid = $MidBOM->feed("data: a\n\n\xEF\xBB\xBFdata: b\n\n");
      $MidSplit = new SSE;
      $EventsSplit1 = $MidSplit->feed("data: a\n\n");
      $EventsSplit2 = $MidSplit->feed("\xEF\xBB\xBFdata: b\n\n");
      yield assert(
         assertion: $Events2 === []
            && count($EventsMid) === 1
            && $EventsMid[0]->data === 'a'
            && count($EventsSplit1) === 1
            && $EventsSplit1[0]->data === 'a'
            && $EventsSplit2 === [],
         description: 'Second leading BOM and mid-stream BOM (same or separate feed() call) are never stripped'
      );

      // @ Non-BOM starting with 0xEF is preserved
      $NonBOM = new SSE;
      $EventsNB = [];
      foreach (["\xEF", "\n", "data: ok\n\n"] as $part) {
         foreach ($NonBOM->feed($part) as $Event) {
            $EventsNB[] = $Event;
         }
      }
      yield assert(
         assertion: count($EventsNB) === 1 && $EventsNB[0]->data === 'ok',
         description: 'Partial non-BOM prefix falls through cleanly without dropping lines'
      );

      // @ Field-only frames (event:, id:, retry: without data:) never dispatch, while id/retry commit
      $Fields = new SSE;
      $F1 = $Fields->feed("event: ghost\nid: 42\nretry: 2500\n\n");
      $F2 = $Fields->feed("data: after\n\n");
      yield assert(
         assertion: $F1 === []
            && $Fields->lastEventId === '42'
            && $Fields->retry === 2500
            && count($F2) === 1
            && $F2[0]->event === 'message'
            && $F2[0]->id === '42'
            && $F2[0]->data === 'after',
         description: 'Field-only frame commits lastEventId/retry, resets event type and dispatches nothing'
      );

      // @ Empty data: dispatches ''; field without colon `data` also dispatches ''
      $Empty = new SSE;
      $E1 = $Empty->feed("data:\n\ndata\n\n");
      yield assert(
         assertion: count($E1) === 2 && $E1[0]->data === '' && $E1[1]->data === '',
         description: 'Empty data: and colonless data each dispatch an empty-string event'
      );

      // @ id containing NUL is ignored; empty id: resets lastEventId to ''
      $IdRules = new SSE;
      $I1 = $IdRules->feed("id: keep\ndata: a\n\n");
      $I2 = $IdRules->feed("id: bad\x00id\ndata: b\n\n");
      $I3 = $IdRules->feed("id:\ndata: c\n\n");
      yield assert(
         assertion: $I1[0]->id === 'keep'
            && $I2[0]->id === 'keep'
            && $I3[0]->id === null
            && $IdRules->lastEventId === '',
         description: 'id with U+0000 is ignored; empty id: resets lastEventId'
      );

      // @ retry accepts ASCII digits only (including 0); non-digits ignored; huge integer clamped
      $Retry = new SSE;
      $Retry->feed("retry: 0\ndata: r0\n\n");
      $r0 = $Retry->retry;
      $Retry->feed("retry: -5\nretry: 100ms\nretry: 1.5\nretry: \nretry: +20\ndata: bad\n\n");
      $rStill0 = $Retry->retry;
      $RBig = $Retry->feed("retry: 999999999999999999999999999\ndata: big\n\n");
      yield assert(
         assertion: $r0 === 0
            && $rStill0 === 0
            && $Retry->retry === PHP_INT_MAX
            && $RBig[0]->retry === PHP_INT_MAX,
         description: 'retry parses ASCII digits only, ignores non-digits and clamps huge integers safely'
      );

      // @ Round-trip with Server\SSE::encode() and comment()
      $wire = ServerSSE::comment('ping')
         . ServerSSE::encode("hello\nworld", event: 'greet', id: 'ev-7', retry: 1500)
         . ServerSSE::encode('', event: 'empty')
         . ServerSSE::encode(null, retry: 3000);
      $RT = new SSE;
      $RTEvents = $RT->feed($wire);
      yield assert(
         assertion: count($RTEvents) === 2
            && $RTEvents[0]->event === 'greet'
            && $RTEvents[0]->data === "hello\nworld"
            && $RTEvents[0]->id === 'ev-7'
            && $RTEvents[0]->retry === 1500
            && $RTEvents[1]->event === 'empty'
            && $RTEvents[1]->data === ''
            && $RTEvents[1]->id === 'ev-7'
            && $RT->retry === 3000,
         description: 'Server\SSE::encode() and comment() round-trip cleanly through Client\SSE'
      );

      // @ Isolated field-only blocks reset eventType/eventRetry and commit id across blank-line fast path
      $SoloEvent = new SSE;
      $EAfterGhost = $SoloEvent->feed("event: ghost\n\ndata: a\n\n");
      $SoloRetry = new SSE;
      $EAfterRetry = $SoloRetry->feed("retry: 2500\n\ndata: b\n\n");
      $SoloId = new SSE;
      $EAfterId = $SoloId->feed("id: solo\n\ndata: c\n\n");
      $BlankFlood = new SSE;
      $EAfterBlanks = $BlankFlood->feed(str_repeat("\r\n", 500_000) . "data: ok\n\n");
      yield assert(
         assertion: count($EAfterGhost) === 1 && $EAfterGhost[0]->event === 'message' && $EAfterGhost[0]->data === 'a'
            && count($EAfterRetry) === 1 && $EAfterRetry[0]->retry === null && $SoloRetry->retry === 2500
            && count($EAfterId) === 1 && $EAfterId[0]->id === 'solo' && $SoloId->lastEventId === 'solo'
            && count($EAfterBlanks) === 1 && $EAfterBlanks[0]->data === 'ok',
         description: 'isolated event:/retry:/id: blocks and massive blank-line runs preserve WHATWG dispatch semantics'
      );

      // @ reconnect() resets in-progress line/event/skipLF/BOM directly (even without finish()) while preserving lastEventId and retry
      $Recon = new SSE;
      $Recon->feed("id: leg-1\nretry: 750\n\nid: stale\nevent: stale-evt\ndata: partial\r");
      $Recon->reconnect();
      $skipAfterRecon = (new ReflectionProperty(SSE::class, 'skipLF'))->getValue($Recon);
      $AfterRecon = $Recon->feed("\xEF\xBB\xBFdata: resumed\n\n");
      $AfterResetId = $Recon->feed("id:\n\n");
      $MidBom = new SSE;
      $MidBom->feed("\xEF\xBB");
      $MidBom->reconnect();
      $AfterMidBom = $MidBom->feed("\xEF\xBB\xBFdata: mid-bom-ok\n\n");
      yield assert(
         assertion: $skipAfterRecon === false
            && count($AfterRecon) === 1
            && $AfterRecon[0]->event === 'message'
            && $AfterRecon[0]->data === 'resumed'
            && $AfterRecon[0]->id === 'leg-1'
            && $Recon->retry === 750
            && $AfterResetId === []
            && $Recon->lastEventId === ''
            && count($AfterMidBom) === 1
            && $AfterMidBom[0]->data === 'mid-bom-ok',
         description: 'reconnect() clears partial line/event/skipLF/bomBuffer and strips fresh BOM while preserving lastEventId & retry until empty id:'
      );
   }
);
