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
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\HPACK\Table;


return new Test(
   description: 'It should encode outbound HTTP/2 headers with a safe allowlisted HPACK dynamic table, CRIME/BREACH never-indexed secrets, RFC 7541 §4.2 resizes, FIFO eviction, redaction, and byte-bounded freeze-when-full multi-route memos',
   test: new Assertions(Case: function (): Generator {
      $CompiledProp = new ReflectionProperty(Table::class, 'compiledMap');
      $CompiledSecProp = new ReflectionProperty(Table::class, 'compiledSecond');
      $IndexProp = new ReflectionProperty(Table::class, 'index');
      $ExtraProp = new ReflectionProperty(Table::class, 'memoExtra');
      $BytesProp = new ReflectionProperty(Table::class, 'memoBytes');
      $oldCompiledMap = $CompiledProp->getValue(null);
      $oldCompiledSec = $CompiledSecProp->getValue(null);

      try {

      // # 1. Construction & resize() clamping (negative -> 0, > MAX_SIZE -> 2048 DoS cap),
      //      plus new Table(0, pending: 0) -> resize(1024) -> flush() RFC 7541 §4.2 accuracy
      $Neg = new Table(-50);
      $Huge = new Table(1 << 30);
      $Clamped = new Table(256);
      $Clamped->resize(1 << 30);
      $Clamped->flush();
      $ZeroPend = new Table(0, pending: 0);
      $ZeroPend->resize(1024);
      $zeroPendFlush = $ZeroPend->flush();
      $ZeroPendOnly = new Table(0, pending: 0);
      $zeroPendOnlyFlush = $ZeroPendOnly->flush();

      yield new Assertion(
         description: 'Constructor and resize() clamp to 0..2048 and preserve pending 0 updates before initial flush'
      )
         ->expect([
            Table::MAX_SIZE,
            $Neg->maximum,
            $Neg->target,
            $Huge->maximum,
            $Huge->target,
            $Clamped->maximum,
            $Clamped->target,
            $zeroPendFlush,
            $ZeroPend->maximum,
            $zeroPendOnlyFlush,
            $ZeroPendOnly->maximum,
         ])
         ->to->be([2048, 0, 0, 2048, 2048, 2048, 2048, "\x20\x3f\xe1\x07", 1024, "\x20", 0])
         ->assert();

      // # 2. Allowlist incremental indexing, 1-byte dynamic hits, and round-trip parity
      $Table = new Table(Table::MAX_SIZE);
      $Decoder = new HPACK(Table::MAX_SIZE);
      $fields = [
         [':status', '200'],
         ['server', 'Bootgly'],
         ['date', 'Tue, 30 Dec 2026 12:00:00 GMT'],
         ['content-type', 'application/grpc'],
      ];
      $mut1 = false;
      $block1 = $Table->encode($fields, $mut1);
      $dec1 = $Decoder->decode($block1, PHP_INT_MAX);

      $mut2 = false;
      $block2 = $Table->encode($fields, $mut2);
      $dec2 = $Decoder->decode($block2, PHP_INT_MAX);

      yield new Assertion(
         description: 'Allowlisted headers insert on first encode and collapse to 4 single-byte indexed octets on steady-state hit'
      )
         ->expect([$mut1, $dec1, $mut2, strlen($block2), $dec2])
         ->to->be([true, $fields, false, 4, $fields])
         ->assert();

      // # 3. Canonical unary gRPC trailer (`index()`): insert once -> 1-byte dynamic index,
      //      pending resize flush on `index()`, plus < 44 B tiny table literal fallback
      $tMut1 = false;
      $tBlock1 = $Table->index($tMut1);
      $tDec1 = $Decoder->decode($tBlock1, PHP_INT_MAX);

      $tMut2 = false;
      $tBlock2 = $Table->index($tMut2);
      $tDec2 = $Decoder->decode($tBlock2, PHP_INT_MAX);

      // Pending resize flushed ahead of grpc-status: 0 in index()
      $Table->resize(512);
      $tMutResize = false;
      $tBlockResize = $Table->index($tMutResize);
      $tDecResize = $Decoder->decode($tBlockResize, PHP_INT_MAX);

      $TinyIdx = new Table(43);
      $TinyDec = new HPACK(43);
      $tinyMut1 = false;
      $tinyMut2 = false;
      $tinyB1 = $TinyIdx->index($tinyMut1);
      $tinyB2 = $TinyIdx->index($tinyMut2);

      yield new Assertion(
         description: 'Table::index() inserts grpc-status: 0 once, flushes pending resize updates, and falls back to literal on tables < 44 B'
      )
         ->expect([
            $tMut1,
            $tDec1,
            $tMut2,
            strlen($tBlock2),
            $tDec2,
            $tMutResize,
            str_starts_with($tBlockResize, "\x3f\xe1\x03"),
            $tDecResize,
            $tinyMut1,
            $tinyMut2,
            $TinyDec->decode($tinyB1, PHP_INT_MAX),
            $TinyDec->decode($tinyB2, PHP_INT_MAX),
            $TinyIdx->size,
         ])
         ->to->be([
            true,
            [['grpc-status', '0']],
            false,
            1,
            [['grpc-status', '0']],
            true,
            true,
            [['grpc-status', '0']],
            false,
            false,
            [['grpc-status', '0']],
            [['grpc-status', '0']],
            0,
         ])
         ->assert();

      // # 4. Security (CRIME/BREACH): EVERY Table::SENSITIVE + HTTP::SECRET_HEADERS + *-bin
      //      emits Never-Indexed (0x10..0x1f) in BOTH Table::encode() and HPACK::encode(),
      //      never enters dynamic table, compiled cache, or memos (via build() AND compose()),
      //      access-control-allow-origin & >128B values stay unindexed in encode() AND compile(),
      //      and NUL in name never aliases keys
      $SecTable = new Table(Table::MAX_SIZE);
      $SecDec = new HPACK(Table::MAX_SIZE);
      $allSecretNames = array_keys(Table::SENSITIVE);
      foreach (HTTP::SECRET_HEADERS as $secretName) {
         if (isSet(Table::SENSITIVE[$secretName]) === false) {
            $allSecretNames[] = $secretName;
         }
      }
      $allSecretNames[] = 'grpc-status-details-bin';
      $allSecretNames[] = 'x-trace-bin';

      $sensitiveFields = [];
      $tableAllNI = true;
      $hpackAllNI = true;
      foreach ($allSecretNames as $i => $name) {
         $pair = [$name, "secret-val-{$i}"];
         $sensitiveFields[] = $pair;
         $tSingle = $SecTable->encode([$pair]);
         $hSingle = HPACK::encode([$pair]);
         if ((ord($tSingle[0]) & 0xf0) !== 0x10) {
            $tableAllNI = false;
         }
         if ((ord($hSingle[0]) & 0xf0) !== 0x10) {
            $hpackAllNI = false;
         }
      }
      $secMut = false;
      $secBlock = $SecTable->encode($sensitiveFields, $secMut);
      $secDecoded = $SecDec->decode($secBlock, PHP_INT_MAX);

      // build() AND compose() with www-authenticate / proxy-authenticate / x-xsrf-token / *-bin must NEVER cache
      $CompiledProp->setValue(null, []);
      $SecBuild = new Table(Table::MAX_SIZE);
      $SecBuild->build(200, "WWW-Authenticate: Bearer secret-www\r\nVary: accept", 5, true, 16_384);
      $SecBuild->build(200, "Proxy-Authenticate: Basic secret-proxy\r\nVary: accept", 5, true, 16_384);
      $SecBuild->build(200, "X-XSRF-TOKEN: secret-xsrf\r\nVary: accept", 5, true, 16_384);
      $SecBuild->build(200, "X-Trace-Bin: secret-bin\r\nVary: accept", 5, true, 16_384);
      $bBin2 = $SecBuild->build(200, "X-Trace-Bin: secret-bin\r\nVary: accept", 5, true, 16_384);
      // compose() twice with WWW-Authenticate -> never enters memo, grpcStamp, or compiledMap
      $SecCompose = new Table(Table::MAX_SIZE);
      $SecCompose->compose(200, "WWW-Authenticate: Bearer secret-comp\r\nContent-Type: application/grpc", true, 16_384, true);
      $SecCompose->compose(200, "WWW-Authenticate: Bearer secret-comp\r\nContent-Type: application/grpc", true, 16_384, true);
      $secretLeakInCompiled = false;
      foreach ($CompiledProp->getValue(null) as $k => $_) {
         if (
            str_contains((string) $k, 'secret-www')
            || str_contains((string) $k, 'secret-proxy')
            || str_contains((string) $k, 'secret-xsrf')
            || str_contains((string) $k, 'secret-bin')
            || str_contains((string) $k, 'secret-comp')
         ) {
            $secretLeakInCompiled = true;
         }
      }

      // High-cardinality, access-control-allow-origin, and > 128 B values stay unindexed in encode() AND build()/compile()
      $highCardFields = [
         ['content-length', '42'],
         ['etag', '"abc123"'],
         ['location', '/redirect/1'],
         ['grpc-message', 'not found'],
         ['access-control-allow-origin', 'https://evil.example'],
         ['x-custom-id', 'req-0001'],
         ['content-type', str_repeat('a', 129)],
      ];
      $hcMut = false;
      $hcBlock = $SecTable->encode($highCardFields, $hcMut);

      $CompileGuard = new Table(Table::MAX_SIZE);
      $CompileGuard->build(200, "Access-Control-Allow-Origin: https://evil.example\r\nContent-Type: " . str_repeat('a', 129), 5, true, 16_384);

      // NUL-in-name key ambiguity guard
      $NulTable = new Table(Table::MAX_SIZE);
      $NulDec = new HPACK(Table::MAX_SIZE);
      $NulDec->decode($NulTable->encode([['date', "abc\x00def"]]), PHP_INT_MAX);
      $nulProbe = $NulDec->decode($NulTable->encode([["date\x00abc", 'def']]), PHP_INT_MAX);

      yield new Assertion(
         description: 'All SENSITIVE, HTTP::SECRET_HEADERS, *-bin, ACAO, and >128B fields stay safe across encode/build/compose/HPACK and NUL names never alias'
      )
         ->expect([
            $secMut,
            $tableAllNI,
            $hpackAllNI,
            $secDecoded,
            $hcMut,
            $SecDec->decode($hcBlock, PHP_INT_MAX),
            $SecTable->size,
            $CompileGuard->size,
            $secretLeakInCompiled,
            $SecBuild->memoHeader,
            $SecCompose->memoHeader,
            $SecCompose->grpcStamp,
            str_contains($bBin2, "\x10\x0bx-trace-bin"),
            $nulProbe,
         ])
         ->to->be([
            false,
            true,
            true,
            $sensitiveFields,
            false,
            $highCardFields,
            0,
            0,
            false,
            "\0",
            "\0",
            "\0",
            true,
            [["date\x00abc", 'def']],
         ])
         ->assert();

      // # 5. RFC 7541 §4.2 / §6.3 resize() + flush() + announce()
      $ResizeTable = new Table(Table::MAX_SIZE);
      $ResizeDec = new HPACK(Table::MAX_SIZE);
      $ResizeDec->decode($ResizeTable->encode($fields), PHP_INT_MAX);
      $sizeBeforeResize = $ResizeTable->size;

      // Two SETTINGS updates arrive before next header block: 2048 -> 0 -> 512
      $ResizeTable->resize(0);
      $ResizeTable->resize(512);
      $pendingBeforeFlush = $ResizeTable->pending;
      $targetBeforeFlush = $ResizeTable->target;
      $rMut = false;
      $afterResizeBlock = $ResizeTable->encode($fields, $rMut);
      $afterResizeDec = $ResizeDec->decode($afterResizeBlock, PHP_INT_MAX);

      // Explicit flush() on shrink to 0 clears table and disables indexing
      $ResizeTable->resize(0);
      $flushBytes = $ResizeTable->flush();
      $ResizeDec->decode($flushBytes, PHP_INT_MAX);
      $zeroMut = false;
      $zeroBlock = $ResizeTable->encode($fields, $zeroMut);
      $zeroDec = $ResizeDec->decode($zeroBlock, PHP_INT_MAX);

      // From active 0: 0 -> 2048 -> 0 -> 512 emits ONLY 512 (no redundant 0)
      $ResizeTable->resize(2048);
      $ResizeTable->resize(0);
      $ResizeTable->resize(512);
      $fromZeroFlush = $ResizeTable->flush();
      $ResizeDec->decode($fromZeroFlush, PHP_INT_MAX);

      // Initial pending constructor + static announce() helper
      $InitPending = new Table(Table::MAX_SIZE, pending: Table::MAX_SIZE);

      yield new Assertion(
         description: 'RFC 7541 §4.2 shrink-then-grow emits interval minimum + final target, 0->2048->0->512 emits only 512, and SETTINGS=0 disables indexing'
      )
         ->expect([
            $sizeBeforeResize > 0,
            $pendingBeforeFlush,
            $targetBeforeFlush,
            ord($afterResizeBlock[0]),
            $rMut,
            $afterResizeDec,
            $flushBytes,
            $ResizeTable->size,
            $zeroMut,
            $zeroDec,
            $fromZeroFlush,
            $ResizeTable->maximum,
            $InitPending->flush(),
            Table::announce(0, 2048),
            Table::announce(2048, 2048),
         ])
         ->to->be([
            true,
            0,
            512,
            0x20,
            true,
            $fields,
            "\x20",
            0,
            false,
            $fields,
            "\x3f\xe1\x03",
            512,
            "\x3f\xe1\x0f",
            "\x20\x3f\xe1\x0f",
            "\x3f\xe1\x0f",
         ])
         ->assert();

      // # 6. Integer/length boundaries (126..200), emit()/encode() tiny-table fallback for static & custom names,
      //      hop-by-hop stripping in parse() & compile(), 128-entry compiledMap cap,
      //      120-tick Date churn cap, and tiny-table FIFO eviction
      $Bound = new Table(Table::MAX_SIZE);
      $BoundDec = new HPACK(Table::MAX_SIZE);
      $valOk = true;
      foreach ([126, 127, 128, 129] as $len) {
         $v = str_repeat('q', $len);
         if ($BoundDec->decode($Bound->encode([['cache-control', $v]]), PHP_INT_MAX) !== [['cache-control', $v]]) {
            $valOk = false;
         }
         if ($BoundDec->decode($Bound->encode([['cache-control', $v]]), PHP_INT_MAX) !== [['cache-control', $v]]) {
            $valOk = false;
         }
      }
      $nameOk = true;
      foreach ([126, 127, 200] as $len) {
         $n = str_repeat('n', $len);
         if ($BoundDec->decode($Bound->encode([[$n, 'x']]), PHP_INT_MAX) !== [[$n, 'x']]) {
            $nameOk = false;
         }
      }

      // emit() tiny-table 0x40->0x00 fallback for static & custom names, AND encode() entry > maximum guard
      $TinyFallback = new Table(60);
      $TinyFallbackDec = new HPACK(60);
      $ccVal = str_repeat('c', 100);
      $xfoVal = str_repeat('f', 100);
      $tinyFbBlock = $TinyFallback->build(200, "Cache-Control: {$ccVal}\r\nX-Frame-Options: {$xfoVal}", 1, true, 16_384);
      $tinyFbDec1 = $TinyFallbackDec->decode($tinyFbBlock, PHP_INT_MAX);
      // Must NOT emit 0x40..0x7f incremental indexing (0x58 for cache-control, 0x40 for x-frame-options)
      $tinyFbNoIndex = str_contains($tinyFbBlock, "\x58") === false
         && str_contains($tinyFbBlock, "\x40\x0fx-frame-options") === false
         && str_contains($tinyFbBlock, "\x0f\x09")
         && str_contains($tinyFbBlock, "\x00\x0fx-frame-options")
         && $TinyFallback->size === 0;
      $tinyFbNext1 = $TinyFallbackDec->decode($TinyFallback->build(200, "Vary: accept\r\nServer: Bootgly", 2, true, 16_384), PHP_INT_MAX);
      $tinyFbNext2 = $TinyFallbackDec->decode($TinyFallback->build(200, "Vary: accept\r\nServer: Bootgly", 2, true, 16_384), PHP_INT_MAX);

      $TinyEnc = new Table(60);
      $TinyEncDec = new HPACK(60);
      $tinyEncMut = false;
      $tinyEncB1 = $TinyEnc->encode([['cache-control', $ccVal]], $tinyEncMut);
      $tinyEncOk = $tinyEncMut === false
         && str_contains($tinyEncB1, "\x58") === false
         && $TinyEnc->size === 0
         && $TinyEncDec->decode($tinyEncB1, PHP_INT_MAX) === [['cache-control', $ccVal]]
         && $TinyEncDec->decode($TinyEnc->encode([['server', 'Bootgly']]), PHP_INT_MAX) === [['server', 'Bootgly']];

      // Hop-by-hop stripping in BOTH parse() and compile()/build()
      $hopRaw = "Connection: keep-alive\r\nKeep-Alive: timeout=5\r\nProxy-Connection: keep-alive\r\nTE: trailers\r\nTransfer-Encoding: chunked\r\nUpgrade: h2c\r\nContent-Length: 5\r\nVary: a";
      $pKeep = Table::parse(200, $hopRaw, stripLength: false);
      $pStrip = Table::parse(200, $hopRaw, stripLength: true);
      $HopTable = new Table(Table::MAX_SIZE);
      $HopDec = new HPACK(Table::MAX_SIZE);
      $hopBuildDec = $HopDec->decode($HopTable->build(200, $hopRaw, 9, true, 16_384), PHP_INT_MAX);

      // 128-entry compiledMap cap (retry once if wall-clock second rolls mid-loop)
      $compiledCapCount = 0;
      for ($attempt = 0; $attempt < 2; $attempt++) {
         $secBefore = time();
         $CompiledProp->setValue(null, []);
         $CapComp = new Table(Table::MAX_SIZE);
         for ($i = 0; $i < 140; $i++) {
            $CapComp->build(200, "X-Cap-Header: v{$i}", 1, true, 16_384);
         }
         $compiledCapCount = count($CompiledProp->getValue(null));
         if (time() === $secBefore) {
            break;
         }
      }

      // 120-tick Date churn stays bounded <= 2048 B and <= 32 entries with 0 decode errors
      $Churn = new Table(Table::MAX_SIZE);
      $ChurnDec = new HPACK(Table::MAX_SIZE);
      $churnOk = true;
      for ($t = 0; $t < 120; $t++) {
         $hdr = "Server: Bootgly\r\nDate: Tue, 30 Dec 2026 12:" . sprintf('%02d:%02d', intdiv($t, 60), $t % 60) . " GMT\r\nContent-Type: text/plain";
         $b = $Churn->build(200, $hdr, 13, true, 16_384);
         $d = $ChurnDec->decode($b, PHP_INT_MAX);
         if ($d === null || $Churn->size > Table::MAX_SIZE) {
            $churnOk = false;
            break;
         }
      }
      $churnEntries = count($IndexProp->getValue($Churn));

      // Tiny 128 B table FIFO evicts -> repeated compose() always mutates -> grpcStamp stays "\0"
      $Small = new Table(128);
      $SmallDec = new HPACK(128);
      $rawHdr = "Server: Bootgly\r\nDate: Tue, 30 Dec 2026 12:00:00 GMT\r\nContent-Type: application/grpc";
      [$openSmall1, $trailSmall1] = $Small->compose(200, $rawHdr, true, 16_384, true);
      $smallOpenDec1 = $SmallDec->decode($openSmall1, PHP_INT_MAX);
      $smallTrailDec1 = $SmallDec->decode($trailSmall1, PHP_INT_MAX);
      [$openSmall2, $trailSmall2] = $Small->compose(200, $rawHdr, true, 16_384, true);
      $smallOpenDec2 = $SmallDec->decode($openSmall2, PHP_INT_MAX);
      $smallTrailDec2 = $SmallDec->decode($trailSmall2, PHP_INT_MAX);

      yield new Assertion(
         description: 'Boundary lengths, emit() tiny-table fallback, hop-by-hop stripping, compiledMap 128-cap, 120-tick Date churn, and tiny-table FIFO eviction hold'
      )
         ->expect([
            $valOk,
            $nameOk,
            $tinyFbNoIndex,
            $tinyFbDec1,
            $tinyFbNext1 === $tinyFbNext2 && $tinyFbNext1 !== null,
            $tinyEncOk,
            count($pKeep),
            count($pStrip),
            $hopBuildDec,
            $compiledCapCount,
            $churnOk,
            $churnEntries <= 32,
            $Small->size <= 128,
            $smallOpenDec1,
            $smallTrailDec1,
            $smallOpenDec2,
            $smallTrailDec2,
            $Small->grpcStamp,
         ])
         ->to->be([
            true,
            true,
            true,
            [[':status', '200'], ['cache-control', $ccVal], ['x-frame-options', $xfoVal], ['content-length', '1']],
            true,
            true,
            3,
            2,
            [[':status', '200'], ['vary', 'a'], ['content-length', '9']],
            128,
            true,
            true,
            true,
            $fields,
            [['grpc-status', '0']],
            $fields,
            [['grpc-status', '0']],
            "\0",
         ])
         ->assert();

      // # 7. Lazy memo arming, multi-route $memoExtra hits, freeze-when-full,
      //      primary vs secondary memo bounds, memo/stamp invalidation on insert/resize/flush,
      //      cache() >64B prefix & stamp() guards, and Redactable var_dump() with custom marker
      $Fast = new Table(Table::MAX_SIZE);
      $FastDec = new HPACK(Table::MAX_SIZE);
      $rawPlain = "Server: Bootgly\r\nDate: Tue, 30 Dec 2026 12:00:00 GMT\r\nContent-Type: text/plain; charset=UTF-8\r\nConnection: keep-alive";
      $rawJson = "Server: Bootgly\r\nDate: Tue, 30 Dec 2026 12:00:00 GMT\r\nContent-Type: application/json";
      $rawCss = "Server: Bootgly\r\nDate: Tue, 30 Dec 2026 12:00:00 GMT\r\nContent-Type: text/css";

      // 1st build() inserts -> lazy memo stays unarmed
      $b1 = $Fast->build(200, $rawPlain, 13, true, 16_384);
      $b1Dec = $FastDec->decode($b1, PHP_INT_MAX);
      $unarmedAfterFirst = $Fast->memoHeader === "\0";

      // 2nd build() has 0 mutations -> arms primary memo immediately
      $b2 = $Fast->build(200, $rawPlain, 13, true, 16_384);
      $b2Dec = $FastDec->decode($b2, PHP_INT_MAX);
      $memoDec = $FastDec->decode($Fast->memoBlock, PHP_INT_MAX);

      // Mixed shapes: insert JSON & gRPC, arm primary + $memoExtra, then verify invalidation on insert(), resize(), and flush()
      $FastDec->decode($Fast->build(200, $rawJson, 20, true, 16_384), PHP_INT_MAX);
      [$go1, $gt1] = $Fast->compose(200, $rawHdr, true, 16_384, true);
      $FastDec->decode($go1, PHP_INT_MAX);
      $FastDec->decode($gt1, PHP_INT_MAX);
      // Now all entries are in table; arm gRPC (primary+stamp), then JSON (demotes gRPC -> $memoExtra, clears grpcStamp), then plain (demotes JSON -> $memoExtra)
      [$go2, $gt2] = $Fast->compose(200, $rawHdr, true, 16_384, true);
      $FastDec->decode($go2, PHP_INT_MAX);
      $FastDec->decode($gt2, PHP_INT_MAX);
      $grpcArmed = $Fast->grpcStamp === $rawHdr && strlen($Fast->grpcOkBlock) === 1;
      $FastDec->decode($Fast->build(200, $rawJson, 20, true, 16_384), PHP_INT_MAX);
      $stampClearedOnCache = $Fast->grpcStamp === "\0";
      $FastDec->decode($Fast->build(200, $rawPlain, 13, true, 16_384), PHP_INT_MAX);
      $extraCount = count($ExtraProp->getValue($Fast));
      $extraReadyBeforeHits = $extraCount === 2 && $Fast->grpcOkBlock !== '';

      // O(1) $memoExtra hits BEFORE any error insert clears $memoExtra: JSON (same/diff size), gRPC 200, then 503 misses
      $jHitSame = $FastDec->decode($Fast->build(200, $rawJson, 20, true, 16_384), PHP_INT_MAX);
      $jHitBypassedCache = $Fast->memoHeader === $rawPlain && $Fast->grpcStamp === "\0";
      $jHitDiff = $FastDec->decode($Fast->build(200, $rawJson, 99, true, 16_384), PHP_INT_MAX);
      [$gHitO, $gHitT] = $Fast->compose(200, $rawHdr, true, 16_384, true);
      $gHitBypassedCache = $Fast->memoHeader === $rawPlain && $Fast->grpcStamp === "\0";
      $gHitOk = $FastDec->decode($gHitO, PHP_INT_MAX) === $fields && $FastDec->decode($gHitT, PHP_INT_MAX) === [['grpc-status', '0']];
      $j503Dec = $FastDec->decode($Fast->build(503, $rawJson, 20, true, 16_384), PHP_INT_MAX);
      $j503Ok = ($j503Dec[0] ?? null) === [':status', '503'];
      [$g503O, $g503T] = $Fast->compose(503, $rawHdr, true, 16_384, true);
      $g503Dec = $FastDec->decode($g503O, PHP_INT_MAX);
      $g503Ok = ($g503Dec[0] ?? null) === [':status', '503']
         && $FastDec->decode($g503T, PHP_INT_MAX) === [['grpc-status', '0']];

      // compose() with grpcOk=false must NOT return grpcOkBlock when header is in $memoExtra
      [$gErrOpen, $gErrTrail] = $Fast->compose(200, $rawHdr, true, 16_384, false, [['grpc-status', '5']]);
      $gErrOk = $FastDec->decode($gErrOpen, PHP_INT_MAX) === $fields
         && $FastDec->decode($gErrTrail, PHP_INT_MAX) === [['grpc-status', '5']];

      // Re-arm primary + grpcStamp + $memoExtra right before CSS insert() so insert() clearing grpcStamp is directly pinned
      $FastDec->decode($Fast->build(200, $rawPlain, 13, true, 16_384), PHP_INT_MAX);
      [$reO, $reT] = $Fast->compose(200, $rawHdr, true, 16_384, true);
      $FastDec->decode($reO, PHP_INT_MAX);
      $FastDec->decode($reT, PHP_INT_MAX);
      $armedBeforeCssInsert = $Fast->grpcStamp === $rawHdr
         && strlen($Fast->grpcOkBlock) === 1
         && count($ExtraProp->getValue($Fast)) === 1;

      // insert() (via new CSS content-type) MUST invalidate $memoExtra, $memoSize, $memoHeader, $memoBase, $memoBlock, $memoHeadersPrefix, $grpcStamp, $grpcOkBlock
      $FastDec->decode($Fast->build(200, $rawCss, 7, true, 16_384), PHP_INT_MAX);
      $clearedOnInsert = $armedBeforeCssInsert
         && $Fast->memoSize === -2
         && $Fast->memoHeader === "\0"
         && $Fast->memoBase === ''
         && $Fast->memoBlock === ''
         && $Fast->memoHeadersPrefix === ''
         && $Fast->grpcStamp === "\0"
         && $Fast->grpcOkBlock === ''
         && $ExtraProp->getValue($Fast) === []
         && $BytesProp->getValue($Fast) === 0;
      // Resending plain, json, and gRPC after insert() decodes strictly with 0 stale indices
      $postInsertOk = $FastDec->decode($Fast->build(200, $rawPlain, 13, true, 16_384), PHP_INT_MAX) !== null
         && $FastDec->decode($Fast->build(200, $rawJson, 20, true, 16_384), PHP_INT_MAX) !== null;
      [$piO, $piT] = $Fast->compose(200, $rawHdr, true, 16_384, true);
      $postInsertOk = $postInsertOk
         && $FastDec->decode($piO, PHP_INT_MAX) === $fields
         && $FastDec->decode($piT, PHP_INT_MAX) === [['grpc-status', '0']];

      // compose() when opening headers are already indexed ($headMutated=false) but trailer mutates ($trailMutated=true)
      $TrailMut = new Table(Table::MAX_SIZE);
      $TrailMut->build(200, $rawHdr, 1, true, 16_384); // inserts server/date/ct
      $TrailMut->compose(200, $rawHdr, true, 16_384, true); // $headMutated=false, $trailMutated=true!
      $unarmedOnTrailMut = $TrailMut->memoHeader === "\0" && $TrailMut->grpcStamp === "\0";

      // compose() when trailer is already indexed ($trailMutated=false) but opening headers mutate ($headMutated=true)
      $HeadMut = new Table(Table::MAX_SIZE);
      $HeadMut->index(); // inserts grpc-status: 0 only
      $HeadMut->compose(200, $rawHdr, true, 16_384, true); // $headMutated=true, $trailMutated=false!
      $unarmedOnHeadMut = $HeadMut->memoHeader === "\0" && $HeadMut->grpcStamp === "\0";

      // compose() with grpcOk=false twice in a row must NEVER arm grpcStamp
      $ErrOnly = new Table(Table::MAX_SIZE);
      $ErrOnly->compose(200, $rawHdr, true, 16_384, false, [['grpc-status', '5']]);
      $ErrOnly->compose(200, $rawHdr, true, 16_384, false, [['grpc-status', '5']]);
      $unarmedOnErrCompose = $ErrOnly->grpcStamp === "\0";

      // resize() clears armed grpcStamp and grpcOkBlock; emit() flushing a pending resize marks mutated so prefix is never memoized
      $ResizeStamp = new Table(Table::MAX_SIZE);
      $ResizeStamp->compose(200, $rawHdr, true, 16_384, true);
      $ResizeStamp->compose(200, $rawHdr, true, 16_384, true);
      $armedBeforeResize = $ResizeStamp->grpcStamp === $rawHdr && strlen($ResizeStamp->grpcOkBlock) === 1;
      $ResizeStamp->resize(512);
      $stampClearedOnResize = $armedBeforeResize
         && $ResizeStamp->grpcStamp === "\0"
         && $ResizeStamp->grpcOkBlock === '';
      $FlushMut = new Table(Table::MAX_SIZE);
      $FlushMut->build(200, $rawPlain, 13, true, 16_384);
      $FlushMut->resize(512);
      $flushMutBlock = $FlushMut->build(200, $rawPlain, 13, true, 16_384);
      $unarmedOnFlushMut = str_starts_with($flushMutBlock, "\x3f\xe1\x03")
         && $FlushMut->memoHeader === "\0";

      // compose() when header is in $memoExtra but $grpcOkBlock === '' must NOT return empty trailer
      $NoGrpcBlock = new Table(Table::MAX_SIZE);
      $NoGrpcDec = new HPACK(Table::MAX_SIZE);
      $NoGrpcDec->decode($NoGrpcBlock->build(200, $rawHdr, 1, true, 16_384), PHP_INT_MAX);
      $NoGrpcDec->decode($NoGrpcBlock->build(200, $rawHdr, 1, true, 16_384), PHP_INT_MAX); // primary = rawHdr
      $NoGrpcDec->decode($NoGrpcBlock->build(200, $rawPlain, 1, true, 16_384), PHP_INT_MAX); // inserts plain -> clears
      $NoGrpcDec->decode($NoGrpcBlock->build(200, $rawHdr, 1, true, 16_384), PHP_INT_MAX); // primary = rawHdr
      $NoGrpcDec->decode($NoGrpcBlock->build(200, $rawPlain, 1, true, 16_384), PHP_INT_MAX); // demotes rawHdr to $memoExtra; grpcOkBlock === ''
      [$ngO, $ngT] = $NoGrpcBlock->compose(200, $rawHdr, true, 16_384, true);
      $noGrpcBlockOk = $NoGrpcDec->decode($ngO, PHP_INT_MAX) === $fields
         && $NoGrpcDec->decode($ngT, PHP_INT_MAX) === [['grpc-status', '0']];

      // resize() AND flush() invalidate $memoExtra, $memoBytes, $memoSize, $memoBase, $memoBlock, $memoHeadersPrefix, $grpcStamp, and $grpcOkBlock
      $InvRF = new Table(Table::MAX_SIZE);
      $InvRF->cache(200, $rawPlain, 13, "\x88", "\x88", true);
      $InvRF->cache(200, $rawJson, 20, "\x88", "\x88", true);
      $hadExtraBeforeRF = count($ExtraProp->getValue($InvRF)) === 1 && $BytesProp->getValue($InvRF) > 0;
      $InvRF->resize(512);
      $clearedOnResize = $ExtraProp->getValue($InvRF) === []
         && $BytesProp->getValue($InvRF) === 0
         && $InvRF->memoSize === -2
         && $InvRF->memoBase === ''
         && $InvRF->memoBlock === ''
         && $InvRF->memoHeadersPrefix === '';
      // Arm memo + grpcStamp + $memoExtra on pending-resize table to test flush() invalidation independently
      $InvRF->cache(200, $rawPlain, 13, "\x88", "\x88", true);
      $InvRF->cache(200, $rawHdr, -1, "\x88", "\x88", true);
      $InvRF->stamp("\xbe");
      $armedBeforeFlush = $InvRF->grpcStamp === $rawHdr
         && $InvRF->grpcOkBlock === "\xbe"
         && $InvRF->memoHeadersPrefix !== ''
         && count($ExtraProp->getValue($InvRF)) === 1;
      $InvRF->flush();
      $clearedOnFlush = $armedBeforeFlush
         && $ExtraProp->getValue($InvRF) === []
         && $BytesProp->getValue($InvRF) === 0
         && $InvRF->memoSize === -2
         && $InvRF->memoBase === ''
         && $InvRF->memoBlock === ''
         && $InvRF->memoHeadersPrefix === ''
         && $InvRF->grpcStamp === "\0"
         && $InvRF->grpcOkBlock === '';

      // cache() >64B prefix accuracy + stamp() guard checks
      $BigCache = new Table(Table::MAX_SIZE);
      $block100 = str_repeat("\x88", 100);
      $BigCache->cache(200, $rawPlain, 1, $block100, $block100, true);
      $bigPrefixOk = $BigCache->memoHeadersPrefix === pack('NC', (100 << 8) | 0x01, 0x04);

      $StampGuard = new Table(Table::MAX_SIZE);
      $StampGuard->stamp("\xbe"); // memoHeader === "\0"
      $sg1 = $StampGuard->grpcStamp === "\0";
      $StampGuard->cache(201, $rawHdr, -1, "\x88", "\x88", true);
      $StampGuard->stamp("\xbe"); // memoCode !== 200
      $sg2 = $StampGuard->grpcStamp === "\0";
      $StampGuard->cache(200, $rawHdr, 5, "\x88", "\x88", true);
      $StampGuard->stamp("\xbe"); // memoSize !== -1
      $sg3 = $StampGuard->grpcStamp === "\0";
      $StampGuard->cache(200, $rawHdr, -1, "\x88", "\x88", false);
      $StampGuard->stamp("\xbe"); // memoHeadersPrefix === ''
      $sg4 = $StampGuard->grpcStamp === "\0";
      $StampGuard->cache(200, $rawHdr, -1, "\x88", "\x88", true);
      $StampGuard->stamp("\xbe\xbf"); // strlen !== 1
      $sg5 = $StampGuard->grpcStamp === "\0";
      $stampGuardsOk = $sg1 && $sg2 && $sg3 && $sg4 && $sg5;

      // Unified 16-entry freeze-when-full, 12+ rotating shared ETags,
      // $memoBytes exact key+base decrement on re-promotion, frozen compose() guard with size: -1,
      // compose() >512 B retaining $memoHeadersPrefix, and strict unified 2,560 B key+base cap
      $Freeze = new Table(Table::MAX_SIZE);
      for ($i = 0; $i < 18; $i++) {
         $Freeze->cache(200, "X-E: {$i}", 1, "\x88", "\x88", true);
      }
      $freezeKeys = array_keys($ExtraProp->getValue($Freeze));
      $freezeOk = count($freezeKeys) === 16
         && $freezeKeys[0] === "200\x00X-E: 0"
         && $Freeze->memoHeader === 'X-E: 16';

      // Shared ($compiledMap) 12 rotating ETags fit, and 18 compact shared ETags freeze at 16 (retry across second rollover)
      $shared12EtagsFit = false;
      $shared18FreezeOk = false;
      for ($attempt = 0; $attempt < 2; $attempt++) {
         $secBefore = time();
         $Etag12T = new Table(Table::MAX_SIZE);
         $Etag12Dec = new HPACK(Table::MAX_SIZE);
         for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < 12; $i++) {
               $Etag12Dec->decode($Etag12T->build(200, "ETag: \"v1-{$i}\"\r\nContent-Type: text/plain", 5, true, 16_384), PHP_INT_MAX);
            }
         }
         $Etag18T = new Table(Table::MAX_SIZE);
         $Etag18Dec = new HPACK(Table::MAX_SIZE);
         for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < 18; $i++) {
               $Etag18Dec->decode($Etag18T->build(200, "ETag: \"s{$i}\"\r\nContent-Type: text/plain", 5, true, 16_384), PHP_INT_MAX);
            }
         }
         if (time() === $secBefore || $attempt === 1) {
            $shared12EtagsFit = count($ExtraProp->getValue($Etag12T)) === 11
               && $BytesProp->getValue($Etag12T) <= 2560;
            $shared18FreezeOk = count($ExtraProp->getValue($Etag18T)) === 16
               && $BytesProp->getValue($Etag18T) <= 2560;
            break;
         }
      }

      // Exact $memoBytes key+base decrement on re-promotion out of $memoExtra
      $Reprom = new Table(Table::MAX_SIZE);
      $Reprom->cache(200, 'X-A: 1', 1, 'aaaa', 'aaaa', true);
      $Reprom->cache(200, 'X-B: 2', 1, 'bbbbbb', 'bbbbbb', true); // demotes X-A (10 + 4 = 14 B)
      $Reprom->cache(200, 'X-C: 3', 1, 'cc', 'cc', true);         // demotes X-B (10 + 6 = 16 B) -> total 30 B
      $bytesBeforeReprom = $BytesProp->getValue($Reprom);
      $Reprom->cache(200, 'X-A: 1', 1, 'aaaa', 'aaaa', true);     // demotes X-C (10 + 2 = 12 B) & unsets X-A (-14 B) -> 28 B
      $repromBytesExact = $bytesBeforeReprom === 30
         && $BytesProp->getValue($Reprom) === 28
         && count($ExtraProp->getValue($Reprom)) === 2;

      // compose() when $memoExtra is full with frozen gRPC primary (size: -1) must NOT arm grpcStamp for a rejected header
      $Freeze2 = new Table(Table::MAX_SIZE);
      $Freeze2->compose(200, $rawHdr, true, 16_384, true); // inserts server/date/ct/grpc-status
      $rawHdrAlt = "{$rawHdr}\r\nX-Alt: 1";
      for ($i = 0; $i < 17; $i++) {
         $Freeze2->cache(200, "X-Tag: t{$i}", -1, "\x88", "\x88", true);
      }
      // $memoExtra now has 16 entries (t0..t15) and primary is t16 (size: -1) -> frozen!
      $Freeze2->compose(200, $rawHdrAlt, true, 16_384, true);
      $freezeComposeNoStamp = $Freeze2->grpcStamp === "\0" && $Freeze2->memoHeader === 'X-Tag: t16';

      // Primary memo allows <= 2048 B, omits duplicate $memoBlock when $size >= 0 && strlen($base) > 512
      // (while $size === -1 retains $memoBlock & $memoHeadersPrefix for compose()),
      // demotes ~700 B CSP pairs (key+base <= 2560 B), unconditionally clears $memoExtra (even when full)
      // on large >2560 B primaries via build(), and enforces strict key+base <= 2560 B under burst attacks
      $hdr700a = 'Content-Security-Policy: ' . str_repeat('a', 680);
      $hdr700b = 'Content-Security-Policy: ' . str_repeat('b', 680);
      $primaryAccepts700 = false;
      $two700Demoted = false;
      for ($attempt = 0; $attempt < 2; $attempt++) {
         $secBefore = time();
         $MemCap = new Table(Table::MAX_SIZE);
         $MemCap->build(200, $hdr700a, 0, true, 16_384);
         $MemCap->build(200, $hdr700a, 0, true, 16_384);
         $p700 = $MemCap->memoHeader === $hdr700a
            && $MemCap->memoSize === -1
            && $MemCap->memoBlock === '';
         $MemCap->build(200, $hdr700b, 0, true, 16_384);
         $d700 = $MemCap->memoHeader === $hdr700b
            && count($ExtraProp->getValue($MemCap)) === 1
            && $BytesProp->getValue($MemCap) <= 2560;
         if (time() === $secBefore || $attempt === 1) {
            $primaryAccepts700 = $p700;
            $two700Demoted = $d700;
            break;
         }
      }

      // size: -1 (compose()) with >512 B base MUST keep $memoBlock and $memoHeadersPrefix
      $BigCompose = new Table(Table::MAX_SIZE);
      $b600 = str_repeat("\x88", 600);
      $BigCompose->cache(200, $hdr700a, -1, $b600, $b600, true);
      $composeLargeKeepsPrefix = $BigCompose->memoSize === -1
         && $BigCompose->memoBlock === $b600
         && $BigCompose->memoHeadersPrefix !== '';

      // Burst-order attack via build(): 17x ~2 KB whitespace-padded headers with tiny compressed $base
      // must charge key+base unconditionally (max 1 entry, <= 2560 B), and 17x SecureHeaders+ETag <= 4 entries
      $BurstWs = new Table(Table::MAX_SIZE);
      for ($i = 0; $i < 17; $i++) {
         $wsHdr = 'Cache-Control: ' . str_repeat(' ', 1950) . "max-age=60\r\nETag: \"w{$i}\"";
         $BurstWs->build(200, $wsHdr, 5, true, 16_384);
         $BurstWs->build(200, $wsHdr, 5, true, 16_384);
      }
      $wsExtra = $ExtraProp->getValue($BurstWs);
      $wsExactSum = 0;
      foreach ($wsExtra as $k => $v) {
         $wsExactSum += strlen($k) + strlen($v);
      }
      $burstWsBounded = count($wsExtra) <= 1
         && $BytesProp->getValue($BurstWs) <= 2560
         && $BytesProp->getValue($BurstWs) === $wsExactSum;

      $SecBurst = new Table(Table::MAX_SIZE);
      $secBase = "Server: Bootgly\r\nContent-Type: text/html; charset=UTF-8\r\n"
         . "Strict-Transport-Security: max-age=31536000; includeSubDomains\r\n"
         . "X-Content-Type-Options: nosniff\r\nX-Frame-Options: DENY\r\n"
         . "Referrer-Policy: strict-origin-when-cross-origin\r\n"
         . 'Content-Security-Policy: ' . str_repeat('s', 340);
      for ($i = 0; $i < 17; $i++) {
         $sHdr = "{$secBase}\r\nETag: \"sec-{$i}\"";
         $SecBurst->build(200, $sHdr, 5, true, 16_384);
         $SecBurst->build(200, $sHdr, 5, true, 16_384);
      }
      $burstSecBounded = count($ExtraProp->getValue($SecBurst)) <= 4
         && $BytesProp->getValue($SecBurst) <= 2560;

      // Full $memoExtra (16 entries) followed by a large (>2560 B header+base) primary via build() MUST clear $memoExtra
      $FullClear = new Table(Table::MAX_SIZE);
      for ($i = 0; $i < 18; $i++) {
         $FullClear->cache(200, "X-S: {$i}", 1, "\x88", "\x88", true);
      }
      $hadFullExtra = count($ExtraProp->getValue($FullClear)) === 16;
      $hdrLoc1850 = 'Location: https://example.com/' . str_repeat('p', 1820);
      $FullClear->build(301, $hdrLoc1850, 0, true, 16_384);
      $largeBuildClearsFullExtra = $hadFullExtra
         && $ExtraProp->getValue($FullClear) === []
         && $BytesProp->getValue($FullClear) === 0
         && $FullClear->memoHeader === $hdrLoc1850
         && $FullClear->memoBlock === '';
      $hdrLoc1850b = 'Location: https://example.com/' . str_repeat('q', 1820);
      $FullClear->build(301, $hdrLoc1850b, 0, true, 16_384);
      $overBudgetNeverDemoted = $FullClear->memoHeader === $hdrLoc1850b
         && $ExtraProp->getValue($FullClear) === []
         && $BytesProp->getValue($FullClear) === 0;

      // Direct cache() rejects oversized $header (>2048), $base (>2112), AND $block (>2144)
      $MemCapHuge = new Table(Table::MAX_SIZE);
      $MemCapHuge->cache(301, 'Location: /' . str_repeat('x', 2100), 0, "\x88", "\x88", true);
      $MemCapHuge->cache(301, 'Location: /ok', 0, str_repeat("\x88", 2200), "\x88", true);
      $MemCapHuge->cache(301, 'Location: /ok', 0, "\x88", str_repeat("\x88", 2200), true);
      $rejectOver2048 = $MemCapHuge->memoHeader === "\0" && $ExtraProp->getValue($MemCapHuge) === [];

      // Exact MEMO_EXTRA_BYTES = 2560 boundary: "200\x00X-Cap: N" (12 B) + 500 B base = 512 B -> 5 entries = 2,560 B exact
      $MemCapExtra = new Table(Table::MAX_SIZE);
      for ($i = 0; $i < 10; $i++) {
         $MemCapExtra->cache(200, "X-Cap: {$i}", 1, str_repeat("\x88", 500), str_repeat("\x88", 500), true);
      }
      $byteCapOk = $BytesProp->getValue($MemCapExtra) === 2560
         && count($ExtraProp->getValue($MemCapExtra)) === 5;

      // Redactable var_dump() masks custom non-indexed marker in primary memo, grpcStamp, AND $memoExtra
      $DumpT = new Table(Table::MAX_SIZE);
      $markerHdr = "X-Marker: leak-probe-999\r\nContent-Type: application/grpc";
      $markerExtra = "X-Marker: leak-extra-888\r\nContent-Type: text/plain";
      $DumpT->build(200, $markerExtra, 1, true, 16_384);
      $DumpT->build(200, $markerExtra, 1, true, 16_384); // primary = markerExtra
      $DumpT->compose(200, $markerHdr, true, 16_384, true); // inserts application/grpc + grpc-status: 0 -> clears
      $DumpT->build(200, $markerExtra, 1, true, 16_384); // primary = markerExtra
      $DumpT->compose(200, $markerHdr, true, 16_384, true); // demotes markerExtra -> $memoExtra, primary+stamp = markerHdr
      ob_start();
      var_dump($DumpT);
      $dumpOut = (string) ob_get_clean();
      $dumpRedacted = $DumpT->grpcStamp === $markerHdr
         && count($ExtraProp->getValue($DumpT)) === 1
         && str_contains($DumpT->memoBase, 'leak-probe-999')
         && str_contains($dumpOut, 'leak-probe-999') === false
         && str_contains($dumpOut, 'leak-extra-888') === false
         && str_contains($dumpOut, 'application/grpc') === false;

      yield new Assertion(
         description: 'Lazy memo, $memoExtra hits/freeze/caps, insert/resize/flush invalidation, cache >64B prefix, stamp guards, and Redactable masking hold'
      )
         ->expect([
            'unarmedAfterFirst' => $unarmedAfterFirst,
            'b1Dec' => $b1Dec === [[':status', '200'], ['server', 'Bootgly'], ['date', 'Tue, 30 Dec 2026 12:00:00 GMT'], ['content-type', 'text/plain; charset=UTF-8'], ['content-length', '13']],
            'b2Dec' => $b2Dec === $b1Dec && $memoDec === $b1Dec,
            'smaller' => strlen($Fast->memoBlock) < strlen($b1) && $Fast->memoHeadersPrefix !== '',
            'grpcArmed' => $grpcArmed,
            'stampClearedOnCache' => $stampClearedOnCache,
            'extraReadyBeforeHits' => $extraReadyBeforeHits,
            'gErrOk' => $gErrOk,
            'jHitSame' => $jHitSame === [[':status', '200'], ['server', 'Bootgly'], ['date', 'Tue, 30 Dec 2026 12:00:00 GMT'], ['content-type', 'application/json'], ['content-length', '20']],
            'jHitBypassedCache' => $jHitBypassedCache,
            'jHitDiff' => $jHitDiff === [[':status', '200'], ['server', 'Bootgly'], ['date', 'Tue, 30 Dec 2026 12:00:00 GMT'], ['content-type', 'application/json'], ['content-length', '99']],
            'j503Ok' => $j503Ok,
            'gHitBypassedCache' => $gHitBypassedCache,
            'gHitOk' => $gHitOk,
            'g503Ok' => $g503Ok,
            'clearedOnInsert' => $clearedOnInsert,
            'postInsertOk' => $postInsertOk,
            'unarmedOnTrailMut' => $unarmedOnTrailMut,
            'unarmedOnHeadMut' => $unarmedOnHeadMut,
            'unarmedOnErrCompose' => $unarmedOnErrCompose,
            'stampClearedOnResize' => $stampClearedOnResize,
            'unarmedOnFlushMut' => $unarmedOnFlushMut,
            'noGrpcBlockOk' => $noGrpcBlockOk,
            'hadExtraBeforeRF' => $hadExtraBeforeRF,
            'clearedOnResize' => $clearedOnResize,
            'clearedOnFlush' => $clearedOnFlush,
            'bigPrefixOk' => $bigPrefixOk,
            'stampGuardsOk' => $stampGuardsOk,
            'freezeOk' => $freezeOk,
            'shared12EtagsFit' => $shared12EtagsFit,
            'shared18FreezeOk' => $shared18FreezeOk,
            'repromBytesExact' => $repromBytesExact,
            'freezeComposeNoStamp' => $freezeComposeNoStamp,
            'primaryAccepts700' => $primaryAccepts700,
            'two700Demoted' => $two700Demoted,
            'composeLargeKeepsPrefix' => $composeLargeKeepsPrefix,
            'burstWsBounded' => $burstWsBounded,
            'burstSecBounded' => $burstSecBounded,
            'largeBuildClearsFullExtra' => $largeBuildClearsFullExtra,
            'overBudgetNeverDemoted' => $overBudgetNeverDemoted,
            'rejectOver2048' => $rejectOver2048,
            'byteCapOk' => $byteCapOk,
            'dumpRedacted' => $dumpRedacted,
         ])
         ->to->be(array_fill_keys([
            'unarmedAfterFirst', 'b1Dec', 'b2Dec', 'smaller', 'grpcArmed', 'stampClearedOnCache',
            'extraReadyBeforeHits', 'gErrOk', 'jHitSame', 'jHitBypassedCache', 'jHitDiff', 'j503Ok', 'gHitBypassedCache', 'gHitOk', 'g503Ok', 'clearedOnInsert', 'postInsertOk',
            'unarmedOnTrailMut', 'unarmedOnHeadMut', 'unarmedOnErrCompose', 'stampClearedOnResize', 'unarmedOnFlushMut',
            'noGrpcBlockOk', 'hadExtraBeforeRF', 'clearedOnResize', 'clearedOnFlush',
            'bigPrefixOk', 'stampGuardsOk', 'freezeOk', 'shared12EtagsFit', 'shared18FreezeOk', 'repromBytesExact', 'freezeComposeNoStamp',
            'primaryAccepts700', 'two700Demoted', 'composeLargeKeepsPrefix', 'burstWsBounded', 'burstSecBounded', 'largeBuildClearsFullExtra',
            'overBudgetNeverDemoted', 'rejectOver2048', 'byteCapOk', 'dumpRedacted',
         ], true))
         ->assert();
      }
      finally {
         $CompiledProp->setValue(null, $oldCompiledMap);
         $CompiledSecProp->setValue(null, $oldCompiledSec);
      }
   })
);
