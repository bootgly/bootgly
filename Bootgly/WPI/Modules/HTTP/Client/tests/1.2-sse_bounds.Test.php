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


use function assert;
use function count;
use function str_repeat;
use InvalidArgumentException;
use OverflowException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP\Client\SSE;


return new Test(
   description: 'Client\SSE bounds memory via maxEventBytes, discards unterminated trailing events on EOF and supports reset()',
   test: function () {
      // @ Negative maxEventBytes rejected
      $negRejected = false;
      try {
         new SSE(-1);
      }
      catch (InvalidArgumentException) {
         $negRejected = true;
      }
      yield assert(
         assertion: $negRejected,
         description: 'Negative maxEventBytes throws InvalidArgumentException'
      );

      // @ Unterminated long line without LF AND complete line past maxEventBytes both trip OverflowException; exact boundary passes
      $LineBound = new SSE(maxEventBytes: 64);
      $lineThrew = false;
      try {
         $LineBound->feed(str_repeat('a', 65));
      }
      catch (OverflowException) {
         $lineThrew = true;
      }
      $CompleteBound = new SSE(maxEventBytes: 64);
      $completeThrew = false;
      try {
         $CompleteBound->feed(':' . str_repeat('x', 65) . "\n");
      }
      catch (OverflowException) {
         $completeThrew = true;
      }
      $ExactBound = new SSE(maxEventBytes: 64);
      $ExactEvents = $ExactBound->feed('data: ' . str_repeat('a', 58) . "\n\n"); // 64-byte line, 59-byte dataBuffer
      // Exact eventBytes === 64 (31 + 1 LF + 31 + 1 LF = 64) passes while 65 throws
      $ExactEvent = new SSE(maxEventBytes: 64);
      $ExactEventOut = $ExactEvent->feed('data: ' . str_repeat('a', 31) . "\ndata: " . str_repeat('b', 31) . "\n\n");
      // Unbounded mode (`maxEventBytes: 0`) accepts arbitrarily large events
      $Unbounded = new SSE(maxEventBytes: 0);
      $UnboundedOut = $Unbounded->feed('data: ' . str_repeat('u', 200) . "\n\n");
      yield assert(
         assertion: $lineThrew
            && $completeThrew
            && count($ExactEvents) === 1
            && $ExactEvents[0]->data === str_repeat('a', 58)
            && count($ExactEventOut) === 1
            && $ExactEventOut[0]->data === str_repeat('a', 31) . "\n" . str_repeat('b', 31)
            && count($UnboundedOut) === 1
            && $UnboundedOut[0]->data === str_repeat('u', 200),
         description: 'Incomplete/complete lines past maxEventBytes throw while exact 64B line, exact 64B eventBytes and unbounded (0) pass'
      );

      // @ Sticky committed lastEventId does NOT count against subsequent events that do not set id:
      $Sticky = new SSE(maxEventBytes: 50);
      $S1 = $Sticky->feed('id: ' . str_repeat('k', 40) . "\ndata: ok\n\n");
      $S2 = $Sticky->feed("data: hello world!\n\n");
      yield assert(
         assertion: count($S1) === 1
            && count($S2) === 1
            && $S2[0]->id === str_repeat('k', 40)
            && $S2[0]->data === 'hello world!',
         description: 'Previously committed sticky lastEventId is not re-charged against subsequent small events'
      );

      // @ Multi-line event without blank line trips OverflowException and clears buffers + uncommitted id
      $EventBound = new SSE(maxEventBytes: 64);
      $EventBound->feed("id: committed\ndata: ok\n\n");
      $eventThrew = false;
      try {
         $EventBound->feed("id: huge-uncommitted\ndata: " . str_repeat('x', 40) . "\ndata: " . str_repeat('y', 40) . "\n");
      }
      catch (OverflowException) {
         $eventThrew = true;
      }
      $After = $EventBound->feed("data: fresh\n\n");
      yield assert(
         assertion: $eventThrew
            && $EventBound->lastEventId === 'committed'
            && count($After) === 1
            && $After[0]->id === 'committed'
            && $After[0]->data === 'fresh',
         description: 'Oversized accumulated event throws OverflowException and keeps committed lastEventId intact'
      );

      // @ Endless comments do NOT count toward maxEventBytes
      $Keepalive = new SSE(maxEventBytes: 64);
      for ($i = 0; $i < 200; $i++) {
         $Keepalive->feed(": heartbeat\n");
      }
      $Kept = $Keepalive->feed("data: alive\n\n");
      yield assert(
         assertion: count($Kept) === 1 && $Kept[0]->data === 'alive',
         description: 'Comment lines never count toward maxEventBytes'
      );

      // @ finish() discards newline-terminated unterminated event and uncommitted id per WHATWG
      $EOF = new SSE;
      $EOF->feed("id: 1\ndata: one\n\nid: 2\ndata: half\n");
      $flushed = $EOF->finish();
      $PostFinish = $EOF->feed("data: clean\n\n");
      yield assert(
         assertion: $flushed === []
            && $EOF->lastEventId === '1'
            && count($PostFinish) === 1
            && $PostFinish[0]->data === 'clean'
            && $PostFinish[0]->id === '1',
         description: 'finish() clears buffered data lines and uncommitted id without dispatching an unterminated event'
      );

      // @ reset() clears lastEventId, retry and BOM state
      $EOF->feed("retry: 4000\ndata: two\n\n");
      $EOF->reset();
      $PostReset = $EOF->feed("\xEF\xBB\xBFdata: restarted\n\n");
      yield assert(
         assertion: $EOF->lastEventId === ''
            && $EOF->retry === null
            && count($PostReset) === 1
            && $PostReset[0]->data === 'restarted',
         description: 'reset() restores fresh decoder state including BOM handling'
      );
   }
);
