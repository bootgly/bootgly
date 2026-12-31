<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit;


use const PHP_INT_MAX;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function array_keys;
use function chr;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function gc_collect_cycles;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function hrtime;
use function is_int;
use function is_resource;
use function memory_get_usage;
use function ob_get_clean;
use function ob_start;
use function ord;
use function pack;
use function print_r;
use function str_contains;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function time;
use function unpack;
use function var_dump;
use Closure;
use Generator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Phase 4A (`v1.5.3`) — Core HTTP/2 Hot-Path Optimizations:
 * - (A) `HPACK::expand()` vs `decode()` classification parity across all 61
 *   static entries, dynamic indexing/eviction/overflow lockstep, literal forms,
 *   `:path` memo hit/miss/CTL/cross-sync, header & method validation,
 *   `HPACK` subclass `decode()` fallback, and `#[Secret]` redaction;
 * - (B) `Decoder_HTTP2` `watch()`/`expire()` guards and reused `$Timer`
 *   closure across 20 concurrent streams, out-of-order completion, lowered
 *   `maxRequestWallTime`, `idleDeadline > 0`, pipelined vs frame-0 expiry, and
 *   refcount destruction after `disconnect()` and `fail()` (`gc_disable()`);
 * - (C) `Encoder_HTTP2` 1-frame prefix cache (`$cachedHeaders`/`$cachedData`/
 *   `$cachedEndHeaders`) across distinct stream IDs, cacheable miss
 *   invalidation, non-cacheable isolation, `HEAD`/empty isolation, and
 *   non-empty `$outbox` prepending;
 * - (D) `Ownership::$liveLifetimes` O(1) fast path for sync `Stream::close()`,
 *   attach/detach tombstone retention, and non-closed `Stream` close;
 * - (E) `Request::adopt()` & `Header::adopt()` overwriting dirty state;
 * - (F) Strict SemVer PATCH BC: every new symbol is strictly `private`.
 */
return new Test(
   description: 'Phase 4A: HTTP/2 HPACK expand/classify, deadline watch/expire/Timer reuse, Encoder_HTTP2 prefix cache, Ownership fast path, adopt(), and PATCH BC',
   test: new Assertions(Case: function (): Generator {
      // ! Save every static/global touched by this suite
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMaxPending = TCP_Server_CLI::$maxPendingBytes;
      $oldMaxWorkerPending = TCP_Server_CLI::$maxWorkerPendingBytes;
      $OldHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $OldResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
      $oldAllowedHosts = Request::$allowedHosts;
      $oldMaxStreams = Decoder_HTTP2::$streams;
      $oldWallTime = Decoder_HTTP2::$maxRequestWallTime;
      $oldResets = Decoder_HTTP2::$resets;
      $gcWasEnabled = gc_enabled();

      $ScopesProp = new ReflectionProperty(Ownership::class, 'Scopes');
      $LiveLifetimesProp = new ReflectionProperty(Ownership::class, 'liveLifetimes');
      $OldScopes = $ScopesProp->getValue(null);
      $oldLiveLifetimes = $LiveLifetimesProp->getValue(null);

      $SweeperProp = new ReflectionProperty(Connections::class, 'Sweeper');
      $SweepProp = new ReflectionProperty(Connections::class, 'sweep');
      $OldSweeper = $SweeperProp->getValue(null);
      $oldSweep = $SweepProp->getValue(null);
      $Select = null;

      $EncProps = [];
      $oldEnc = [];
      foreach (['cachedCode', 'cachedHeader', 'cachedSize', 'cachedBlock', 'cachedHeaders', 'cachedData', 'cachedEndHeaders', 'cachedSecond', 'cachedBlocks'] as $prop) {
         $EncProps[$prop] = new ReflectionProperty(Encoder_HTTP2::class, $prop);
         $oldEnc[$prop] = $EncProps[$prop]->getValue(null);
      }

      $resetEncoderCache = static function () use ($EncProps): void {
         $EncProps['cachedCode']->setValue(null, 0);
         $EncProps['cachedHeader']->setValue(null, '');
         $EncProps['cachedSize']->setValue(null, null);
         $EncProps['cachedBlock']->setValue(null, '');
         $EncProps['cachedHeaders']->setValue(null, '');
         $EncProps['cachedData']->setValue(null, '');
         $EncProps['cachedEndHeaders']->setValue(null, '');
         $EncProps['cachedSecond']->setValue(null, 0);
         $EncProps['cachedBlocks']->setValue(null, []);
      };

      $Expand = Closure::bind(
         static fn (): Closure => HPACK::expand(...),
         null,
         HPACK::class
      )();
      $Classify = Closure::bind(
         static fn (): Closure => HPACK::classify(...),
         null,
         HPACK::class
      )();
      $Insert = Closure::bind(
         static function (HPACK $HPACK, array $entry): void {
            $HPACK->insert($entry);
         },
         null,
         HPACK::class
      );
      $EstimateHPACK = Closure::bind(
         static fn (int $limit): int => Decoder_HTTP2::estimate($limit),
         null,
         Decoder_HTTP2::class
      );
      $ReadDynamic = Closure::bind(static fn (HPACK $HPACK): array => $HPACK->dynamic, null, HPACK::class);
      $ReadClassified = Closure::bind(static fn (HPACK $HPACK): array => $HPACK->classified, null, HPACK::class);
      $ReadPathEntry = Closure::bind(static fn (HPACK $HPACK): array => $HPACK->pathEntry, null, HPACK::class);
      $ReadCoded = Closure::bind(static fn (HPACK $HPACK): string => $HPACK->coded, null, HPACK::class);
      $ReadPlain = Closure::bind(static fn (HPACK $HPACK): string => $HPACK->plain, null, HPACK::class);

      $Huffman = static function (string $plain): string {
         $coded = '';
         $buffer = 0;
         $bits = 0;
         for ($index = 0, $size = strlen($plain); $index < $size; $index++) {
            $symbol = ord($plain[$index]);
            $buffer = ($buffer << Huffman::LENGTHS[$symbol]) | Huffman::CODES[$symbol];
            $bits += Huffman::LENGTHS[$symbol];
            while ($bits >= 8) {
               $bits -= 8;
               $coded .= chr(($buffer >> $bits) & 0xff);
            }
            $buffer &= (1 << $bits) - 1;
         }
         if ($bits > 0) {
            $coded .= chr((($buffer << (8 - $bits)) | ((1 << (8 - $bits)) - 1)) & 0xff);
         }

         return $coded;
      };

      $writeInt = static function (int $value, int $prefix, int $first): string {
         $mask = (1 << $prefix) - 1;
         if ($value < $mask) {
            return chr(($first | $value) & 0xff);
         }
         $out = chr(($first | $mask) & 0xff);
         $value -= $mask;
         while ($value >= 0x80) {
            $out .= chr(($value & 0x7f) | 0x80);
            $value >>= 7;
         }
         $out .= chr($value & 0xff);

         return $out;
      };

      $parseFrames = static function (string $wire): array {
         $frames = [];
         $offset = 0;
         $len = strlen($wire);
         while ($len - $offset >= 9) {
            $plen = (ord($wire[$offset]) << 16) | (ord($wire[$offset + 1]) << 8) | ord($wire[$offset + 2]);
            $type = ord($wire[$offset + 3]);
            $flags = ord($wire[$offset + 4]);
            $sid = ((ord($wire[$offset + 5]) & 0x7f) << 24)
               | (ord($wire[$offset + 6]) << 16)
               | (ord($wire[$offset + 7]) << 8)
               | ord($wire[$offset + 8]);
            if ($len - $offset < 9 + $plen) {
               break;
            }
            $frames[] = [
               'len' => $plen,
               'type' => $type,
               'flags' => $flags,
               'stream' => $sid,
               'payload' => substr($wire, $offset + 9, $plen),
            ];
            $offset += 9 + $plen;
         }

         return [$frames, $offset === $len];
      };

      $Sockets = [];
      $Connections = [];
      $portSeq = 55300;
      $makePair = static function () use (&$Sockets, &$Connections, &$portSeq): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[0];
         $Sockets[] = $Pair[1];
         $Conn = new Connection($Pair[0], '127.0.0.1', ++$portSeq);
         $Connections[] = $Conn;

         return [$Conn, $Pair[0], $Pair[1]];
      };

      $makeSelect = static function (): array {
         $Select = (new ReflectionClass(Select::class))->newInstanceWithoutConstructor();
         $Timers = new Timers;
         (new ReflectionProperty(Select::class, 'Timers'))->setValue($Select, $Timers);

         return [$Select, $Timers];
      };

      try {
         TCP_Server_CLI::$context = [];
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         TCP_Server_CLI::$Encoder = null;
         Request::$allowedHosts = [];
         Decoder_HTTP2::$streams = 128;
         Decoder_HTTP2::$maxRequestWallTime = 300;
         Decoder_HTTP2::$resets = 256;

         // ====================================================================
         // (A) HPACK expand() vs decode() parity, dynamic lockstep, memo,
         //     validation, subclass fallback, and #[Secret] redaction
         // ====================================================================
         $H1 = new HPACK;
         $H2 = new HPACK;
         $staticMismatches = [];
         for ($i = 1; $i <= 61; $i++) {
            $blk = chr(0x80 | $i);
            $dec = $H1->decode($blk, PHP_INT_MAX);
            $exp = $Expand($H2, $blk, PHP_INT_MAX);
            if ($dec === null || $exp === null || count($dec) !== 1 || count($exp) !== 1) {
               $staticMismatches[] = "null:{$i}";
               continue;
            }
            $expectedClass = $Classify($dec[0][0], $dec[0][1]);
            if ($exp[0] !== [$dec[0][0], $dec[0][1], $expectedClass] || $H1->total !== $H2->total) {
               $staticMismatches[] = "mismatch:{$i}";
            }
         }
         // Verify specific static classes explicitly
         $s1 = $Expand(new HPACK, chr(0x80 | 1), PHP_INT_MAX);
         $s2 = $Expand(new HPACK, chr(0x80 | 2), PHP_INT_MAX);
         $s4 = $Expand(new HPACK, chr(0x80 | 4), PHP_INT_MAX);
         $s6 = $Expand(new HPACK, chr(0x80 | 6), PHP_INT_MAX);
         $s8 = $Expand(new HPACK, chr(0x80 | 8), PHP_INT_MAX);
         $s28 = $Expand(new HPACK, chr(0x80 | 28), PHP_INT_MAX);
         $s57 = $Expand(new HPACK, chr(0x80 | 57), PHP_INT_MAX);
         $staticClassesExact = $s1 !== null && $s1[0][2] === 6
            && $s2 !== null && $s2[0][2] === 3
            && $s4 !== null && $s4[0][2] === 5
            && $s6 !== null && $s6[0][2] === 4
            && $s8 !== null && $s8[0][2] === 0
            && $s28 !== null && $s28[0][2] === 2
            && $s57 !== null && $s57[0][2] === 0;

         // Single-table invariant: dynamic indexing, store() eviction, resize, overflow, and decode()<->expand() migration (R1-PERF-1 / R1-TP-2)
         $HDyn = new HPACK(256);
         $dynBlock = $writeInt(0, 6, 0x40) . "\x03x-a\x03one"
            . $writeInt(0, 6, 0x40) . "\x03x-b\x03two"
            . $writeInt(28, 6, 0x40) . "\x0242"
            . $writeInt(57, 6, 0x40) . "\x07chunked";
         $dynOut = $Expand($HDyn, $dynBlock, PHP_INT_MAX);
         $dynSingleTableAfterInsert = $ReadDynamic($HDyn) === []
            && count($ReadClassified($HDyn)) === 4;
         // Dynamic indexed lookup (62 = newest = transfer-encoding -> class 0; 63 = content-length -> class 2)
         $dynIdx = $Expand($HDyn, chr(0x80 | 62) . chr(0x80 | 63), PHP_INT_MAX);
         $dynIdxClasses = $dynIdx !== null && $dynIdx[0] === ['transfer-encoding', 'chunked', 0]
            && $dynIdx[1] === ['content-length', '42', 2];
         // Literal using dynamic name index (63 = content-length -> value '99')
         $dynLit = $Expand($HDyn, $writeInt(63, 4, 0x00) . "\x0299", PHP_INT_MAX);
         $dynLitExact = $dynLit !== null && $dynLit[0] === ['content-length', '99', 2];
         // Resize eviction on $classified keeps single-table invariant and evicts oldest-first FIFO (R2-TP-2)
         $HDyn->resize(100);
         $singleTableAfterResize = $ReadDynamic($HDyn) === []
            && count($ReadClassified($HDyn)) === 1
            && $Expand($HDyn, chr(0x80 | 62), PHP_INT_MAX) === [['transfer-encoding', 'chunked', 0]]
            && $Expand($HDyn, chr(0x80 | 63), PHP_INT_MAX) === null;
         // Overflow entry clears $classified (and $dynamic stays empty)
         $bigVal = str_repeat('z', 200);
         $Expand($HDyn, $writeInt(0, 6, 0x40) . "\x05x-big" . $writeInt(strlen($bigVal), 7, 0x00) . $bigVal, PHP_INT_MAX);
         $singleTableAfterOverflow = $ReadDynamic($HDyn) === [] && $ReadClassified($HDyn) === [];

         // Force store() eviction (> 256 B in 256 B table) and verify evicted authorization cannot be resurrected
         $HEvict = new HPACK(256);
         $evictBlock = $writeInt(23, 6, 0x40) . chr(23) . 'Bearer secret-evict-hdr' // 13 + 23 + 32 = 68 B
            . $writeInt(0, 6, 0x40) . "\x06x-pad1" . chr(30) . str_repeat('a', 30)  // 6 + 30 + 32 = 68 B
            . $writeInt(0, 6, 0x40) . "\x06x-pad2" . chr(30) . str_repeat('b', 30)  // 68 B (total 204 B)
            . $writeInt(0, 6, 0x40) . "\x06x-pad3" . chr(30) . str_repeat('c', 30); // 68 B -> evicts authorization (total 204 B, 3 entries)
         $evictOut = $Expand($HEvict, $evictBlock, PHP_INT_MAX);
         $evictCount = count($ReadClassified($HEvict));
         $evictedIndexLookup = $Expand($HEvict, chr(0x80 | (62 + $evictCount)), PHP_INT_MAX);
         $newestAfterEvict = $Expand($HEvict, chr(0x80 | 62), PHP_INT_MAX);
         $storeEvictionOk = $evictOut !== null
            && $ReadDynamic($HEvict) === []
            && $evictCount === 3
            && $evictedIndexLookup === null
            && $newestAfterEvict !== null
            && $newestAfterEvict[0] === ['x-pad3', str_repeat('c', 30), -1];

         // decode() -> expand() and expand() -> decode() / insert() single-table migrations
         $HMig = new HPACK(256);
         $migDec1 = $HMig->decode($evictBlock, PHP_INT_MAX);
         $migAfterDecode = $migDec1 !== null && $ReadClassified($HMig) === [] && count($ReadDynamic($HMig)) === 3;
         $migExp = $Expand($HMig, chr(0x80 | 62) . $writeInt(63, 4, 0x00) . "\x03val" . $writeInt(28, 6, 0x40) . "\x0212", PHP_INT_MAX);
         $migAfterExpand = $migExp !== null
            && $migExp[0] === ['x-pad3', str_repeat('c', 30), -1]
            && $migExp[1] === ['x-pad2', 'val', -1]
            && $migExp[2] === ['content-length', '12', 2]
            && $ReadDynamic($HMig) === []
            && count($ReadClassified($HMig)) === 4;
         // Direct insert() while $classified !== [] migrates to $dynamic; include a CLASS_INVALID header alongside content-length (R2-TP-2)
         $Insert($HMig, ['transfer-encoding', 'chunked']);
         $Insert($HMig, ['x-direct', 'ok']);
         $migAfterInsert = $ReadClassified($HMig) === [] && count($ReadDynamic($HMig)) === 4;
         // Migrate back to $classified via expand() verifying exact classes (-1, 0, 2), then back to $dynamic via decode()
         $migExp2 = $Expand($HMig, chr(0x80 | 62) . chr(0x80 | 63) . chr(0x80 | 64), PHP_INT_MAX);
         $migDec2 = $HMig->decode(chr(0x80 | 62) . chr(0x80 | 63) . chr(0x80 | 64), PHP_INT_MAX);
         $migResizeDyn = false;
         $HMig->resize(100);
         $migResizeDyn = $ReadClassified($HMig) === []
            && count($ReadDynamic($HMig)) === 2
            && $HMig->decode(chr(0x80 | 62) . chr(0x80 | 63), PHP_INT_MAX) === [['x-direct', 'ok'], ['transfer-encoding', 'chunked']]
            && $HMig->decode(chr(0x80 | 64), PHP_INT_MAX) === null;
         // Overflow via decode() clears table cleanly
         $HMig->decode($writeInt(0, 6, 0x40) . "\x05x-big" . $writeInt(strlen($bigVal), 7, 0x00) . $bigVal, PHP_INT_MAX);
         $migRoundTripOk = $migAfterDecode
            && $migAfterExpand
            && $migAfterInsert
            && $migExp2 === [
               ['x-direct', 'ok', -1],
               ['transfer-encoding', 'chunked', 0],
               ['content-length', '12', 2],
            ]
            && $migDec2 === [
               ['x-direct', 'ok'],
               ['transfer-encoding', 'chunked'],
               ['content-length', '12'],
            ]
            && $migResizeDyn
            && $ReadDynamic($HMig) === []
            && $ReadClassified($HMig) === [];

         // expand() error paths: mid-block size update ($begun), over-limit size update (> $limit), $total > $max
         $expMidSizeUpdate = $Expand(new HPACK, chr(0x80 | 2) . "\x20", PHP_INT_MAX);
         $expOverLimitSize = $Expand(new HPACK(64), $writeInt(65, 5, 0x20), PHP_INT_MAX);
         $expValidLeadSize = $Expand(new HPACK(64), $writeInt(32, 5, 0x20) . chr(0x80 | 2), PHP_INT_MAX);
         $HOverMax = new HPACK;
         $expOverMaxTotal = $Expand($HOverMax, chr(0x80 | 2), 41); // strlen(':method') + strlen('GET') + 32 = 42 > 41
         $HExactMax = new HPACK;
         $expExactMaxTotal = $Expand($HExactMax, chr(0x80 | 2), 42);
         // F1: expand() post-overflow incremental indexing still syncs dynamic table, and trailing invalid index returns null
         $HPostOver = new HPACK;
         $expPostOver = $Expand($HPostOver, "\x00\x05x-big" . chr(50) . str_repeat('p', 50) . "\x40\x09x-after-o\x02ok", 60);
         $expPostOverFlag = $HPostOver->overflow;
         $expPostSynced = $Expand($HPostOver, "\xbe", 1024);
         $HOverErr = new HPACK;
         $expOverErr = $Expand($HOverErr, chr(0x80 | 2) . "\x80", 41);
         $expandGuardsOk = $expMidSizeUpdate === null
            && $expOverLimitSize === null
            && $expValidLeadSize === [[':method', 'GET', 3]]
            && $expOverMaxTotal === []
            && $HOverMax->overflow === true
            && $expExactMaxTotal === [[':method', 'GET', 3]]
            && $HExactMax->overflow === false
            && $expPostOver === []
            && $expPostOverFlag === true
            && $expPostSynced === [['x-after-o', 'ok', -1]]
            && $HPostOver->overflow === false
            && $expOverErr === null;

         // R1-PERF-1 worst-case heap bound: 128 x "\x40\x00\x00" x 2 persistent heap < Decoder_HTTP2::estimate(4096) (58,880 B)
         $worstBlock = str_repeat("\x40\x00\x00", 128);
         $HWarm = new HPACK(4096);
         $Expand($HWarm, $worstBlock, PHP_INT_MAX);
         $Expand($HWarm, $worstBlock, PHP_INT_MAX);
         unset($HWarm);
         gc_collect_cycles();
         $heapBefore = memory_get_usage();
         $HHeap = new HPACK(4096);
         $rHeap1 = $Expand($HHeap, $worstBlock, PHP_INT_MAX);
         unset($rHeap1);
         $rHeap2 = $Expand($HHeap, $worstBlock, PHP_INT_MAX);
         unset($rHeap2);
         $heapDelta = memory_get_usage() - $heapBefore;
         $heapBudget = $EstimateHPACK(4096);
         $heapWithinBudget = $heapBudget === 58_880
            && $heapDelta > 0
            && $heapDelta < $heapBudget
            && $ReadDynamic($HHeap) === []
            && count($ReadClassified($HHeap)) === 128;
         unset($HHeap);

         // `:path` memo hit, miss, CTL rejection, never-indexed isolation, raw isolation, decode() <-> expand() cross-sync
         $HMemo = new HPACK;
         $cGood = $Huffman('/items/42');
         $cBad = $Huffman("/bad\x09path");
         $cOther = $Huffman('/cross-sync');
         $cNever = $Huffman('/secret-never');
         // Miss via expand()
         $m1 = $Expand($HMemo, "\x04" . chr(0x80 | strlen($cGood)) . $cGood, PHP_INT_MAX);
         // Hit via expand()
         $m2 = $Expand($HMemo, "\x04" . chr(0x80 | strlen($cGood)) . $cGood, PHP_INT_MAX);
         // Never-indexed (0x14) must NOT overwrite memo
         $mNever = $Expand($HMemo, "\x14" . chr(0x80 | strlen($cNever)) . $cNever, PHP_INT_MAX);
         $neverKeptMemo = $ReadPlain($HMemo) === '/items/42' && $ReadPathEntry($HMemo) === [':path', '/items/42', 5];
         // Raw literal (non-Huffman) must NOT overwrite memo
         $mRaw = $Expand($HMemo, "\x04\x04/raw", PHP_INT_MAX);
         $rawKeptMemo = $ReadPlain($HMemo) === '/items/42' && $mRaw !== null && $mRaw[0] === [':path', '/raw', 5];
         // CTL in Huffman `:path` classifies as 0 on miss AND on hit
         $mCtl1 = $Expand($HMemo, "\x04" . chr(0x80 | strlen($cBad)) . $cBad, PHP_INT_MAX);
         $mCtl2 = $Expand($HMemo, "\x04" . chr(0x80 | strlen($cBad)) . $cBad, PHP_INT_MAX);
         $ctlMemoRejected = $mCtl1 !== null && $mCtl1[0] === [':path', "/bad\x09path", 0]
            && $mCtl2 !== null && $mCtl2[0] === [':path', "/bad\x09path", 0];
         // decode() on Huffman CTL `:path` (`/a\tb`) followed by expand() memo hit asserts class 0 (R1-TP-2)
         $HMemoCtl = new HPACK;
         $cTabPath = $Huffman("/a\tb");
         $HMemoCtl->decode("\x04" . chr(0x80 | strlen($cTabPath)) . $cTabPath, PHP_INT_MAX);
         $mDecCtlHit = $Expand($HMemoCtl, "\x04" . chr(0x80 | strlen($cTabPath)) . $cTabPath, PHP_INT_MAX);
         $decodeCtlMemoHitZero = $mDecCtlHit === [[':path', "/a\tb", 0]];
         // decode() updates $pathEntry so subsequent expand() memo hit returns updated entry
         $HMemo->decode("\x04" . chr(0x80 | strlen($cOther)) . $cOther, PHP_INT_MAX);
         $mCross1 = $Expand($HMemo, "\x04" . chr(0x80 | strlen($cOther)) . $cOther, PHP_INT_MAX);
         // expand() updates $coded/$plain so subsequent decode() memo hit returns updated value
         $Expand($HMemo, "\x04" . chr(0x80 | strlen($cGood)) . $cGood, PHP_INT_MAX);
         $mCross2 = $HMemo->decode("\x04" . chr(0x80 | strlen($cGood)) . $cGood, PHP_INT_MAX);
         $crossSyncOk = $m1 !== null && $m1[0] === [':path', '/items/42', 5]
            && $m2 !== null && $m2[0] === [':path', '/items/42', 5]
            && $mNever !== null && $mNever[0] === [':path', '/secret-never', 5]
            && $neverKeptMemo && $rawKeptMemo && $ctlMemoRejected && $decodeCtlMemoHitZero
            && $mCross1 !== null && $mCross1[0] === [':path', '/cross-sync', 5]
            && $mCross2 === [[':path', '/items/42']]
            && $ReadCoded($HMemo) === $cGood;

         // Raw name `:path` without indexing (0x00) & dynamic name `:path` without indexing actually populate memo (M-HPACK-12),
         // while never-indexed (0x10) leaves memo untouched
         $HDynPath = new HPACK;
         $Expand($HDynPath, $writeInt(4, 6, 0x40) . "\x02/a", PHP_INT_MAX);
         $mDynPath = $Expand($HDynPath, $writeInt(62, 4, 0x00) . chr(0x80 | strlen($cGood)) . $cGood, PHP_INT_MAX);
         $dynMemoUpdated = $ReadPlain($HDynPath) === '/items/42' && $ReadCoded($HDynPath) === $cGood;
         $mDynNever = $Expand($HDynPath, $writeInt(62, 4, 0x10) . chr(0x80 | strlen($cNever)) . $cNever, PHP_INT_MAX);
         $dynNeverKept = $ReadPlain($HDynPath) === '/items/42' && $mDynNever === [[':path', '/secret-never', 5]];
         $mRawNamePath = $Expand($HDynPath, "\x00\x05:path" . chr(0x80 | strlen($cOther)) . $cOther, PHP_INT_MAX);
         $rawMemoUpdated = $ReadPlain($HDynPath) === '/cross-sync' && $ReadCoded($HDynPath) === $cOther;
         $mRawNever = $Expand($HDynPath, "\x10\x05:path" . chr(0x80 | strlen($cNever)) . $cNever, PHP_INT_MAX);
         $rawNeverKept = $ReadPlain($HDynPath) === '/cross-sync' && $mRawNever === [[':path', '/secret-never', 5]];
         $dynAndRawPathMemo = $mDynPath !== null && $mDynPath[0] === [':path', '/items/42', 5]
            && $dynMemoUpdated && $dynNeverKept
            && $mRawNamePath !== null && $mRawNamePath[0] === [':path', '/cross-sync', 5]
            && $rawMemoUpdated && $rawNeverKept;

         // Validation matrix through real Decoder_HTTP2
         [$ConnV, $sV, $cV] = $makePair();
         $H2V = new Decoder_HTTP2;
         $ConnV->Decoder = $H2V;
         $ConnV->decoded = $H2V;
         $preface = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
         $H2V->decode($ConnV, $preface, strlen($preface));
         while (fread($cV, 65_536) !== '') {}

         $sendHeaders = static function (int $sid, string $block) use ($H2V, $ConnV, $cV, $parseFrames): array {
            $wire = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sid, $block);
            $state = $H2V->decode($ConnV, $wire, strlen($wire));
            $out = '';
            while (($chunk = @fread($cV, 65_536)) !== false && $chunk !== '') {
               $out .= $chunk;
            }
            [$frames] = $parseFrames($out);
            $rst = null;
            $status = null;
            foreach ($frames as $fr) {
               if ($fr['stream'] !== $sid) {
                  continue;
               }
               if ($fr['type'] === HTTP2::FRAME_RST_STREAM && strlen($fr['payload']) === 4) {
                  /** @var array{1: int} $u */
                  $u = unpack('N', $fr['payload']);
                  $rst = $u[1];
               }
               if ($fr['type'] === HTTP2::FRAME_HEADERS) {
                  $dec = (new HPACK)->decode($fr['payload'], 16_384) ?? [];
                  foreach ($dec as [$n, $v]) {
                     if ($n === ':status') {
                        $status = $v;
                     }
                  }
               }
            }
            if (isSet($H2V->Streams[$sid])) {
               $H2V->Streams[$sid]->close();
               unset($H2V->Streams[$sid]);
               $H2V->opened--;
            }

            return ['state' => $state, 'rst' => $rst, 'status' => $status];
         };

         $baseBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/ok'],
            [':authority', 'valid.test'],
         ]);
         // Static index 57 (transfer-encoding), index 8 (:status 200), index 28 (content-length '')
         $rStaticTE = $sendHeaders(1, $baseBlock . chr(0x80 | 57));
         $rStaticStatus = $sendHeaders(3, chr(0x80 | 8) . $baseBlock);
         $rStaticEmptyCL = $sendHeaders(5, $baseBlock . chr(0x80 | 28));
         // te: trailers (ok) vs te: gzip (protocol error)
         $rTeOk = $sendHeaders(7, $baseBlock . HPACK::encode([['te', 'trailers']]));
         $rTeBad = $sendHeaders(9, $baseBlock . HPACK::encode([['te', 'gzip']]));
         // All 5 forbidden headers
         $forbiddenAllReset = true;
         $sidSeq = 11;
         foreach (['connection', 'keep-alive', 'proxy-connection', 'transfer-encoding', 'upgrade'] as $fh) {
            $res = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([[$fh, 'foo']]));
            if ($res['rst'] !== Errors::Protocol->value) {
               $forbiddenAllReset = false;
            }
            $sidSeq += 2;
         }
         // Uppercase name, non-token name, HTAB regular value (allowed), NUL regular value (rejected), HTAB pseudo value (rejected)
         $rUpper = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['X-Bad', '1']]));
         $sidSeq += 2;
         $rSpaceName = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['x bad', '1']]));
         $sidSeq += 2;
         $rHtabReg = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['x-tab', "a\tb"]]));
         $sidSeq += 2;
         $rNulReg = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['x-nul', "a\x00b"]]));
         $sidSeq += 2;
         $rHtabPseudo = $sendHeaders($sidSeq, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', "/a\tb"],
            [':authority', 'valid.test'],
         ]));
         $sidSeq += 2;
         // Static-name regular CTL (user-agent CRLF, cookie NUL), static pseudo HTAB (:authority & never-indexed 0x14 :path), dynamic-name pseudo HTAB (R1-TP-2)
         $rStaticUserAgentCtl = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['user-agent', "ok\r\nX-Injected: evil"]]));
         $sidSeq += 2;
         $rStaticCookieCtl = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['cookie', "a\x00b"]]));
         $sidSeq += 2;
         $rStaticAuthHtab = $sendHeaders($sidSeq, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/ok'],
            [':authority', "a\tb"],
         ]));
         $sidSeq += 2;
         $rNeverIdxPathHtab = $sendHeaders(
            $sidSeq,
            chr(0x80 | 2) . chr(0x80 | 6) . "\x14\x04/a\tb" . HPACK::encode([[':authority', 'valid.test']])
         );
         $sidSeq += 2;
         // Index `:authority: valid.test` into H2V's dynamic table, then reference dynamic name index 62 with HTAB value
         $rDynSeed = $sendHeaders(
            $sidSeq,
            chr(0x80 | 2) . chr(0x80 | 6) . chr(0x80 | 4) . $writeInt(1, 6, 0x40) . "\x0avalid.test"
         );
         $sidSeq += 2;
         $rDynPseudoHtab = $sendHeaders(
            $sidSeq,
            chr(0x80 | 2) . chr(0x80 | 6) . chr(0x80 | 4) . $writeInt(62, 4, 0x00) . "\x03a\tb"
         );
         $sidSeq += 2;
         // Duplicate pseudo-header, post-regular pseudo-header, post-content-length pseudo-header (R1-TP-6), duplicate content-length
         $rDupPseudo = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([[':method', 'GET']]));
         $sidSeq += 2;
         $rPostRegPseudo = $sendHeaders($sidSeq, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            ['accept', '*/*'],
            [':path', '/late'],
            [':authority', 'valid.test'],
         ]));
         $sidSeq += 2;
         $rPostCLPseudo = $sendHeaders($sidSeq, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            ['content-length', '0'],
            [':path', '/late'],
            [':authority', 'valid.test'],
         ]));
         $sidSeq += 2;
         $rDupCL = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['content-length', '0'], ['content-length', '0']]));
         $sidSeq += 2;
         // Method policy: TRACE -> 501, CONNECT -> 501, BREW -> 501, malformed -> Protocol
         $rTrace = $sendHeaders($sidSeq, HPACK::encode([[':method', 'TRACE'], [':scheme', 'http'], [':path', '/'], [':authority', 'valid.test']]));
         $sidSeq += 2;
         $rConnect = $sendHeaders($sidSeq, HPACK::encode([[':method', 'CONNECT'], [':scheme', 'http'], [':path', '/'], [':authority', 'valid.test']]));
         $sidSeq += 2;
         $rBrew = $sendHeaders($sidSeq, HPACK::encode([[':method', 'BREW'], [':scheme', 'http'], [':path', '/'], [':authority', 'valid.test']]));
         $sidSeq += 2;
         $rBadMethod = $sendHeaders($sidSeq, HPACK::encode([[':method', 'G ET'], [':scheme', 'http'], [':path', '/'], [':authority', 'valid.test']]));
         $sidSeq += 2;

         // HPACK subclass overriding decode() fallback
         $SubHPACK = new class extends HPACK {
            public int $decodeCalls = 0;

            public function decode (string $block, int $max): null|array
            {
               $this->decodeCalls++;

               return parent::decode($block, $max);
            }
         };
         $H2V->HPACK = $SubHPACK;
         $rSubOk = $sendHeaders($sidSeq, $baseBlock);
         $sidSeq += 2;
         $rSubForbidden = $sendHeaders($sidSeq, $baseBlock . HPACK::encode([['connection', 'close']]));
         $subclassFallbackOk = $SubHPACK->decodeCalls === 2
            && $rSubOk['state'] === States::Complete
            && $rSubForbidden['rst'] === Errors::Protocol->value;

         // Single-frame direct callable binding check on production Decoder_HTTP2::$Expand / ::$Classify (R1-PERF-4 / R2-TP-1)
         $ProdExpand = (new ReflectionProperty(Decoder_HTTP2::class, 'Expand'))->getValue(null);
         $ProdClassify = (new ReflectionProperty(Decoder_HTTP2::class, 'Classify'))->getValue(null);
         $directCallablesOk = false;
         if ($ProdExpand instanceof Closure && $ProdClassify instanceof Closure) {
            $ProdExpandRef = new ReflectionFunction($ProdExpand);
            $ProdClassifyRef = new ReflectionFunction($ProdClassify);
            $directCallablesOk = $ProdExpandRef->getName() === 'expand'
               && $ProdExpandRef->getClosureScopeClass()?->getName() === HPACK::class
               && $ProdClassifyRef->getName() === 'classify'
               && $ProdClassifyRef->getClosureScopeClass()?->getName() === HPACK::class;
         }

         // #[Secret] redaction after expand()
         $HSec = new HPACK;
         $tok = 'SYNTH-EXPAND-SECRET-1153';
         $ptok = 'SYNTH-EXPAND-PATH-1153';
         $cPtok = $Huffman("/reset?t={$ptok}");
         $Expand(
            $HSec,
            $writeInt(23, 6, 0x40) . chr(strlen("Bearer {$tok}")) . "Bearer {$tok}"
               . "\x04" . chr(0x80 | strlen($cPtok)) . $cPtok,
            PHP_INT_MAX
         );
         ob_start();
         var_dump($HSec);
         $vd = (string) ob_get_clean();
         $pr = print_r($HSec, true);
         $dp = (new Dumper('plain'))->dump($HSec);
         $secretRedacted = str_contains($vd, $tok) === false && str_contains($vd, $ptok) === false && str_contains($vd, Secret::MASK)
            && str_contains($pr, $tok) === false && str_contains($pr, $ptok) === false && str_contains($pr, Secret::MASK)
            && str_contains($dp, $tok) === false && str_contains($dp, $ptok) === false && str_contains($dp, Secret::MASK);

         yield new Assertion(
            description: 'A: HPACK expand() matches decode()+classify() across all 61 statics, single-table invariant/eviction/migration, heap bound, memo, validation matrix, subclass fallback, and #[Secret] redaction'
         )
            ->expect([
               'direct_callables' => $directCallablesOk,
               'static_mismatches' => $staticMismatches,
               'static_classes_exact' => $staticClassesExact,
               'dyn_insert' => $dynOut !== null && $dynSingleTableAfterInsert,
               'dyn_idx' => $dynIdxClasses,
               'dyn_lit' => $dynLitExact,
               'dyn_resize' => $singleTableAfterResize,
               'dyn_overflow' => $singleTableAfterOverflow,
               'store_eviction' => $storeEvictionOk,
               'mig_round_trip' => $migRoundTripOk,
               'expand_guards' => $expandGuardsOk,
               'heap_within_budget' => $heapWithinBudget,
               'memo_cross_sync' => $crossSyncOk,
               'dyn_raw_path_memo' => $dynAndRawPathMemo,
               'static_te_rst' => $rStaticTE['rst'] === Errors::Protocol->value,
               'static_status_rst' => $rStaticStatus['rst'] === Errors::Protocol->value,
               'static_cl_rst' => $rStaticEmptyCL['rst'] === Errors::Protocol->value,
               'te_ok' => $rTeOk['state'] === States::Complete,
               'te_bad' => $rTeBad['rst'] === Errors::Protocol->value,
               'forbidden_all' => $forbiddenAllReset,
               'name_value_ctls' => $rUpper['rst'] === Errors::Protocol->value
                  && $rSpaceName['rst'] === Errors::Protocol->value
                  && $rHtabReg['state'] === States::Complete
                  && $rNulReg['rst'] === Errors::Protocol->value
                  && $rHtabPseudo['rst'] === Errors::Protocol->value
                  && $rStaticUserAgentCtl['rst'] === Errors::Protocol->value
                  && $rStaticCookieCtl['rst'] === Errors::Protocol->value
                  && $rStaticAuthHtab['rst'] === Errors::Protocol->value
                  && $rNeverIdxPathHtab['rst'] === Errors::Protocol->value
                  && $rDynSeed['state'] === States::Complete
                  && $rDynPseudoHtab['rst'] === Errors::Protocol->value,
               'pseudo_cl_dups' => $rDupPseudo['rst'] === Errors::Protocol->value
                  && $rPostRegPseudo['rst'] === Errors::Protocol->value
                  && $rPostCLPseudo['rst'] === Errors::Protocol->value
                  && $rDupCL['rst'] === Errors::Protocol->value,
               'method_policy' => $rTrace['status'] === '501'
                  && $rConnect['status'] === '501'
                  && $rBrew['status'] === '501'
                  && $rBadMethod['rst'] === Errors::Protocol->value,
               'subclass_fallback' => $subclassFallbackOk,
               'secret_redacted' => $secretRedacted,
            ])
            ->to->be([
               'direct_callables' => true,
               'static_mismatches' => [],
               'static_classes_exact' => true,
               'dyn_insert' => true,
               'dyn_idx' => true,
               'dyn_lit' => true,
               'dyn_resize' => true,
               'dyn_overflow' => true,
               'store_eviction' => true,
               'mig_round_trip' => true,
               'expand_guards' => true,
               'heap_within_budget' => true,
               'memo_cross_sync' => true,
               'dyn_raw_path_memo' => true,
               'static_te_rst' => true,
               'static_status_rst' => true,
               'static_cl_rst' => true,
               'te_ok' => true,
               'te_bad' => true,
               'forbidden_all' => true,
               'name_value_ctls' => true,
               'pseudo_cl_dups' => true,
               'method_policy' => true,
               'subclass_fallback' => true,
               'secret_redacted' => true,
            ])
            ->assert();

         // ====================================================================
         // (B) OL-H2-13: watch()/expire()/Timer closure reuse & refcount GC
         // ====================================================================
         [$Select, $Timers] = $makeSelect();
         TCP_Server_CLI::$Event = $Select;
         $TimerIdProp = new ReflectionProperty(Decoder_HTTP2::class, 'timer');
         $TimerDeadlineProp = new ReflectionProperty(Decoder_HTTP2::class, 'timerDeadline');
         $TimerClosureProp = new ReflectionProperty(Decoder_HTTP2::class, 'Timer');
         $IdleDeadlineProp = new ReflectionProperty(Decoder_HTTP2::class, 'idleDeadline');
         $StalledSinceProp = new ReflectionProperty(Decoder_HTTP2::class, 'stalledSince');

         [$ConnB, $sB, $cB] = $makePair();
         $H2B = new class extends Decoder_HTTP2 {
            public int $watchCalls = 0;
            public int $expireCalls = 0;

            protected function watch (): void
            {
               $this->watchCalls++;
               parent::watch();
            }

            protected function expire (): bool
            {
               $this->expireCalls++;

               return parent::expire();
            }
         };
         $ConnB->Decoder = $H2B;
         $ConnB->decoded = $H2B;
         $H2B->decode($ConnB, $preface, strlen($preface));
         $H2B->watchCalls = 0;
         $H2B->expireCalls = 0;

         $postBlock = HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/up'],
            [':authority', 'timer.test'],
         ]);
         $getBlock = HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/fast'],
            [':authority', 'timer.test'],
         ]);
         $trailerBlock = HPACK::encode([['x-checksum', 'ok']]);

         // Open 20 concurrent POST streams (1, 3, ..., 39)
         $open20 = '';
         for ($k = 0; $k < 20; $k++) {
            $open20 .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1 + ($k * 2), $postBlock);
         }
         $H2B->decode($ConnB, $open20, strlen($open20));
         $t1 = $TimerIdProp->getValue($H2B);
         $d1 = $TimerDeadlineProp->getValue($H2B);
         $closure1 = $TimerClosureProp->getValue($H2B);
         $watchAfter20 = $H2B->watchCalls;
         $open20NoChurn = $t1 > 0
            && $d1 === $H2B->Streams[1]->deadline
            && $closure1 instanceof Closure
            && $watchAfter20 === 1
            && $H2B->opened === 20;

         // Out-of-order: end stream 15 (deadline > d1) -> zero watch() calls, timer stays at t1
         $wEnd15 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 15, 'body15');
         $st15 = $H2B->decode($ConnB, $wEnd15, strlen($wEnd15));
         $afterEnd15 = $st15 === States::Complete
            && $H2B->watchCalls === 1
            && $TimerIdProp->getValue($H2B) === $t1
            && $TimerDeadlineProp->getValue($H2B) === $d1;
         $H2B->Streams[15]->close();
         unset($H2B->Streams[15]);
         $H2B->opened--;

         // Out-of-order: end stream 1 (deadline === d1) -> watch() moves timer to stream 3 & reuses exact $Timer closure
         $d3 = $H2B->Streams[3]->deadline;
         $wEnd1 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'body1');
         $st1 = $H2B->decode($ConnB, $wEnd1, strlen($wEnd1));
         $t3 = $TimerIdProp->getValue($H2B);
         $closure2 = $TimerClosureProp->getValue($H2B);
         $afterEnd1 = $st1 === States::Complete
            && $H2B->watchCalls === 2
            && $t3 > 0 && $t3 !== $t1
            && $TimerDeadlineProp->getValue($H2B) === $d3
            && $closure2 === $closure1;
         $H2B->Streams[1]->close();
         unset($H2B->Streams[1]);
         $H2B->opened--;

         // End stream 3 via trailers (deadline === d3) -> moves timer to stream 5
         $d5 = $H2B->Streams[5]->deadline;
         $wTrail3 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $trailerBlock);
         $st3 = $H2B->decode($ConnB, $wTrail3, strlen($wTrail3));
         $afterTrail3 = $st3 === States::Complete
            && $TimerDeadlineProp->getValue($H2B) === $d5
            && $TimerClosureProp->getValue($H2B) === $closure1;
         $H2B->Streams[3]->close();
         unset($H2B->Streams[3]);
         $H2B->opened--;

         // Lowering maxRequestWallTime re-arms earlier timer when new stream 41 opens
         Decoder_HTTP2::$maxRequestWallTime = 5;
         $wOpen41 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 41, $postBlock);
         $H2B->decode($ConnB, $wOpen41, strlen($wOpen41));
         $d41 = $H2B->Streams[41]->deadline;
         $loweredRearmed = $d41 < $d5
            && $TimerDeadlineProp->getValue($H2B) === $d41
            && $TimerClosureProp->getValue($H2B) === $closure1;
         Decoder_HTTP2::$maxRequestWallTime = 300;

         // Complete all remaining streams -> timer disarms to 0 and $Timer clears to null immediately (R1-PERF-3)
         foreach (array_keys($H2B->Streams) as $remId) {
            $wRem = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $remId, 'x');
            $H2B->decode($ConnB, $wRem, strlen($wRem));
            $H2B->Streams[$remId]->close();
            unset($H2B->Streams[$remId]);
            $H2B->opened--;
         }
         $disarmedAll = $TimerIdProp->getValue($H2B) === 0
            && $TimerDeadlineProp->getValue($H2B) === 0
            && $TimerClosureProp->getValue($H2B) === null
            && $H2B->opened === 0;

         // R1-TP-1: Two open incomplete streams + $stalledSince = time() + shorter $idleDeadline so unwind() does NOT call watch();
         // ending one via DATA(END_STREAM) and one via Trailers END_STREAM moves $timerDeadline from $shorterIdle to sibling stream's deadline
         $watchInv = Closure::bind(static function (Decoder_HTTP2 $H): void {
            $H->watch();
         }, null, Decoder_HTTP2::class);
         $wOpen4345 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 43, $postBlock)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 45, $postBlock);
         $H2B->decode($ConnB, $wOpen4345, strlen($wOpen4345));
         $d45 = $H2B->Streams[45]->deadline;
         $shorterIdle = (int) hrtime(true) + 30_000_000_000;
         $StalledSinceProp->setValue($H2B, time());
         $IdleDeadlineProp->setValue($H2B, $shorterIdle);
         $watchInv($H2B);
         $idleArmedData = $TimerDeadlineProp->getValue($H2B) === $shorterIdle;
         $watchBeforeDataIdle = $H2B->watchCalls;
         $wEnd43 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 43, 'ok');
         $H2B->decode($ConnB, $wEnd43, strlen($wEnd43));
         $idleEndDataWatched = $idleArmedData
            && $H2B->watchCalls === $watchBeforeDataIdle + 1
            && $TimerDeadlineProp->getValue($H2B) === $d45;
         $H2B->Streams[43]->close();
         unset($H2B->Streams[43]);
         $H2B->opened--;
         $H2B->Streams[45]->close();
         unset($H2B->Streams[45]);
         $H2B->opened--;
         $StalledSinceProp->setValue($H2B, 0);
         $IdleDeadlineProp->setValue($H2B, 0);
         $watchInv($H2B);

         // Same two-stream proof for Trailers END_STREAM (resolve())
         $wOpen4749 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 47, $postBlock)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 49, $postBlock);
         $H2B->decode($ConnB, $wOpen4749, strlen($wOpen4749));
         $d49 = $H2B->Streams[49]->deadline;
         $shorterIdle2 = (int) hrtime(true) + 30_000_000_000;
         $StalledSinceProp->setValue($H2B, time());
         $IdleDeadlineProp->setValue($H2B, $shorterIdle2);
         $watchInv($H2B);
         $idleArmedTrail = $TimerDeadlineProp->getValue($H2B) === $shorterIdle2;
         $watchBeforeTrailIdle = $H2B->watchCalls;
         $wTrail47 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 47, $trailerBlock);
         $H2B->decode($ConnB, $wTrail47, strlen($wTrail47));
         $idleEndTrailWatched = $idleArmedTrail
            && $H2B->watchCalls === $watchBeforeTrailIdle + 1
            && $TimerDeadlineProp->getValue($H2B) === $d49;
         $H2B->Streams[47]->close();
         unset($H2B->Streams[47]);
         $H2B->opened--;
         $H2B->Streams[49]->close();
         unset($H2B->Streams[49]);
         $H2B->opened--;
         $StalledSinceProp->setValue($H2B, 0);
         $IdleDeadlineProp->setValue($H2B, 0);
         $watchInv($H2B);

         // M-DEC-8: || $this->timer === 0 in resolve() re-arms when opening stream 53 while stream 51 is open with timer=0 & earlier timerDeadline
         $wOpen51 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 51, $postBlock);
         $H2B->decode($ConnB, $wOpen51, strlen($wOpen51));
         $Select->cancel($TimerIdProp->getValue($H2B));
         $TimerIdProp->setValue($H2B, 0);
         $watchBeforeTimerZero = $H2B->watchCalls;
         $wOpen53 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 53, $postBlock);
         $H2B->decode($ConnB, $wOpen53, strlen($wOpen53));
         $timerZeroRearmed = $H2B->watchCalls === $watchBeforeTimerZero + 1
            && $TimerIdProp->getValue($H2B) > 0
            && $TimerDeadlineProp->getValue($H2B) === $H2B->Streams[51]->deadline;
         foreach ([51, 53] as $cid) {
            $H2B->Streams[$cid]->close();
            unset($H2B->Streams[$cid]);
            $H2B->opened--;
         }
         $watchInv($H2B);

         // R2-TP-4 (DEC_M7 / DEC_M8): Single-incomplete-stream ending via DATA(END_STREAM) and Trailers(END_STREAM)
         // on a fresh decoder with an already-ended sibling stream open ($opened === 2 so unwind() does not mask watch()),
         // $timer > 0, $timerDeadline < $Stream->deadline, $idleDeadline === 0, and $outputDeadlines === []
         $OutputDeadlinesProp = new ReflectionProperty(Decoder_HTTP2::class, 'outputDeadlines');
         [$ConnLast, $sLast, $cLast] = $makePair();
         $H2Last = new class extends Decoder_HTTP2 {
            public int $watchCalls = 0;

            protected function watch (): void
            {
               $this->watchCalls++;
               parent::watch();
            }
         };
         $ConnLast->Decoder = $H2Last;
         $ConnLast->decoded = $H2Last;
         $H2Last->decode($ConnLast, $preface, strlen($preface));
         $wSib1 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $getBlock);
         $H2Last->decode($ConnLast, $wSib1, strlen($wSib1));

         $wOpen3 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $postBlock);
         $H2Last->decode($ConnLast, $wOpen3, strlen($wOpen3));
         $dLast3 = $H2Last->Streams[3]->deadline;
         $TimerDeadlineProp->setValue($H2Last, $dLast3 - 10_000_000_000);
         $preDataDisarmOk = $H2Last->opened === 2
            && $TimerIdProp->getValue($H2Last) > 0
            && $TimerDeadlineProp->getValue($H2Last) < $dLast3
            && $IdleDeadlineProp->getValue($H2Last) === 0
            && $OutputDeadlinesProp->getValue($H2Last) === [];
         $watchBeforeLastData = $H2Last->watchCalls;
         $wEnd3Last = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'fin');
         $H2Last->decode($ConnLast, $wEnd3Last, strlen($wEnd3Last));
         $lastIncompleteDataDisarmed = $preDataDisarmOk
            && $H2Last->watchCalls === $watchBeforeLastData + 1
            && $TimerIdProp->getValue($H2Last) === 0
            && $TimerDeadlineProp->getValue($H2Last) === 0
            && $TimerClosureProp->getValue($H2Last) === null;
         $H2Last->Streams[3]->close();
         unset($H2Last->Streams[3]);
         $H2Last->opened--;

         $wOpen5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlock);
         $H2Last->decode($ConnLast, $wOpen5, strlen($wOpen5));
         $dLast5 = $H2Last->Streams[5]->deadline;
         $TimerDeadlineProp->setValue($H2Last, $dLast5 - 10_000_000_000);
         $preTrailDisarmOk = $H2Last->opened === 2
            && $TimerIdProp->getValue($H2Last) > 0
            && $TimerDeadlineProp->getValue($H2Last) < $dLast5
            && $IdleDeadlineProp->getValue($H2Last) === 0
            && $OutputDeadlinesProp->getValue($H2Last) === [];
         $watchBeforeLastTrail = $H2Last->watchCalls;
         $wTrail5Last = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $trailerBlock);
         $H2Last->decode($ConnLast, $wTrail5Last, strlen($wTrail5Last));
         $lastIncompleteTrailDisarmed = $preTrailDisarmOk
            && $H2Last->watchCalls === $watchBeforeLastTrail + 1
            && $TimerIdProp->getValue($H2Last) === 0
            && $TimerDeadlineProp->getValue($H2Last) === 0
            && $TimerClosureProp->getValue($H2Last) === null;
         foreach ([1, 5] as $cid) {
            $H2Last->Streams[$cid]->close();
            unset($H2Last->Streams[$cid]);
            $H2Last->opened--;
         }
         $watchInv($H2Last);

         // R1-CC-1 regression: 2 open incomplete POST streams + PING arming $idleDeadline < maxRequestWallTime,
         // then 4,096 B DATA(END_STREAM) on stream 1 -> timer moves to stream 3 mid-way; ending stream 3 via DATA(END_STREAM)
         // (and sibling case via Trailers END_STREAM) disarms to timer=0, timerDeadline=0, Timer=null
         TCP_Server_CLI::$connectionIdleTimeout = 15;
         [$ConnCC1, $sCC1, $cCC1] = $makePair();
         $H2CC1 = new Decoder_HTTP2;
         $ConnCC1->Decoder = $H2CC1;
         $ConnCC1->decoded = $H2CC1;
         $cc1Open = $preface
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postBlock)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $postBlock)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '12345678');
         $H2CC1->decode($ConnCC1, $cc1Open, strlen($cc1Open));
         $cc1Idle = $IdleDeadlineProp->getValue($H2CC1);
         $cc1D1 = $H2CC1->Streams[1]->deadline;
         $cc1D3 = $H2CC1->Streams[3]->deadline;
         $cc1ArmedIdle = $cc1Idle > 0 && $cc1Idle < $cc1D1 && $TimerDeadlineProp->getValue($H2CC1) === $cc1Idle;
         $wData4k = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, str_repeat('a', 4_096));
         $stCC1 = $H2CC1->decode($ConnCC1, $wData4k, strlen($wData4k));
         $cc1MovedTo3 = $stCC1 === States::Complete
            && $IdleDeadlineProp->getValue($H2CC1) === 0
            && $TimerIdProp->getValue($H2CC1) > 0
            && $TimerDeadlineProp->getValue($H2CC1) === $cc1D3;
         $H2CC1->Streams[1]->close();
         unset($H2CC1->Streams[1]);
         $H2CC1->opened--;
         $wEnd3 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'done');
         $H2CC1->decode($ConnCC1, $wEnd3, strlen($wEnd3));
         $cc1DisarmedData = $TimerIdProp->getValue($H2CC1) === 0
            && $TimerDeadlineProp->getValue($H2CC1) === 0
            && $TimerClosureProp->getValue($H2CC1) === null;
         $H2CC1->Streams[3]->close();
         unset($H2CC1->Streams[3]);
         $H2CC1->opened--;
         // Sibling case: 4,096 B non-END_STREAM DATA + Trailers END_STREAM on stream 5 in one read moves timer from idle to stream 7,
         // then Trailers END_STREAM on stream 7 disarms cleanly
         $cc1Open2 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postBlock)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $postBlock)
            . Frame::pack(HTTP2::FRAME_PING, 0, 0, '87654321');
         $H2CC1->decode($ConnCC1, $cc1Open2, strlen($cc1Open2));
         $cc1Idle2 = $IdleDeadlineProp->getValue($H2CC1);
         $cc1D5 = $H2CC1->Streams[5]->deadline;
         $cc1D7 = $H2CC1->Streams[7]->deadline;
         $cc1ArmedIdle2 = $cc1Idle2 > 0 && $cc1Idle2 < $cc1D5 && $TimerDeadlineProp->getValue($H2CC1) === $cc1Idle2;
         $wData4kTrail5 = Frame::pack(HTTP2::FRAME_DATA, 0, 5, str_repeat('b', 4_096))
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $trailerBlock);
         $H2CC1->decode($ConnCC1, $wData4kTrail5, strlen($wData4kTrail5));
         $cc1MovedTo7 = $IdleDeadlineProp->getValue($H2CC1) === 0
            && $TimerIdProp->getValue($H2CC1) > 0
            && $TimerDeadlineProp->getValue($H2CC1) === $cc1D7;
         $H2CC1->Streams[5]->close();
         unset($H2CC1->Streams[5]);
         $H2CC1->opened--;
         $wTrail7 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $trailerBlock);
         $H2CC1->decode($ConnCC1, $wTrail7, strlen($wTrail7));
         $cc1DisarmedTrail = $TimerIdProp->getValue($H2CC1) === 0
            && $TimerDeadlineProp->getValue($H2CC1) === 0
            && $TimerClosureProp->getValue($H2CC1) === null;
         $H2CC1->Streams[7]->close();
         unset($H2CC1->Streams[7]);
         $H2CC1->opened--;
         $r1cc1RegressionOk = $cc1ArmedIdle && $cc1MovedTo3 && $cc1DisarmedData
            && $cc1ArmedIdle2 && $cc1MovedTo7 && $cc1DisarmedTrail;

         // R1-PERF-2: Default connectionIdleTimeout = 15 — opening additional incomplete streams skips watch()
         // while deadline >= timerDeadline, and pipelined DATA(END_STREAM) skips expire() while hrtime < idleDeadline
         [$ConnIdle, $sIdle, $cIdle] = $makePair();
         $H2Idle = new class extends Decoder_HTTP2 {
            public int $watchCalls = 0;
            public int $expireCalls = 0;

            protected function watch (): void
            {
               $this->watchCalls++;
               parent::watch();
            }

            protected function expire (): bool
            {
               $this->expireCalls++;

               return parent::expire();
            }
         };
         $ConnIdle->Decoder = $H2Idle;
         $ConnIdle->decoded = $H2Idle;
         TCP_Server_CLI::$Decoder = $H2Idle;
         SAPI::$Handler = static fn (): string => '';
         fwrite($cIdle, $preface . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postBlock));
         $ConnIdle->reading($sIdle);
         $idleTimerBefore = $TimerIdProp->getValue($H2Idle);
         $H2Idle->watchCalls = 0;
         $open4More = '';
         for ($k = 1; $k <= 4; $k++) {
            $open4More .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1 + ($k * 2), $postBlock);
         }
         fwrite($cIdle, $open4More);
         $ConnIdle->reading($sIdle);
         // resolve() skips watch() on all 4 additional incomplete streams (only end-of-decode guard() runs 1 no-op watch())
         $idleOpenSkippedWatch = $IdleDeadlineProp->getValue($H2Idle) > 0
            && $TimerIdProp->getValue($H2Idle) === $idleTimerBefore
            && $TimerDeadlineProp->getValue($H2Idle) === $IdleDeadlineProp->getValue($H2Idle)
            && $H2Idle->watchCalls === 1;
         $H2Idle->expireCalls = 0;
         fwrite(
            $cIdle,
            Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'a')
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'b')
         );
         $ConnIdle->reading($sIdle);
         $idlePipelinedSkippedExpire = $IdleDeadlineProp->getValue($H2Idle) > 0
            && $H2Idle->expireCalls === 1;
         // Mid-batch backdated idleDeadline MUST invoke expire() on frame 1 (pipelineDepth === 1)
         $H2Idle->expireCalls = 0;
         SAPI::$Handler = static function () use ($H2Idle, $IdleDeadlineProp): string {
            if (HTTP_Server_CLI::$Request->stream === 5) {
               $IdleDeadlineProp->setValue($H2Idle, (int) hrtime(true) - 1_000_000);
            }

            return '';
         };
         fwrite(
            $cIdle,
            Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 5, 'c')
               . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 7, 'd')
         );
         $ConnIdle->reading($sIdle);
         $idleMidBatchExpired = $H2Idle->expireCalls === 2;

         // R2-TP-4 (DEC_M3 / DEC_M4): Pipelined idleDeadline > 0 with timer === 0 and with timerDeadline === 0
         // (incompleteCount === 0 so only the idleDeadline guard can invoke expire())
         [$ConnIdleZero, $sIdleZero, $cIdleZero] = $makePair();
         $H2IdleZero = new class extends Decoder_HTTP2 {
            public int $expireCalls = 0;

            protected function expire (): bool
            {
               $this->expireCalls++;

               return parent::expire();
            }
         };
         $ConnIdleZero->Decoder = $H2IdleZero;
         $ConnIdleZero->decoded = $H2IdleZero;
         TCP_Server_CLI::$Decoder = $H2IdleZero;
         fwrite($cIdleZero, $preface);
         $ConnIdleZero->reading($sIdleZero);

         // Subcase 1: idleDeadline > 0, timer === 0, timerDeadline > 0, incompleteCount === 0
         $H2IdleZero->expireCalls = 0;
         $expireBeforeIdleTimerZero = -1;
         SAPI::$Handler = static function () use ($H2IdleZero, $IdleDeadlineProp, $TimerIdProp, $TimerDeadlineProp, $Select, &$expireBeforeIdleTimerZero): string {
            if (HTTP_Server_CLI::$Request->stream === 1) {
               $tid = $TimerIdProp->getValue($H2IdleZero);
               if (is_int($tid) && $tid > 0) {
                  $Select->cancel($tid);
               }
               $future = (int) hrtime(true) + 30_000_000_000;
               $IdleDeadlineProp->setValue($H2IdleZero, $future);
               $TimerIdProp->setValue($H2IdleZero, 0);
               $TimerDeadlineProp->setValue($H2IdleZero, $future);
               $expireBeforeIdleTimerZero = $H2IdleZero->expireCalls;
            }

            return '';
         };
         fwrite(
            $cIdleZero,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $getBlock)
         );
         $ConnIdleZero->reading($sIdleZero);
         $idlePipelinedTimerZero = $expireBeforeIdleTimerZero >= 0
            && $H2IdleZero->expireCalls === $expireBeforeIdleTimerZero + 1;
         foreach ([1, 3] as $cid) {
            if (isSet($H2IdleZero->Streams[$cid])) {
               $H2IdleZero->Streams[$cid]->close();
               unset($H2IdleZero->Streams[$cid]);
               $H2IdleZero->opened--;
            }
         }

         // Subcase 2: idleDeadline > 0, timer > 0, timerDeadline === 0, incompleteCount === 0
         $H2IdleZero->expireCalls = 0;
         $expireBeforeIdleDeadlineZero = -1;
         $dummyTimer = $Select->defer((int) hrtime(true) + 30_000_000_000, static function (): void {});
         SAPI::$Handler = static function () use ($H2IdleZero, $IdleDeadlineProp, $TimerIdProp, $TimerDeadlineProp, $dummyTimer, &$expireBeforeIdleDeadlineZero): string {
            if (HTTP_Server_CLI::$Request->stream === 5) {
               $future = (int) hrtime(true) + 30_000_000_000;
               $IdleDeadlineProp->setValue($H2IdleZero, $future);
               $TimerIdProp->setValue($H2IdleZero, $dummyTimer);
               $TimerDeadlineProp->setValue($H2IdleZero, 0);
               $expireBeforeIdleDeadlineZero = $H2IdleZero->expireCalls;
            }

            return '';
         };
         fwrite(
            $cIdleZero,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock)
         );
         $ConnIdleZero->reading($sIdleZero);
         $idlePipelinedDeadlineZero = $expireBeforeIdleDeadlineZero >= 0
            && $H2IdleZero->expireCalls === $expireBeforeIdleDeadlineZero + 1;
         $Select->cancel($dummyTimer);
         $TimerIdProp->setValue($H2IdleZero, 0);
         foreach ([5, 7] as $cid) {
            if (isSet($H2IdleZero->Streams[$cid])) {
               $H2IdleZero->Streams[$cid]->close();
               unset($H2IdleZero->Streams[$cid]);
               $H2IdleZero->opened--;
            }
         }

         // Subcase 3: pipelined idleDeadline > 0, timer === 0, due (past) idleDeadline fails connection on frame 1
         [$ConnIdleDue, $sIdleDue, $cIdleDue] = $makePair();
         $H2IdleDue = new class extends Decoder_HTTP2 {
            public int $expireCalls = 0;

            protected function expire (): bool
            {
               $this->expireCalls++;

               return parent::expire();
            }
         };
         $ConnIdleDue->Decoder = $H2IdleDue;
         $ConnIdleDue->decoded = $H2IdleDue;
         TCP_Server_CLI::$Decoder = $H2IdleDue;
         fwrite($cIdleDue, $preface);
         $ConnIdleDue->reading($sIdleDue);
         $H2IdleDue->expireCalls = 0;
         $expireBeforeIdleDue = -1;
         SAPI::$Handler = static function () use ($H2IdleDue, $ConnIdleDue, $IdleDeadlineProp, $TimerIdProp, $TimerDeadlineProp, $Select, &$expireBeforeIdleDue): string {
            $Req = HTTP_Server_CLI::$Request;
            $Res = (new Response)(code: 200, body: 'ok');
            $len = null;
            $wire = Encoder_HTTP2::frame($Res, 200, $Req, [], $ConnIdleDue, $len);
            if ($Req->stream === 1) {
               $tid = $TimerIdProp->getValue($H2IdleDue);
               if (is_int($tid) && $tid > 0) {
                  $Select->cancel($tid);
               }
               $IdleDeadlineProp->setValue($H2IdleDue, (int) hrtime(true) - 1_000_000);
               $TimerIdProp->setValue($H2IdleDue, 0);
               $TimerDeadlineProp->setValue($H2IdleDue, (int) hrtime(true) + 30_000_000_000);
               $expireBeforeIdleDue = $H2IdleDue->expireCalls;
            }

            return $wire;
         };
         fwrite(
            $cIdleDue,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $getBlock)
         );
         $ConnIdleDue->reading($sIdleDue);
         $idlePipelinedTimerZeroDue = $expireBeforeIdleDue >= 0
            && $H2IdleDue->expireCalls === $expireBeforeIdleDue + 1
            && $ConnIdleDue->rejected === true;
         TCP_Server_CLI::$connectionIdleTimeout = 0;

         // R1-CC-2: Subclass Decoder_HTTP2::permit() override is still invoked on requests 2+ even when HPACKBuffers->retained === capacity
         [$ConnPerm, $sPerm, $cPerm] = $makePair();
         $H2SubPermit = new class extends Decoder_HTTP2 {
            public int $hpackPermitCalls = 0;

            public function permit (Buffers $Buffers, int $bytes): bool
            {
               if ($Buffers === $this->HPACKBuffers) {
                  $this->hpackPermitCalls++;
               }

               return parent::permit($Buffers, $bytes);
            }
         };
         $ConnPerm->Decoder = $H2SubPermit;
         $ConnPerm->decoded = $H2SubPermit;
         $H2SubPermit->decode($ConnPerm, $preface, strlen($preface));
         foreach ([1, 3, 5] as $pSid) {
            $wG = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $pSid, $getBlock);
            $H2SubPermit->decode($ConnPerm, $wG, strlen($wG));
            $H2SubPermit->Streams[$pSid]->close();
            unset($H2SubPermit->Streams[$pSid]);
            $H2SubPermit->opened--;
         }
         $subclassPermitCalledAll = $H2SubPermit->hpackPermitCalls === 3;

         // R1-PERF-3 / R1-TP-7: Fire reused $Timer ($this->tick(...)) LIVE across two backdated deadlines via Timers::tick()
         [$ConnLive, $sLive, $cLive] = $makePair();
         $H2Live = new Decoder_HTTP2;
         $ConnLive->Decoder = $H2Live;
         $ConnLive->decoded = $H2Live;
         $liveWire = $preface
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postBlock)
            . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $postBlock);
         $H2Live->decode($ConnLive, $liveWire, strlen($liveWire));
         $liveClosure1 = $TimerClosureProp->getValue($H2Live);
         $H2Live->Streams[1]->deadline = (int) hrtime(true) - 1_000_000;
         $watchInv($H2Live);
         $Timers->tick();
         $liveAfterFirstFire = isSet($H2Live->Streams[1]) === false
            && isSet($H2Live->Streams[3]) === true
            && $TimerIdProp->getValue($H2Live) > 0
            && $TimerDeadlineProp->getValue($H2Live) === $H2Live->Streams[3]->deadline
            && $TimerClosureProp->getValue($H2Live) === $liveClosure1;
         $H2Live->Streams[3]->deadline = (int) hrtime(true) - 1_000_000;
         $watchInv($H2Live);
         $Timers->tick();
         $liveAfterSecondFire = isSet($H2Live->Streams[3]) === false
            && $H2Live->opened === 0
            && $TimerIdProp->getValue($H2Live) === 0
            && $TimerDeadlineProp->getValue($H2Live) === 0
            && $TimerClosureProp->getValue($H2Live) === null;
         $liveTickReusedOk = $liveClosure1 instanceof Closure && $liveAfterFirstFire && $liveAfterSecondFire;

         // Pipelined re-entry (pipelineDepth > 0) skips expire(), mid-batch (pipelineDepth === 1) expires backdated deadline (R1-TP-5),
         // and frame 0 still expires backdated deadlines
         [$ConnP, $sP, $cP] = $makePair();
         $H2P = new class extends Decoder_HTTP2 {
            public int $expireCalls = 0;

            protected function expire (): bool
            {
               $this->expireCalls++;

               return parent::expire();
            }
         };
         $ConnP->Decoder = $H2P;
         $ConnP->decoded = $H2P;
         TCP_Server_CLI::$Decoder = $H2P;
         SAPI::$Handler = static function () use ($H2P, $ConnP): string {
            $Req = HTTP_Server_CLI::$Request;
            $Res = (new Response)(code: 200, body: 'ok');
            $len = null;

            return Encoder_HTTP2::frame($Res, 200, $Req, [], $ConnP, $len);
         };
         // Open incomplete stream 1 (arming future timer), then pipeline 3 GET streams in one read
         fwrite($cP, $preface . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postBlock));
         $ConnP->reading($sP);
         $H2P->expireCalls = 0;
         fwrite(
            $cP,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getBlock)
         );
         $ConnP->reading($sP);
         // Frame 0 (depth 0) runs expire() once; frames 1 & 2 (depth 1, 2) skip expire()!
         $pipelinedSkippedExpire = $H2P->expireCalls === 1;
         // R1-TP-5: Mid-batch (pipelineDepth === 1) backdating Streams[1]->deadline + timerDeadline on stream 9 triggers expire() on frame 1 (stream 11)
         $H2P->expireCalls = 0;
         SAPI::$Handler = static function () use ($H2P, $ConnP, $TimerDeadlineProp): string {
            $Req = HTTP_Server_CLI::$Request;
            if ($Req->stream === 9 && isSet($H2P->Streams[1])) {
               $past = (int) hrtime(true) - 1_000_000;
               $H2P->Streams[1]->deadline = $past;
               $TimerDeadlineProp->setValue($H2P, $past);
            }
            $Res = (new Response)(code: 200, body: 'ok');
            $len = null;

            return Encoder_HTTP2::frame($Res, 200, $Req, [], $ConnP, $len);
         };
         fwrite(
            $cP,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 9, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 11, $getBlock)
         );
         $ConnP->reading($sP);
         $midBatchExpiredBackdated = $H2P->expireCalls === 2 && isSet($H2P->Streams[1]) === false;
         // Frame 0 with backdated deadline MUST still run expire() and reset stream 13
         fwrite($cP, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 13, $postBlock));
         $ConnP->reading($sP);
         $H2P->Streams[13]->deadline = (int) hrtime(true) - 1_000_000;
         $H2P->expireCalls = 0;
         $wPing = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '12345678');
         $H2P->decode($ConnP, $wPing, strlen($wPing));
         $frame0ExpiredBackdated = $H2P->expireCalls === 1 && isSet($H2P->Streams[13]) === false;

         // R2-TP-4: Pipelined incompleteCount > 0 with timer === 0 and future timerDeadline expires due stream 15 on frame 1
         fwrite($cP, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 15, $postBlock));
         $ConnP->reading($sP);
         $H2P->expireCalls = 0;
         $expireBeforeIncTimerZero = -1;
         SAPI::$Handler = static function () use ($H2P, $ConnP, $TimerIdProp, $Select, &$expireBeforeIncTimerZero): string {
            $Req = HTTP_Server_CLI::$Request;
            if ($Req->stream === 17 && isSet($H2P->Streams[15])) {
               $tid = $TimerIdProp->getValue($H2P);
               if (is_int($tid) && $tid > 0) {
                  $Select->cancel($tid);
               }
               $TimerIdProp->setValue($H2P, 0);
               $H2P->Streams[15]->deadline = (int) hrtime(true) - 1_000_000;
               $expireBeforeIncTimerZero = $H2P->expireCalls;
            }
            $Res = (new Response)(code: 200, body: 'ok');
            $len = null;

            return Encoder_HTTP2::frame($Res, 200, $Req, [], $ConnP, $len);
         };
         fwrite(
            $cP,
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 17, $getBlock)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 19, $getBlock)
         );
         $ConnP->reading($sP);
         $incompletePipelinedTimerZero = $expireBeforeIncTimerZero >= 0
            && $H2P->expireCalls === $expireBeforeIncTimerZero + 1
            && isSet($H2P->Streams[15]) === false;

         // WeakReference refcount destruction proof (gc_disable()): disconnect(), fail(), disarm, AND tick() early-return (R1-PERF-3 / R2-TP-4)
         gc_disable();
         $weakDiscFreed = false;
         $weakFailFreed = false;
         $weakDisarmFreed = false;
         $weakTickRejectedFreed = false;
         $weakTickClosedFreed = false;
         try {
            $makeArmedDecoder = static function () use ($preface, $postBlock, $TimerClosureProp): array {
               $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($Pair === false) {
                  throw new RuntimeException('socket pair failed');
               }
               stream_set_blocking($Pair[0], false);
               stream_set_blocking($Pair[1], false);
               $Conn = new Connection($Pair[0], '127.0.0.1', 55391);
               $Dec = new Decoder_HTTP2;
               $Conn->Decoder = $Dec;
               $Conn->decoded = $Dec;
               $w = $preface . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postBlock);
               $Dec->decode($Conn, $w, strlen($w));
               $armed = $TimerClosureProp->getValue($Dec) instanceof Closure;

               return [$Conn, $Dec, $Pair[0], $Pair[1], $armed];
            };

            // Path 1: disconnect()
            [$cD, $dD, $sockD0, $sockD1, $armedD] = $makeArmedDecoder();
            $weakD = WeakReference::create($dD);
            $dD->disconnect();
            $cD->Decoder = null;
            $cD->decoded = null;
            $cD->close();
            unset($cD, $dD);
            if (is_resource($sockD0)) {
               fclose($sockD0);
            }
            if (is_resource($sockD1)) {
               fclose($sockD1);
            }
            $weakDiscFreed = $armedD && $weakD->get() === null;

            // Path 2: fail()
            [$cF, $dF, $sockF0, $sockF1, $armedF] = $makeArmedDecoder();
            $weakF = WeakReference::create($dF);
            // Trigger protocol error -> fail()
            $badFrame = Frame::pack(HTTP2::FRAME_PING, 0, 1, '12345678');
            $stFail = $dF->decode($cF, $badFrame, strlen($badFrame));
            $cF->Decoder = null;
            $cF->decoded = null;
            $cF->close();
            unset($cF, $dF);
            if (is_resource($sockF0)) {
               fclose($sockF0);
            }
            if (is_resource($sockF1)) {
               fclose($sockF1);
            }
            $weakFailFreed = $armedF && $stFail === States::Rejected && $weakF->get() === null;

            // Path 3 (R1-PERF-3): disarm clears $Timer = null -> freed by refcount WITHOUT calling disconnect()
            [$cN, $dN, $sockN0, $sockN1, $armedN] = $makeArmedDecoder();
            $weakN = WeakReference::create($dN);
            $wEndN = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'fin');
            $dN->decode($cN, $wEndN, strlen($wEndN));
            $disarmedN = $TimerIdProp->getValue($dN) === 0 && $TimerClosureProp->getValue($dN) === null;
            $dN->Streams[1]->close();
            unset($dN->Streams[1]);
            $dN->opened--;
            $cN->Decoder = null;
            $cN->decoded = null;
            $cN->close();
            unset($cN, $dN);
            if (is_resource($sockN0)) {
               fclose($sockN0);
            }
            if (is_resource($sockN1)) {
               fclose($sockN1);
            }
            $weakDisarmFreed = $armedN && $disarmedN && $weakN->get() === null;

            // Path 4a (R2-TP-4 / DEC_M15): tick() fires on a rejected connection -> clears $Timer = null -> freed by refcount
            [$cTR, $dTR, $sockTR0, $sockTR1, $armedTR] = $makeArmedDecoder();
            $weakTR = WeakReference::create($dTR);
            $dTR->Streams[1]->deadline = (int) hrtime(true) - 1_000_000;
            $watchInv($dTR);
            $cTR->rejected = true;
            $Timers->tick();
            $timerClearedTR = $TimerClosureProp->getValue($dTR) === null;
            $dTR->Streams[1]->close();
            unset($dTR->Streams[1]);
            $dTR->opened--;
            $cTR->Decoder = null;
            $cTR->decoded = null;
            $cTR->close();
            unset($cTR, $dTR);
            if (is_resource($sockTR0)) {
               fclose($sockTR0);
            }
            if (is_resource($sockTR1)) {
               fclose($sockTR1);
            }
            $weakTickRejectedFreed = $armedTR && $timerClearedTR && $weakTR->get() === null;

            // Path 4b (R2-TP-4 / DEC_M15): tick() fires on a closed connection status -> clears $Timer = null -> freed by refcount
            [$cTC, $dTC, $sockTC0, $sockTC1, $armedTC] = $makeArmedDecoder();
            $weakTC = WeakReference::create($dTC);
            $dTC->Streams[1]->deadline = (int) hrtime(true) - 1_000_000;
            $watchInv($dTC);
            $cTC->status = Connections::STATUS_CLOSED;
            $Timers->tick();
            $timerClearedTC = $TimerClosureProp->getValue($dTC) === null;
            $dTC->Streams[1]->close();
            unset($dTC->Streams[1]);
            $dTC->opened--;
            $cTC->Decoder = null;
            $cTC->decoded = null;
            $cTC->close();
            unset($cTC, $dTC);
            if (is_resource($sockTC0)) {
               fclose($sockTC0);
            }
            if (is_resource($sockTC1)) {
               fclose($sockTC1);
            }
            $weakTickClosedFreed = $armedTC && $timerClearedTC && $weakTC->get() === null;
         }
         finally {
            if ($gcWasEnabled) {
               gc_enable();
            }
         }

         yield new Assertion(
            description: 'B: OL-H2-13 watch()/expire() guards eliminate churn, reuse $Timer (tick()), fix R1-CC-1/R1-PERF-2/R1-CC-2, and free Decoder_HTTP2 by refcount on disconnect(), fail() & disarm'
         )
            ->expect([
               'open20_no_churn' => $open20NoChurn,
               'after_end15_no_churn' => $afterEnd15,
               'after_end1_reused_closure' => $afterEnd1,
               'after_trail3' => $afterTrail3,
               'lowered_rearmed' => $loweredRearmed,
               'disarmed_all' => $disarmedAll,
               'idle_end_data_watched' => $idleEndDataWatched,
               'idle_end_trail_watched' => $idleEndTrailWatched,
               'timer_zero_rearmed' => $timerZeroRearmed,
               'last_incomplete_data_disarmed' => $lastIncompleteDataDisarmed,
               'last_incomplete_trail_disarmed' => $lastIncompleteTrailDisarmed,
               'r1_cc1_regression' => $r1cc1RegressionOk,
               'idle_open_skipped_watch' => $idleOpenSkippedWatch,
               'idle_pipelined_skipped_expire' => $idlePipelinedSkippedExpire,
               'idle_mid_batch_expired' => $idleMidBatchExpired,
               'idle_pipelined_timer_zero' => $idlePipelinedTimerZero,
               'idle_pipelined_deadline_zero' => $idlePipelinedDeadlineZero,
               'idle_pipelined_timer_zero_due' => $idlePipelinedTimerZeroDue,
               'subclass_permit_called_all' => $subclassPermitCalledAll,
               'live_tick_reused' => $liveTickReusedOk,
               'pipelined_skipped_expire' => $pipelinedSkippedExpire,
               'mid_batch_expired_backdated' => $midBatchExpiredBackdated,
               'frame0_expired_backdated' => $frame0ExpiredBackdated,
               'incomplete_pipelined_timer_zero' => $incompletePipelinedTimerZero,
               'weak_disconnect_freed' => $weakDiscFreed,
               'weak_fail_freed' => $weakFailFreed,
               'weak_disarm_freed' => $weakDisarmFreed,
               'weak_tick_rejected_freed' => $weakTickRejectedFreed,
               'weak_tick_closed_freed' => $weakTickClosedFreed,
            ])
            ->to->be([
               'open20_no_churn' => true,
               'after_end15_no_churn' => true,
               'after_end1_reused_closure' => true,
               'after_trail3' => true,
               'lowered_rearmed' => true,
               'disarmed_all' => true,
               'idle_end_data_watched' => true,
               'idle_end_trail_watched' => true,
               'timer_zero_rearmed' => true,
               'last_incomplete_data_disarmed' => true,
               'last_incomplete_trail_disarmed' => true,
               'r1_cc1_regression' => true,
               'idle_open_skipped_watch' => true,
               'idle_pipelined_skipped_expire' => true,
               'idle_mid_batch_expired' => true,
               'idle_pipelined_timer_zero' => true,
               'idle_pipelined_deadline_zero' => true,
               'idle_pipelined_timer_zero_due' => true,
               'subclass_permit_called_all' => true,
               'live_tick_reused' => true,
               'pipelined_skipped_expire' => true,
               'mid_batch_expired_backdated' => true,
               'frame0_expired_backdated' => true,
               'incomplete_pipelined_timer_zero' => true,
               'weak_disconnect_freed' => true,
               'weak_fail_freed' => true,
               'weak_disarm_freed' => true,
               'weak_tick_rejected_freed' => true,
               'weak_tick_closed_freed' => true,
            ])
            ->assert();

         // ====================================================================
         // (C) Encoder_HTTP2 1-frame prefix cache
         // ====================================================================
         $resetEncoderCache();
         [$ConnE, $sE, $cE] = $makePair();
         $H2E = new Decoder_HTTP2;
         $ConnE->decoded = $H2E;
         // ! Feed real wire SETTINGS_HEADER_TABLE_SIZE=0 so section C exercises the static context-free 1-frame prefix cache
         $zeroWireE = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, pack('nN', 1, 0));
         $H2E->decode($ConnE, $zeroWireE, strlen($zeroWireE));
         $H2E->outbox = '';
         if ($H2E->prepend() !== "\x20") {
            throw new RuntimeException('Expected \\x20 Dynamic Table Size Update after wire SETTINGS_HEADER_TABLE_SIZE=0.');
         }

         $decodeHeaderMap = static function (string $payload): array {
            $pairs = (new HPACK)->decode($payload, 16_384) ?? [];
            $map = [];
            foreach ($pairs as [$n, $v]) {
               $map[$n] = $v;
            }

            return $map;
         };

         $frameWith = static function (
            int $sid,
            string $method,
            int $code,
            array $headers,
            string $body,
            null|string $cookie = null,
            string $outbox = '',
            null|Disconnecting $Owner = null
         ) use ($ConnE, $H2E, $parseFrames): array {
            $H2E->window = 1 << 20;
            $H2E->outbox = $outbox;
            $Stream = new Stream($sid, 1 << 20, $H2E->Local->window, $H2E->Bodies);
            $Stream->Owner = $Owner;
            $H2E->Streams[$sid] = $Stream;
            $H2E->opened++;

            $Req = new Request;
            $Req->method = $method;
            $Req->stream = $sid;

            $Res = new Response;
            $Res->reset($ConnE, $Req);
            // R1-TP-4: pin Date preset so $Header->raw never mutates across a wall-clock second
            $Res->Header->preset('Date', 'Sat, 19 Dec 2026 00:00:00 GMT');
            foreach ($headers as $k => $v) {
               $Res->Header->set($k, $v);
            }
            if ($cookie !== null) {
               $Res->Header->queue('Set-Cookie', $cookie);
            }
            $Res(code: $code, body: $body);

            $len = null;
            $wire = Encoder_HTTP2::frame($Res, $code, $Req, [], $ConnE, $len);
            [$frames, $complete] = $parseFrames($wire);

            return [
               'wire' => $wire,
               'len' => $len,
               'frames' => $frames,
               'complete' => $complete,
               'outboxLeft' => $H2E->outbox,
            ];
         };

         $ackFrame = Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0);

         // 1. Cache hit across streams 1, 3, 5 + decode emitted HEADERS & assert exact types/flags (R2-TP-3)
         $e1 = $frameWith(1, 'GET', 200, ['Content-Type' => 'text/plain'], 'hello');
         $cachedH1 = $EncProps['cachedHeaders']->getValue(null);
         $cachedD1 = $EncProps['cachedData']->getValue(null);
         $e3 = $frameWith(3, 'GET', 200, ['Content-Type' => 'text/plain'], 'hello');
         $e5 = $frameWith(5, 'GET', 200, ['Content-Type' => 'text/plain'], 'hello');
         $hdr1 = $decodeHeaderMap($e1['frames'][0]['payload']);
         $cacheHitMultiStream = $cachedH1 !== '' && $cachedD1 !== ''
            && $e1['complete'] && $e3['complete'] && $e5['complete']
            && $e1['len'] === strlen($e1['wire'])
            && count($e1['frames']) === 2 && count($e3['frames']) === 2 && count($e5['frames']) === 2
            && $e1['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $e1['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS
            && $e1['frames'][1]['type'] === HTTP2::FRAME_DATA && $e1['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM
            && $e3['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $e3['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS
            && $e3['frames'][1]['type'] === HTTP2::FRAME_DATA && $e3['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM
            && $e5['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $e5['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS
            && $e5['frames'][1]['type'] === HTTP2::FRAME_DATA && $e5['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM
            && $e1['frames'][0]['stream'] === 1 && $e1['frames'][1]['stream'] === 1 && $e1['frames'][1]['payload'] === 'hello'
            && $e3['frames'][0]['stream'] === 3 && $e3['frames'][1]['stream'] === 3 && $e3['frames'][1]['payload'] === 'hello'
            && $e5['frames'][0]['stream'] === 5 && $e5['frames'][1]['stream'] === 5 && $e5['frames'][1]['payload'] === 'hello'
            && $e1['frames'][0]['payload'] === $e3['frames'][0]['payload']
            && $e3['frames'][0]['payload'] === $e5['frames'][0]['payload']
            && ($hdr1[':status'] ?? null) === '200'
            && ($hdr1['content-type'] ?? null) === 'text/plain';

         // 2. HEAD on same cacheable (200, text/plain, size=5) populates $cachedEndHeaders without disturbing $cachedHeaders/$cachedData
         $eHead7 = $frameWith(7, 'HEAD', 200, ['Content-Type' => 'text/plain'], 'hello');
         $cachedEnd1 = $EncProps['cachedEndHeaders']->getValue(null);
         $eHead9 = $frameWith(9, 'HEAD', 200, ['Content-Type' => 'text/plain'], 'hello');
         $eGet11 = $frameWith(11, 'GET', 200, ['Content-Type' => 'text/plain'], 'hello');
         $headIsolationOk = $cachedEnd1 !== ''
            && $EncProps['cachedHeaders']->getValue(null) === $cachedH1
            && $EncProps['cachedData']->getValue(null) === $cachedD1
            && $eHead7['complete'] && count($eHead7['frames']) === 1
            && $eHead7['frames'][0]['type'] === HTTP2::FRAME_HEADERS
            && $eHead7['frames'][0]['flags'] === (HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM)
            && $eHead9['complete'] && count($eHead9['frames']) === 1
            && $eHead9['frames'][0]['type'] === HTTP2::FRAME_HEADERS
            && $eHead9['frames'][0]['flags'] === (HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM)
            && $eHead9['frames'][0]['stream'] === 9
            && $eGet11['complete'] && count($eGet11['frames']) === 2
            && $eGet11['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $eGet11['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS
            && $eGet11['frames'][1]['type'] === HTTP2::FRAME_DATA && $eGet11['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM
            && $eGet11['frames'][1]['payload'] === 'hello';

         // 3. Non-cacheable responses (Set-Cookie + non-empty $outbox + > 2048 B header) NEVER reuse or clobber cached prefixes (R2-TP-3)
         $eCookie = $frameWith(13, 'GET', 200, ['Content-Type' => 'text/plain'], 'secret-body-123', 'sid=abc');
         $hdrCookie = $decodeHeaderMap($eCookie['frames'][0]['payload']);
         $eCookieOutbox = $frameWith(47, 'GET', 200, ['Content-Type' => 'text/plain'], 'secret-body-123', 'sid=abc', $ackFrame);
         $hdrCookieOutbox = $decodeHeaderMap($eCookieOutbox['frames'][1]['payload']);
         $bigHdrs = [];
         for ($i = 0; $i < 6; $i++) {
            $bigHdrs["X-Large-{$i}"] = str_repeat('q', 400);
         }
         $eBig = $frameWith(15, 'GET', 200, $bigHdrs, 'big-body-payload');
         $nonCacheableIsolated = $EncProps['cachedHeaders']->getValue(null) === $cachedH1
            && $EncProps['cachedData']->getValue(null) === $cachedD1
            && $EncProps['cachedEndHeaders']->getValue(null) === $cachedEnd1
            && $eCookie['complete'] && $eCookie['len'] === strlen($eCookie['wire'])
            && count($eCookie['frames']) === 2
            && $eCookie['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $eCookie['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS && $eCookie['frames'][0]['stream'] === 13
            && $eCookie['frames'][1]['type'] === HTTP2::FRAME_DATA && $eCookie['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM && $eCookie['frames'][1]['stream'] === 13
            && $eCookie['frames'][1]['payload'] === 'secret-body-123'
            && ($hdrCookie[':status'] ?? null) === '200'
            && ($hdrCookie['content-type'] ?? null) === 'text/plain'
            && ($hdrCookie['set-cookie'] ?? null) === 'sid=abc'
            && $eCookieOutbox['complete'] && $eCookieOutbox['len'] === strlen($eCookieOutbox['wire'])
            && count($eCookieOutbox['frames']) === 3
            && $eCookieOutbox['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eCookieOutbox['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eCookieOutbox['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eCookieOutbox['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eCookieOutbox['frames'][1]['stream'] === 47
            && $eCookieOutbox['frames'][2]['type'] === HTTP2::FRAME_DATA && $eCookieOutbox['frames'][2]['flags'] === HTTP2::FLAG_END_STREAM && $eCookieOutbox['frames'][2]['stream'] === 47
            && $eCookieOutbox['frames'][2]['payload'] === 'secret-body-123'
            && $eCookieOutbox['outboxLeft'] === ''
            && ($hdrCookieOutbox[':status'] ?? null) === '200'
            && ($hdrCookieOutbox['content-type'] ?? null) === 'text/plain'
            && ($hdrCookieOutbox['set-cookie'] ?? null) === 'sid=abc'
            && $eBig['complete'] && count($eBig['frames']) === 2
            && $eBig['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $eBig['frames'][0]['flags'] === HTTP2::FLAG_END_HEADERS
            && $eBig['frames'][1]['type'] === HTTP2::FRAME_DATA && $eBig['frames'][1]['flags'] === HTTP2::FLAG_END_STREAM
            && $eBig['frames'][1]['payload'] === 'big-body-payload';

         // 4. Cacheable miss invalidates all 3 prefixes and repopulates exact new lengths
         $eMiss = $frameWith(17, 'GET', 201, ['Content-Type' => 'application/json'], '{"ok":true}');
         $hdrMiss = $decodeHeaderMap($eMiss['frames'][0]['payload']);
         $missInvalidated = $EncProps['cachedHeaders']->getValue(null) !== $cachedH1
            && $EncProps['cachedData']->getValue(null) !== $cachedD1
            && $EncProps['cachedEndHeaders']->getValue(null) === ''
            && $eMiss['complete'] && count($eMiss['frames']) === 2 && $eMiss['frames'][1]['payload'] === '{"ok":true}'
            && ($hdrMiss[':status'] ?? null) === '201'
            && ($hdrMiss['content-type'] ?? null) === 'application/json';
         // Empty-body miss (204) invalidates $cachedHeaders/$cachedData and populates $cachedEndHeaders
         $e204 = $frameWith(19, 'GET', 204, [], '');
         $cachedEnd204 = $EncProps['cachedEndHeaders']->getValue(null);
         $hdr204 = $decodeHeaderMap($e204['frames'][0]['payload']);
         $empty204Ok = $EncProps['cachedHeaders']->getValue(null) === ''
            && $EncProps['cachedData']->getValue(null) === ''
            && $cachedEnd204 !== ''
            && $e204['complete'] && count($e204['frames']) === 1
            && $e204['frames'][0]['type'] === HTTP2::FRAME_HEADERS
            && $e204['frames'][0]['stream'] === 19
            && $e204['frames'][0]['flags'] === (HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM)
            && ($hdr204[':status'] ?? null) === '204';

         // 4b. R1-TP-3 & R1-CC-5 & R2-TP-3: Non-cacheable 204 & HEAD with Set-Cookie after priming $cachedEndHeaders, empty AND non-empty $outbox
         $e204Cookie = $frameWith(29, 'GET', 204, [], '', 'sid=abc1234567890');
         $hdr204Cookie = $decodeHeaderMap($e204Cookie['frames'][0]['payload']);
         $e204CookieOutbox = $frameWith(31, 'GET', 204, [], '', 'sid=abc1234567890', $ackFrame);
         $hdr204CookieOutbox = $decodeHeaderMap($e204CookieOutbox['frames'][1]['payload']);
         $eHeadCookie = $frameWith(33, 'HEAD', 200, ['Content-Type' => 'text/plain'], 'hello', 'sid=abc1234567890');
         $hdrHeadCookie = $decodeHeaderMap($eHeadCookie['frames'][0]['payload']);
         $eHeadCookieOutbox = $frameWith(35, 'HEAD', 200, ['Content-Type' => 'text/plain'], 'hello', 'sid=abc1234567890', $ackFrame);
         $hdrHeadCookieOutbox = $decodeHeaderMap($eHeadCookieOutbox['frames'][1]['payload']);
         $endHeaderFlags = HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM;
         $nonCacheableEmptyHeadOk = $EncProps['cachedEndHeaders']->getValue(null) === $cachedEnd204
            && $e204Cookie['complete'] && $e204Cookie['len'] === strlen($e204Cookie['wire']) && count($e204Cookie['frames']) === 1
            && $e204Cookie['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $e204Cookie['frames'][0]['flags'] === $endHeaderFlags && $e204Cookie['frames'][0]['stream'] === 29
            && ($hdr204Cookie[':status'] ?? null) === '204' && ($hdr204Cookie['set-cookie'] ?? null) === 'sid=abc1234567890'
            && $e204CookieOutbox['complete'] && $e204CookieOutbox['len'] === strlen($e204CookieOutbox['wire']) && count($e204CookieOutbox['frames']) === 2
            && $e204CookieOutbox['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $e204CookieOutbox['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $e204CookieOutbox['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $e204CookieOutbox['frames'][1]['flags'] === $endHeaderFlags && $e204CookieOutbox['frames'][1]['stream'] === 31
            && $e204CookieOutbox['outboxLeft'] === ''
            && ($hdr204CookieOutbox[':status'] ?? null) === '204' && ($hdr204CookieOutbox['set-cookie'] ?? null) === 'sid=abc1234567890'
            && $eHeadCookie['complete'] && $eHeadCookie['len'] === strlen($eHeadCookie['wire']) && count($eHeadCookie['frames']) === 1
            && $eHeadCookie['frames'][0]['type'] === HTTP2::FRAME_HEADERS && $eHeadCookie['frames'][0]['flags'] === $endHeaderFlags && $eHeadCookie['frames'][0]['stream'] === 33
            && ($hdrHeadCookie[':status'] ?? null) === '200' && ($hdrHeadCookie['content-type'] ?? null) === 'text/plain' && ($hdrHeadCookie['set-cookie'] ?? null) === 'sid=abc1234567890'
            && $eHeadCookieOutbox['complete'] && $eHeadCookieOutbox['len'] === strlen($eHeadCookieOutbox['wire']) && count($eHeadCookieOutbox['frames']) === 2
            && $eHeadCookieOutbox['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eHeadCookieOutbox['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eHeadCookieOutbox['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eHeadCookieOutbox['frames'][1]['flags'] === $endHeaderFlags && $eHeadCookieOutbox['frames'][1]['stream'] === 35
            && $eHeadCookieOutbox['outboxLeft'] === ''
            && ($hdrHeadCookieOutbox[':status'] ?? null) === '200' && ($hdrHeadCookieOutbox['content-type'] ?? null) === 'text/plain' && ($hdrHeadCookieOutbox['set-cookie'] ?? null) === 'sid=abc1234567890';

         // 4c. HEAD -> GET reverse order on clean cache
         $resetEncoderCache();
         $eHeadFirst = $frameWith(37, 'HEAD', 200, ['Content-Type' => 'text/plain'], 'reverse');
         $cachedEndFirst = $EncProps['cachedEndHeaders']->getValue(null);
         $cachedHdrBeforeGet = $EncProps['cachedHeaders']->getValue(null);
         $eGetSecond = $frameWith(39, 'GET', 200, ['Content-Type' => 'text/plain'], 'reverse');
         $hdrGetSecond = $decodeHeaderMap($eGetSecond['frames'][0]['payload']);
         $headThenGetOk = $cachedEndFirst !== ''
            && $cachedHdrBeforeGet === ''
            && $EncProps['cachedEndHeaders']->getValue(null) === $cachedEndFirst
            && $EncProps['cachedHeaders']->getValue(null) !== ''
            && $EncProps['cachedData']->getValue(null) !== ''
            && $eHeadFirst['complete'] && count($eHeadFirst['frames']) === 1
            && $eGetSecond['complete'] && count($eGetSecond['frames']) === 2
            && ($hdrGetSecond[':status'] ?? null) === '200'
            && ($hdrGetSecond['content-type'] ?? null) === 'text/plain'
            && $eGetSecond['frames'][1]['payload'] === 'reverse';

         // 5. Non-empty $outbox prepended ahead of cached body & cached empty frames + $Finish slow path (sibling open & Owner appending to $outbox)
         $frameWith(21, 'GET', 200, ['Content-Type' => 'text/plain'], 'world'); // prime cache
         $eOutboxBody = $frameWith(23, 'GET', 200, ['Content-Type' => 'text/plain'], 'world', null, $ackFrame);
         $frameWith(25, 'GET', 204, [], ''); // prime empty cache
         $eOutboxEmpty = $frameWith(27, 'GET', 204, [], '', null, $ackFrame);
         // $Finish slow path case 1: sibling stream open during frame() with non-empty $outbox
         $Sibling = new Stream(41, 1 << 20, $H2E->Local->window, $H2E->Bodies);
         $H2E->Streams[41] = $Sibling;
         $H2E->opened++;
         $eSlowSibling = $frameWith(43, 'GET', 200, ['Content-Type' => 'text/plain'], 'slow-sib', null, $ackFrame);
         $Sibling->close();
         unset($H2E->Streams[41]);
         $H2E->opened--;
         // $Finish slow path case 2: $Stream->Owner appends a PING ACK to $H2E->outbox during Stream::close()
         $pingAck = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'ownerack');
         $OwnerOutbox = new class ($H2E, $pingAck) implements Disconnecting {
            private Decoder_HTTP2 $H2;
            private string $frame;

            public function __construct (Decoder_HTTP2 $H2, string $frame)
            {
               $this->H2 = $H2;
               $this->frame = $frame;
            }

            public function disconnect (): void
            {
               $this->H2->outbox .= $this->frame;
            }
         };
         $eSlowOwner = $frameWith(45, 'GET', 200, ['Content-Type' => 'text/plain'], 'slow-own', null, $ackFrame, $OwnerOutbox);
         // $Finish slow path case 3 (R2-TP-3 / ENC_M14): multi-frame body (> Remote->frame) keeps $outbox non-empty into $Finish
         $multiBody = str_repeat('m', 17_000);
         $SiblingMulti = new Stream(49, 1 << 20, $H2E->Local->window, $H2E->Bodies);
         $H2E->Streams[49] = $SiblingMulti;
         $H2E->opened++;
         $eSlowMulti = $frameWith(51, 'GET', 200, ['Content-Type' => 'text/plain'], $multiBody, null, $ackFrame);
         $SiblingMulti->close();
         unset($H2E->Streams[49]);
         $H2E->opened--;
         // Multi-frame body with no sibling open (clean fast path $Finish with non-empty $outbox)
         $eFastMulti = $frameWith(53, 'GET', 200, ['Content-Type' => 'text/plain'], $multiBody, null, $ackFrame);
         $outboxPrependedOk = $eOutboxBody['complete']
            && count($eOutboxBody['frames']) === 3
            && $eOutboxBody['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eOutboxBody['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eOutboxBody['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eOutboxBody['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eOutboxBody['frames'][1]['stream'] === 23
            && $eOutboxBody['frames'][2]['type'] === HTTP2::FRAME_DATA && $eOutboxBody['frames'][2]['flags'] === HTTP2::FLAG_END_STREAM && $eOutboxBody['frames'][2]['payload'] === 'world'
            && $eOutboxBody['outboxLeft'] === ''
            && $eOutboxEmpty['complete']
            && count($eOutboxEmpty['frames']) === 2
            && $eOutboxEmpty['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eOutboxEmpty['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eOutboxEmpty['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eOutboxEmpty['frames'][1]['flags'] === $endHeaderFlags && $eOutboxEmpty['frames'][1]['stream'] === 27
            && $eOutboxEmpty['outboxLeft'] === ''
            && $eSlowSibling['complete']
            && count($eSlowSibling['frames']) === 3
            && $eSlowSibling['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eSlowSibling['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eSlowSibling['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eSlowSibling['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eSlowSibling['frames'][1]['stream'] === 43
            && $eSlowSibling['frames'][2]['type'] === HTTP2::FRAME_DATA && $eSlowSibling['frames'][2]['flags'] === HTTP2::FLAG_END_STREAM && $eSlowSibling['frames'][2]['payload'] === 'slow-sib'
            && $eSlowSibling['outboxLeft'] === ''
            && $eSlowOwner['complete']
            && count($eSlowOwner['frames']) === 4
            && $eSlowOwner['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eSlowOwner['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eSlowOwner['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eSlowOwner['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eSlowOwner['frames'][1]['stream'] === 45
            && $eSlowOwner['frames'][2]['type'] === HTTP2::FRAME_DATA && $eSlowOwner['frames'][2]['flags'] === HTTP2::FLAG_END_STREAM && $eSlowOwner['frames'][2]['payload'] === 'slow-own'
            && $eSlowOwner['frames'][3]['type'] === HTTP2::FRAME_PING && $eSlowOwner['frames'][3]['payload'] === 'ownerack'
            && $eSlowOwner['outboxLeft'] === ''
            && $eSlowMulti['complete']
            && $eSlowMulti['len'] === strlen($eSlowMulti['wire'])
            && count($eSlowMulti['frames']) === 4
            && $eSlowMulti['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eSlowMulti['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eSlowMulti['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eSlowMulti['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eSlowMulti['frames'][1]['stream'] === 51
            && $eSlowMulti['frames'][2]['type'] === HTTP2::FRAME_DATA && $eSlowMulti['frames'][2]['flags'] === 0 && $eSlowMulti['frames'][2]['stream'] === 51 && $eSlowMulti['frames'][2]['len'] === 16_384 && $eSlowMulti['frames'][2]['payload'] === substr($multiBody, 0, 16_384)
            && $eSlowMulti['frames'][3]['type'] === HTTP2::FRAME_DATA && $eSlowMulti['frames'][3]['flags'] === HTTP2::FLAG_END_STREAM && $eSlowMulti['frames'][3]['stream'] === 51 && $eSlowMulti['frames'][3]['len'] === 616 && $eSlowMulti['frames'][3]['payload'] === substr($multiBody, 16_384)
            && $eSlowMulti['outboxLeft'] === ''
            && $eFastMulti['complete']
            && $eFastMulti['len'] === strlen($eFastMulti['wire'])
            && count($eFastMulti['frames']) === 4
            && $eFastMulti['frames'][0]['type'] === HTTP2::FRAME_SETTINGS && $eFastMulti['frames'][0]['flags'] === HTTP2::FLAG_ACK
            && $eFastMulti['frames'][1]['type'] === HTTP2::FRAME_HEADERS && $eFastMulti['frames'][1]['flags'] === HTTP2::FLAG_END_HEADERS && $eFastMulti['frames'][1]['stream'] === 53
            && $eFastMulti['frames'][2]['type'] === HTTP2::FRAME_DATA && $eFastMulti['frames'][2]['flags'] === 0 && $eFastMulti['frames'][2]['stream'] === 53 && $eFastMulti['frames'][2]['len'] === 16_384 && $eFastMulti['frames'][2]['payload'] === substr($multiBody, 0, 16_384)
            && $eFastMulti['frames'][3]['type'] === HTTP2::FRAME_DATA && $eFastMulti['frames'][3]['flags'] === HTTP2::FLAG_END_STREAM && $eFastMulti['frames'][3]['stream'] === 53 && $eFastMulti['frames'][3]['len'] === 616 && $eFastMulti['frames'][3]['payload'] === substr($multiBody, 16_384)
            && $eFastMulti['outboxLeft'] === '';

         yield new Assertion(
            description: 'C: Encoder_HTTP2 1-frame prefix cache preserves wire framing across streams, HEAD/empty, non-cacheable, HEAD->GET, miss invalidation, and non-empty $outbox (fast & slow $Finish)'
         )
            ->expect([
               'hit_multi_stream' => $cacheHitMultiStream,
               'head_isolation' => $headIsolationOk,
               'non_cacheable_isolated' => $nonCacheableIsolated,
               'miss_invalidated' => $missInvalidated,
               'empty_204' => $empty204Ok,
               'non_cacheable_empty_head' => $nonCacheableEmptyHeadOk,
               'head_then_get' => $headThenGetOk,
               'outbox_prepended' => $outboxPrependedOk,
            ])
            ->to->be([
               'hit_multi_stream' => true,
               'head_isolation' => true,
               'non_cacheable_isolated' => true,
               'miss_invalidated' => true,
               'empty_204' => true,
               'non_cacheable_empty_head' => true,
               'head_then_get' => true,
               'outbox_prepended' => true,
            ])
            ->assert();

         // ====================================================================
         // (D) Ownership::$liveLifetimes fast path
         // ====================================================================
         $ScopesProp->setValue(null, null);
         $LiveLifetimesProp->setValue(null, 0);
         $BodiesD = new Bodies(1024, 1024);

         $mkOwner = static fn (): object => new class implements Disconnecting {
            public int $calls = 0;

            public function disconnect (): void
            {
               $this->calls++;
            }
         };

         // Sync Stream::close() leaves Ownership::$Scopes unallocated (null)
         $SyncStream = new Stream(1, 65_535, 65_535, $BodiesD);
         $SyncStream->close();
         $syncLeavesNull = $ScopesProp->getValue(null) === null && $LiveLifetimesProp->getValue(null) === 0;

         // Deferred attach increments $liveLifetimes; detach + close writes tombstone & decrements back to 0; late attach notified once
         $DefStream = new Stream(3, 65_535, 65_535, $BodiesD);
         $DefOwner = $mkOwner();
         Ownership::attach($DefStream, $DefOwner);
         $liveAfterAttach = $LiveLifetimesProp->getValue(null) === 1;
         Ownership::detach($DefStream, $DefOwner);
         $DefStream->close();
         $liveAfterDetachClose = $LiveLifetimesProp->getValue(null) === 0;
         $LateOwner = $mkOwner();
         Ownership::attach($DefStream, $LateOwner);
         $detachTombstoneOk = $liveAfterAttach && $liveAfterDetachClose && $DefOwner->calls === 0 && $LateOwner->calls === 1;

         // Active attached owner notified once on close() and decrements $liveLifetimes back to 0
         $ActStream = new Stream(5, 65_535, 65_535, $BodiesD);
         $ActOwner = $mkOwner();
         Ownership::attach($ActStream, $ActOwner);
         $actLive = $LiveLifetimesProp->getValue(null) === 1;
         $ActStream->close();
         $actDone = $actLive && $LiveLifetimesProp->getValue(null) === 0 && $ActOwner->calls === 1;

         // Two distinct Disconnecting owners on one Stream keep $liveLifetimes === 1 before close and 0 after close (M-OWN-5b)
         $MultiStream = new Stream(6, 65_535, 65_535, $BodiesD);
         $OwnerA = $mkOwner();
         $OwnerB = $mkOwner();
         Ownership::attach($MultiStream, $OwnerA);
         Ownership::attach($MultiStream, $OwnerB);
         $multiLiveBefore = $LiveLifetimesProp->getValue(null) === 1;
         $MultiStream->close();
         $multiOwnersOk = $multiLiveBefore
            && $LiveLifetimesProp->getValue(null) === 0
            && $OwnerA->calls === 1
            && $OwnerB->calls === 1;

         // Ownership::close() on a non-closed Stream (closed === false) still writes tombstone
         $ScopesProp->setValue(null, null);
         $OpenStream = new Stream(7, 65_535, 65_535, $BodiesD);
         Ownership::close($OpenStream);
         $LateOpen = $mkOwner();
         Ownership::attach($OpenStream, $LateOpen);
         $nonClosedStillTombstones = $ScopesProp->getValue(null) !== null
            && $LiveLifetimesProp->getValue(null) === 0
            && $LateOpen->calls === 1;

         // R1-CC-4: GC'd unclosed Lifetime empties $Scopes -> next close() resets $liveLifetimes to 0
         $ScopesProp->setValue(null, null);
         $LiveLifetimesProp->setValue(null, 0);
         $TmpStream = new Stream(8, 65_535, 65_535, $BodiesD);
         Ownership::attach($TmpStream, $mkOwner());
         $gcLiveBefore = $LiveLifetimesProp->getValue(null) === 1;
         unset($TmpStream);
         $HealStream = new Stream(9, 65_535, 65_535, $BodiesD);
         $HealStream->close();
         $gcSelfHealOk = $gcLiveBefore
            && $LiveLifetimesProp->getValue(null) === 0
            && $ScopesProp->getValue(null)->count() === 0;

         yield new Assertion(
            description: 'D: Ownership::$liveLifetimes skips WeakMap allocation on sync Stream::close() while preserving attach/detach/multi-owner/non-closed tombstones and GC self-heal'
         )
            ->expect([
               'sync_leaves_null' => $syncLeavesNull,
               'detach_tombstone' => $detachTombstoneOk,
               'active_notify_and_dec' => $actDone,
               'multi_owners' => $multiOwnersOk,
               'non_closed_tombstone' => $nonClosedStillTombstones,
               'gc_self_heal' => $gcSelfHealOk,
            ])
            ->to->be([
               'sync_leaves_null' => true,
               'detach_tombstone' => true,
               'active_notify_and_dec' => true,
               'multi_owners' => true,
               'non_closed_tombstone' => true,
               'gc_self_heal' => true,
            ])
            ->assert();

         // ====================================================================
         // (E) Request::adopt() & Header::adopt() dirty-instance overwrite
         // ====================================================================
         [$ConnR] = $makePair();
         $DirtyReq = new Request;
         $DirtyReq->adopt($ConnR, 'POST', '/old/item?k=old', ['host' => 'old.test', 'cookie' => 'old=1'], 'stale-body', 3);
         // Populate every lazy derivation and dirty state (including Body->position, input, waiting, streaming — R1-SEC-3 / M-REQ-2..3)
         $_ = $DirtyReq->URL;
         $_ = $DirtyReq->URN;
         $_ = $DirtyReq->query;
         $_ = $DirtyReq->queries;
         $oldCookie = $DirtyReq->Cookies->get('old');
         $oldInput = $DirtyReq->input;
         $DirtyReq->closeConnection = true;
         $DirtyReq->Body->position = 5;
         $DirtyReq->Body->waiting = true;
         $DirtyReq->Body->streaming = true;

         // Re-adopt empty-body GET
         $DirtyReq->adopt($ConnR, 'GET', '/fresh/path?x=2', ['host' => 'fresh.test', 'cookie' => 'new=2'], '', 7);
         $adoptEmptyClean = $oldCookie === '1'
            && $oldInput === 'stale-body'
            && $DirtyReq->address === $ConnR->ip
            && $DirtyReq->peer === $ConnR->ip
            && $DirtyReq->method === 'GET'
            && $DirtyReq->URI === '/fresh/path?x=2'
            && $DirtyReq->URL === '/fresh/path'
            && $DirtyReq->URN === 'path'
            && $DirtyReq->query === 'x=2'
            && $DirtyReq->queries === ['x' => '2']
            && $DirtyReq->closeConnection === false
            && $DirtyReq->stream === 7
            && $DirtyReq->Body->raw === ''
            && $DirtyReq->Body->input === null
            && $DirtyReq->Body->waiting === false
            && $DirtyReq->Body->streaming === false
            && $DirtyReq->Body->length === 0
            && $DirtyReq->Body->downloaded === 0
            && $DirtyReq->Body->position === 0
            && $DirtyReq->input === ''
            && $DirtyReq->Cookies->get('old') === ''
            && $DirtyReq->Cookies->get('new') === '2';

         // Re-dirty position/waiting/streaming/input before non-empty POST adopt()
         $DirtyReq->Body->position = 5;
         $DirtyReq->Body->waiting = true;
         $DirtyReq->Body->streaming = true;
         $_ = $DirtyReq->input;

         // Re-adopt non-empty POST
         $DirtyReq->adopt($ConnR, 'POST', '/submit', ['host' => 'fresh.test'], 'payload', 9);
         $adoptBodyClean = $DirtyReq->method === 'POST'
            && $DirtyReq->URL === '/submit'
            && $DirtyReq->query === ''
            && $DirtyReq->queries === []
            && $DirtyReq->Body->raw === 'payload'
            && $DirtyReq->Body->input === null
            && $DirtyReq->Body->waiting === false
            && $DirtyReq->Body->streaming === false
            && $DirtyReq->Body->length === 7
            && $DirtyReq->Body->downloaded === 7
            && $DirtyReq->Body->position === 0
            && $DirtyReq->input === 'payload'
            && $DirtyReq->Cookies->get('new') === '';

         yield new Assertion(
            description: 'E: Request::adopt() & Header::adopt() cleanly overwrite dirty derivations, closeConnection, Body (position/input/waiting/streaming), and Cookies'
         )
            ->expect([$adoptEmptyClean, $adoptBodyClean])
            ->to->be([true, true])
            ->assert();

         // ====================================================================
         // (F) Strict SemVer PATCH BC: all new symbols are strictly private
         // ====================================================================
         $newConstants = [
            HPACK::class => [
               'CLASS_INVALID',
               'CLASS_REGULAR',
               'CLASS_CONTENT_LENGTH',
               'CLASS_METHOD',
               'CLASS_SCHEME',
               'CLASS_PATH',
               'CLASS_AUTHORITY',
               'FIELD_NAME',
               'FIELD_VALUE_CTLS',
               'PSEUDO_VALUE_CTLS',
               'FORBIDDEN',
               'STATIC_ENTRIES',
            ],
         ];
         $newProps = [
            HPACK::class => ['classified', 'pathEntry'],
            Decoder_HTTP2::class => ['Timer', 'Expand', 'Classify'],
            Ownership::class => ['liveLifetimes'],
            Encoder_HTTP2::class => ['cachedHeaders', 'cachedData', 'cachedEndHeaders'],
         ];
         $newMethods = [
            HPACK::class => ['classify', 'store', 'remember', 'expand'],
            Decoder_HTTP2::class => ['tick'],
         ];

         $bcViolations = [];
         foreach ($newConstants as $class => $names) {
            foreach ($names as $name) {
               $Ref = new ReflectionClassConstant($class, $name);
               if ($Ref->isPrivate() === false) {
                  $bcViolations[] = "const {$class}::{$name}";
               }
            }
         }
         foreach ($newProps as $class => $names) {
            foreach ($names as $name) {
               $Ref = new ReflectionProperty($class, $name);
               if ($Ref->isPrivate() === false) {
                  $bcViolations[] = "prop {$class}::\${$name}";
               }
            }
         }
         foreach ($newMethods as $class => $names) {
            foreach ($names as $name) {
               $Ref = new ReflectionMethod($class, $name);
               if ($Ref->isPrivate() === false) {
                  $bcViolations[] = "method {$class}::{$name}()";
               }
            }
         }

         yield new Assertion(
            description: 'F: Strict SemVer PATCH BC — every new constant, property, and method is strictly private'
         )
            ->expect($bcViolations)
            ->to->be([])
            ->assert();
      }
      finally {
         if ($gcWasEnabled) {
            gc_enable();
         }
         foreach ($Connections as $Conn) {
            try {
               $Conn->close();
            }
            catch (Throwable) {}
         }
         foreach ($Sockets as $Sock) {
            if (is_resource($Sock)) {
               @fclose($Sock);
            }
         }
         $ScopesProp->setValue(null, $OldScopes);
         $LiveLifetimesProp->setValue(null, $oldLiveLifetimes);
         foreach ($EncProps as $prop => $Ref) {
            $Ref->setValue(null, $oldEnc[$prop]);
         }
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         TCP_Server_CLI::$maxPendingBytes = $oldMaxPending;
         TCP_Server_CLI::$maxWorkerPendingBytes = $oldMaxWorkerPending;
         if ($OldHandler !== null) {
            SAPI::$Handler = $OldHandler;
         }
         else {
            SAPI::$Handler = static fn (): string => '';
         }
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            HTTP_Server_CLI::$Response = $OldResponse;
         }
         Request::$allowedHosts = $oldAllowedHosts;
         Decoder_HTTP2::$streams = $oldMaxStreams;
         Decoder_HTTP2::$maxRequestWallTime = $oldWallTime;
         Decoder_HTTP2::$resets = $oldResets;
         $currentSweep = $SweepProp->getValue(null);
         if (
            $Select instanceof Select
            && $SweeperProp->getValue(null) === $Select
            && is_int($currentSweep)
            && $currentSweep > 0
         ) {
            $Select->cancel($currentSweep);
         }
         $SweeperProp->setValue(null, $OldSweeper);
         $SweepProp->setValue(null, $oldSweep);
      }
   })
);
