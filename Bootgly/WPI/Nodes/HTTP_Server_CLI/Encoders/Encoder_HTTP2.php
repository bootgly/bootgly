<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;


use const PHP_INT_MAX;
use function array_key_first;
use function chr;
use function count;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function hrtime;
use function intdiv;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function max;
use function pack;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;
use Closure;
use LogicException;

use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\HTTP;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\HTTP2\HPACK\Table;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2\Stream;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;


/**
 * HTTP/2 response wire serializer (RFC 9113 §8.2).
 *
 * Not a dispatch encoder: routing and middleware stay on the canonical
 * `Encoder_`/`Encoder_Testing` pipeline. `Response\Raw::encode()` branches
 * here when the bound Request carries a stream id, so normal, testing and
 * deferred (Fiber) responses all serialize identically.
 *
 * Emits pending control frames + HEADERS(+CONTINUATION)(+DATA) as one
 * buffer — typically a single `fwrite` per response. Active connections lazily
 * equip a per-connection outbound `HPACK\Table` (strict allowlist + Never-Indexed
 * secrets + byte-bounded output memos), while idle, short, low-rate,
 * `SETTINGS_HEADER_TABLE_SIZE=0`, and fallback/refusal paths replay context-free
 * `HPACK::encode()` blocks through a bounded worker-wide static cache.
 */
final class Encoder_HTTP2
{
   // * Metadata
   private const int HEADER_CACHE_LIMIT = 128;
   // @ Same-class mirrors of hot HTTP/2, decoder, and TCP constants.
   private const int FRAME_DATA          = 0x00;
   private const int FRAME_HEADERS       = 0x01;
   private const int FLAG_END_STREAM     = 0x01;
   private const int FLAG_END_HEADERS    = 0x04;
   private const int STATUS_ESTABLISHED  = 2;
   private const int DATA_BATCH          = 1024 * 1024;
   private const int FLAG_EXACT          = 1 << 48;
   private const int FLAG_WATCH_DIRTY    = 1 << 49;
   private const int FLAG_HAS_MORE       = 1 << 50;
   private const int FLAG_DRAIN_FAILED   = 1 << 54;
   // @ Pre-encoded HPACK block (15 B) & 5-byte frame header prefixes for
   //   canonical unary gRPC OK trailers (`['grpc-status' => '0']`, D6 fast path).
   private const string GRPC_OK_TRAILER_BLOCK      = "\x00\x0bgrpc-status\x010";
   private const string GRPC_OK_TRAILER_PREFIX     = "\x00\x00\x0f\x01\x05";
   private const string GRPC_OK_DYN_TRAILER_PREFIX = "\x00\x00\x01\x01\x05";
   // # Context-free header-block cache (single-slot fast lane + per-second bounded multi-slot map)
   private static int $cachedCode = 0;
   private static string $cachedHeader = '';
   private static null|int $cachedSize = null;
   private static string $cachedBlock = '';
   private static string $cachedHeaders = '';
   private static string $cachedData = '';
   private static string $cachedEndHeaders = '';
   private static int $cachedDataBytes = -1;
   private static string $cachedEndData = '';
   private static int $cachedSecond = 0;
   /** @var array<string,string> */
   private static array $cachedBlocks = [];
   // # Dedicated single-slot cache for trailer-bearing responses (D6 unary gRPC
   //   fast path) — isolated from content-length HTTP/2 blocks so interleaved
   //   traffic never collides or evicts the standard HTTP/2 fast lane.
   private static int $cachedTrailerCode = 0;
   private static string $cachedTrailerHeader = '';
   private static string $cachedTrailerBlock = '';
   private static string $cachedTrailerHeaders = '';
   private static int $cachedTrailerBytes = -1;
   private static string $cachedTrailerData = '';
   // # 1-slot cache for small non-sensitive trailer maps (e.g. repeated gRPC
   //   Trailers-Only errors like `['grpc-status' => '12', 'grpc-message' => '...']`).
   /** @var array<string, string> */
   private static array $cachedTrailers = [];
   /** @var list<array{0: string, 1: string}> */
   private static array $cachedTrailerPairs = [];
   private static string $cachedTrailerEncoded = '';
   /** @var array<string, true> */
   private static array $secretTrailers = [];
   /** @var null|Closure(Decoder_HTTP2, bool, int, bool): void */
   private static null|Closure $Park = null;
   /** @var null|Closure(Decoder_HTTP2, Packages, null|Connection, int, string, string, bool, int, null|Stream): bool */
   private static null|Closure $Finish = null;
   /** @var null|Closure(Decoder_HTTP2): bool */
   private static null|Closure $Curb = null;
   /** @var null|Closure(Decoder_HTTP2, Stream, int): bool */
   private static null|Closure $Charge = null;
   /** @var null|Closure(Decoder_HTTP2, Stream, int): bool */
   private static null|Closure $AdmitDirect = null;
   /** @var null|Closure(Decoder_HTTP2, int, null|Stream): void */
   private static null|Closure $Drop = null;
   /** @var null|Closure(Decoder_HTTP2, int, int, bool): mixed */
   private static null|Closure $SyncAdmit = null;
   /** @var null|Closure(Decoder_HTTP2, int, int): bool */
   private static null|Closure $AdmitSyncBlock = null;
   // # Reference aliases to `TCP_Packages::$rebound`, `$hasPendingResponses`,
   //   and `$Relaying`, bound once per worker so HTTP/2 framing skips virtual
   //   getters and detects Stream-0 pipelining on this exact Package with zero
   //   per-call overhead.
   private static bool $rebound = false;
   private static bool $hasPendingResponses = false;
   /** @var null|Closure(object): bool */
   private static null|Closure $HasPending = null;
   /** @var null|Packages */
   private static mixed $Relaying = null;
   private static bool $reboundBound = false;

   /** Bind transport aliases and hot HTTP/2 decoder closures once per worker process. */
   private static function bind (): void
   {
      self::$reboundBound = true;
      $ReboundRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$rebound;
         },
         null,
         TCP_Packages::class
      );
      self::$rebound = &$ReboundRef();
      $PendingResponsesRef = Closure::bind(
         static function & (): bool {
            return TCP_Packages::$hasPendingResponses;
         },
         null,
         TCP_Packages::class
      );
      self::$hasPendingResponses = &$PendingResponsesRef();
      self::$HasPending = Closure::bind(
         static function (object $Package): bool {
            /** @var TCP_Packages $Package */
            if (TCP_Packages::$PendingWatch === null || count(TCP_Packages::$PendingWatch) === 0) {
               TCP_Packages::$PendingWatch = null;
               TCP_Packages::$hasPendingResponses = false;

               return false;
            }

            return $Package->Transfer !== null && $Package->Transfer->pendingResponses !== [];
         },
         null,
         TCP_Packages::class
      );
      $RelayingRef = Closure::bind(
         static function & (): mixed {
            return TCP_Packages::$Relaying;
         },
         null,
         TCP_Packages::class
      );
      self::$Relaying = &$RelayingRef();
      Closure::bind(
         static function (): void {
            if (Decoder_HTTP2::$bound === false) {
               Decoder_HTTP2::bind();
            }
         },
         null,
         Decoder_HTTP2::class
      )();
      self::$Charge = Closure::bind(
         static function (Decoder_HTTP2 $H2, Stream $Stream, int $bytes): bool {
            if (($H2->counters & Encoder_HTTP2::FLAG_EXACT) === 0) {
               $ok = $H2->permit($Stream->Buffers, $bytes);
               $H2->weighCache = -1;

               return $ok;
            }
            $wanted = $bytes > 0 ? $bytes : 0;
            $before = $Stream->Buffers->retained;
            $growth = $wanted - $before;
            if ($growth > 0) {
               $retained = $H2->weigh();
               $limit = TCP_Server_CLI::$maxPendingBytes;
               $limit = $limit > 0 ? $limit : 0;
               if ($retained > $limit || $growth > $limit - $retained) {
                  return false;
               }
            }

            $ok = $Stream->Buffers->reserve($wanted);
            $delta = $Stream->Buffers->retained - $before;
            if ($delta !== 0 && ($H2->RawStreams[$Stream->id] ?? null) === $Stream) {
               $cache = $H2->weighCache;
               if (
                  $cache >= 0
                  && ($cache >> 48) === Decoder_HTTP2::$buffersEpoch
                  && (($cache >> 32) & 0xFFFF) === count($H2->RawStreams)
               ) {
                  $sum = $cache & 0xFFFF_FFFF;
                  if ($delta >= -$sum && $delta <= 0xFFFF_FFFF - $sum) {
                     $H2->weighCache = ($cache & ~0xFFFF_FFFF) | ($sum + $delta);
                  }
                  else {
                     $H2->weighCache = -1;
                  }
               }
               else {
                  $H2->weighCache = -1;
               }
            }

            return $ok;
         },
         null,
         Decoder_HTTP2::class
      );
      self::$AdmitDirect = Closure::bind(
         static function (Decoder_HTTP2 $H2, Stream $Stream, int $bytes): bool {
            if (($H2->counters & Encoder_HTTP2::FLAG_EXACT) === 0) {
               $ok = $H2->permit($Stream->Buffers, $bytes);
               $H2->weighCache = -1;

               return $ok;
            }
            $wanted = $bytes > 0 ? $bytes : 0;
            $growth = $wanted - $Stream->Buffers->retained;
            if ($growth <= 0) {
               return true;
            }
            $retained = $H2->weigh();
            $connLimit = TCP_Server_CLI::$maxPendingBytes;
            $connLimit = $connLimit > 0 ? $connLimit : 0;
            if ($retained > $connLimit || $growth > $connLimit - $retained) {
               return false;
            }
            $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
            $workerLimit = $workerLimit > 0 ? $workerLimit : 0;

            return $growth <= $workerLimit - Decoder_HTTP2::$buffersTotal;
         },
         null,
         Decoder_HTTP2::class
      );
      self::$Drop = Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, null|Stream $Stream = null): void {
            if ($Stream !== null) {
               if (($H2->RawStreams[$stream] ?? null) === $Stream) {
                  $early = $Stream->ended === false && ($Stream->Reader !== null || $H2->incompleteCount > 0);
                  $earlySupply = $early ? $Stream->supply : 0;
                  $released = $Stream->Buffers->retained;
                  unset($H2->RawStreams[$stream], $H2->outputDeadlines[$stream], $H2->backlogOffsets[$stream], $H2->streamDrainProgress[$stream], $H2->streamSent[$stream]);
                  if ($H2->opened > 0) {
                     $H2->opened--;
                  }
                  if ($early) {
                     if ($H2->incompleteCount > 0) {
                        $H2->incompleteCount--;
                     }
                     $H2->Bodies->remember($stream, $earlySupply, $H2->supply);
                     $H2->Bodies->expect($earlySupply, $H2->supply);
                     $H2->Bodies->drop($stream);
                     $H2->watch();
                  }
                  $cache = $H2->weighCache;
                  $prevCount = count($H2->RawStreams) + 1;
                  if (
                     $cache >= 0
                     && ($cache >> 48) === Decoder_HTTP2::$buffersEpoch
                     && (($cache >> 32) & 0xFFFF) === $prevCount
                  ) {
                     $sum = $cache & 0xFFFF_FFFF;
                     if ($released >= 0 && $released <= $sum) {
                        $H2->weighCache = (($cache & ~0xFFFF_FFFF) - (1 << 32)) | ($sum - $released);
                     }
                     else {
                        $H2->weighCache = -1;
                     }
                  }
                  else {
                     $H2->weighCache = -1;
                  }
               }

               return;
            }

            if ($H2->syncStream !== 0 && ($H2->syncStream >> 32) === $stream) {
               $H2->syncStream = 0;
               $H2->syncMeta = null;
               if ($H2->opened > 0) {
                  $H2->opened--;
               }
            }
         },
         null,
         Decoder_HTTP2::class
      );
      self::$SyncAdmit = Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, int $bytes, bool $eligible): mixed {
            $sync = $H2->syncStream;
            if ($sync === 0) {
               return $H2->RawStreams[$stream] ?? null;
            }
            if (($sync >> 32) === $stream && isSet($H2->RawStreams[$stream]) === false && $eligible) {
               if ($bytes === 0) {
                  return 1;
               }
               if ($bytes <= $H2->window && $bytes <= $H2->Remote->window) {
                  $syncHead = $sync & 0xFFFF_FFFF;
                  $bodyWeigh = Buffers::weigh($bytes);
                  $need = $syncHead > PHP_INT_MAX - $bodyWeigh
                     ? PHP_INT_MAX
                     : $syncHead + $bodyWeigh;
                  $connLimit = TCP_Server_CLI::$maxPendingBytes;
                  $connLimit = $connLimit > 0 ? $connLimit : 0;
                  $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
                  $workerLimit = $workerLimit > 0 ? $workerLimit : 0;

                  $admitted = $need <= $workerLimit - Decoder_HTTP2::$buffersTotal;
                  if ($admitted) {
                     if ($H2->RawStreams === []) {
                        $headsSum = ($H2->syncHeads !== [] && $H2->memo !== null)
                           ? count($H2->syncHeads) * $H2->memo[8]
                           : 0;
                        $base = $H2->Buffers->retained;
                        $hpack = $H2->HPACKBuffers->retained;
                        $base = $hpack > PHP_INT_MAX - $base ? PHP_INT_MAX : $base + $hpack;
                        $base = $headsSum > PHP_INT_MAX - $base ? PHP_INT_MAX : $base + $headsSum;
                        $workerNeed = $headsSum > PHP_INT_MAX - $need ? PHP_INT_MAX : $need + $headsSum;
                        $admitted = $workerNeed <= $workerLimit - Decoder_HTTP2::$buffersTotal
                           && $base <= $connLimit
                           && $need <= $connLimit - $base;
                     }
                     else {
                        $retained = $H2->weigh();
                        $admitted = $retained <= $connLimit && $bodyWeigh <= $connLimit - $retained;
                     }
                  }

                  return $admitted ? 1 : -1;
               }
            }

            $H2->materialize();
            if ($H2->syncHeads !== [] && $H2->hydrate() === false) {
               return null;
            }

            return $H2->RawStreams[$stream] ?? null;
         },
         null,
         Decoder_HTTP2::class
      );
      self::$AdmitSyncBlock = Closure::bind(
         static function (Decoder_HTTP2 $H2, int $stream, int $blockWeigh): bool {
            $sync = $H2->syncStream;
            $syncHead = ($sync !== 0 && ($sync >> 32) === $stream) ? ($sync & 0xFFFF_FFFF) : 0;
            $need = $syncHead > PHP_INT_MAX - $blockWeigh ? PHP_INT_MAX : $syncHead + $blockWeigh;
            $connLimit = TCP_Server_CLI::$maxPendingBytes;
            $connLimit = $connLimit > 0 ? $connLimit : 0;
            $workerLimit = TCP_Server_CLI::$maxWorkerPendingBytes;
            $workerLimit = $workerLimit > 0 ? $workerLimit : 0;
            if ($H2->RawStreams === []) {
               $headsSum = ($H2->syncHeads !== [] && $H2->memo !== null)
                  ? count($H2->syncHeads) * $H2->memo[8]
                  : 0;
               $base = $H2->Buffers->retained;
               $hpack = $H2->HPACKBuffers->retained;
               $base = $hpack > PHP_INT_MAX - $base ? PHP_INT_MAX : $base + $hpack;
               $base = $headsSum > PHP_INT_MAX - $base ? PHP_INT_MAX : $base + $headsSum;
               $workerNeed = $headsSum > PHP_INT_MAX - $need ? PHP_INT_MAX : $need + $headsSum;

               return $workerNeed <= $workerLimit - Decoder_HTTP2::$buffersTotal
                  && $base <= $connLimit
                  && $need <= $connLimit - $base;
            }
            $retained = $H2->weigh();

            return $retained <= $connLimit
               && $blockWeigh <= $connLimit - $retained
               && $need <= $workerLimit - Decoder_HTTP2::$buffersTotal;
         },
         null,
         Decoder_HTTP2::class
      );
      self::$Finish = Closure::bind(
         static function (
            Decoder_HTTP2 $H2,
            Packages $Package,
            null|Connection $Connection,
            int $bytes,
            string $outbox,
            string $frames,
            bool $relaying,
            int $syncStream = 0,
            mixed $Stream = null
         ): bool {
            $early = false;
            if ($syncStream !== 0) {
               if ($H2->syncStream !== 0 && ($H2->syncStream >> 32) === $syncStream) {
                  $H2->syncStream = 0;
                  $H2->syncMeta = null;
                  if ($H2->opened > 0) {
                     $H2->opened--;
                  }
               }
            }
            else if ($Stream instanceof Stream) {
               $id = $Stream->id;
               $early = $Stream->ended === false && ($Stream->Reader !== null || $H2->incompleteCount > 0);
               $earlySupply = $early ? $Stream->supply : 0;
               if (($H2->RawStreams[$id] ?? null) === $Stream) {
                  $released = $Stream->Buffers->retained;
                  unset($H2->RawStreams[$id]);
                  if ($H2->opened > 0) {
                     $H2->opened--;
                  }
                  if ($early) {
                     if ($H2->incompleteCount > 0) {
                        $H2->incompleteCount--;
                     }
                     $H2->Bodies->remember($id, $earlySupply, $H2->supply);
                     $H2->Bodies->expect($earlySupply, $H2->supply);
                     $H2->Bodies->drop($id);
                     $frames .= Frame::pack(
                        HTTP2::FRAME_RST_STREAM,
                        0,
                        $id,
                        pack('N', Errors::None->value)
                     );
                     $H2->counters |= Encoder_HTTP2::FLAG_WATCH_DIRTY;
                  }
                  $cache = $H2->weighCache;
                  $prevCount = count($H2->RawStreams) + 1;
                  if (
                     $cache >= 0
                     && ($cache >> 48) === Decoder_HTTP2::$buffersEpoch
                     && (($cache >> 32) & 0xFFFF) === $prevCount
                  ) {
                     $sum = $cache & 0xFFFF_FFFF;
                     if ($released >= 0 && $released <= $sum) {
                        $H2->weighCache = (($cache & ~0xFFFF_FFFF) - (1 << 32)) | ($sum - $released);
                     }
                     else {
                        $H2->weighCache = -1;
                     }
                  }
                  else {
                     $H2->weighCache = -1;
                  }
               }
               // @ Stage `$frames` in `$H2->outbox` before owner close callbacks run
               //   so a synchronous owner emitting a sibling response cannot
               //   write dynamic HPACK references ahead of this stream's insertions.
               $staged = false;
               if ($Stream->Owner !== null || Ownership::check($Stream)) {
                  $H2->outbox = ($outbox === '' && $H2->outbox === '')
                     ? $frames
                     : "{$outbox}{$frames}{$H2->outbox}";
                  $outbox = '';
                  $frames = '';
                  $staged = true;
               }
               $Stream->close();
               if ($staged && $H2->outbox === '') {
                  $pipelining = $H2->pipelining;
                  $H2->pipelining = $pipelining && ($Package instanceof TCP_Packages === false || $Package->closeAfterWrite === false);
                  $H2->park(true, $bytes, false);

                  return false;
               }
            }
            $counters = $H2->counters;
            $hasMore = ($counters & Encoder_HTTP2::FLAG_HAS_MORE) !== 0;
            if ($hasMore) {
               $H2->counters = $counters & ~Encoder_HTTP2::FLAG_HAS_MORE;
            }
            $pipelining = $H2->pipelining;
            $H2->pipelining = false;
            if (
               $early === false
               && $H2->opened === 0
               && $H2->outbox === ''
               && ($H2->expected | $H2->stalledSince | $H2->incompleteSince | $H2->incompleteAborts | $H2->abortedAt | $H2->uncompletedAborts | $H2->idleDeadline) === 0
               && ($counters & (Encoder_HTTP2::FLAG_WATCH_DIRTY | Encoder_HTTP2::FLAG_DRAIN_FAILED)) === 0
               && $H2->stalledAborted === false
               && $H2->stalledProgressed === false
               && $H2->guardExpired === false
               && $H2->guardDeferred === false
               && $H2->outputDeadlines === []
               && $H2->backlogOffsets === []
               && $H2->streamDrainProgress === []
               && $H2->streamSent === []
               && $H2->window >= 16_384
               && $H2->Remote->window >= 16_384
               && $Package instanceof TCP_Packages
               && $H2->Package === $Package
               && $Package->rejected === false
               && $Package->closeAfterWrite === false
               && $Connection !== null
               && $Connection->status <= Encoder_HTTP2::STATUS_ESTABLISHED
               && $Package->lingering === 0
            ) {
               if ($bytes > 0) {
                  $H2->drainProgress += $bytes;
                  if ($H2->drainProgress >= 16_384) {
                     $H2->drainProgress = 0;
                  }
               }
               $H2->dispatched = true;
               $H2->uploadProgressed = false;
               $H2->controlWrote = false;
               $H2->parkedResponse = true;
               $H2->windowProgressed = false;
               $now = time();
               $H2->streamAtSec = $now;
               if ($pipelining === false) {
                  $H2->mark($Package, $now, idle: true, now: $now);
               }

               return true;
            }
            else if (
               $early === false
               && ($pipelining || ($hasMore && $relaying))
               && $H2->opened > 0
               && $H2->incompleteCount === 0
               && $H2->syncHeads !== []
               && $H2->opened === count($H2->syncHeads)
               && $H2->outbox === ''
               && ($counters & Encoder_HTTP2::FLAG_DRAIN_FAILED) === 0
               && ($H2->expected | $H2->stalledSince | $H2->incompleteAborts | $H2->abortedAt | $H2->uncompletedAborts) === 0
               && $H2->stalledAborted === false
               && $H2->stalledProgressed === false
               && $H2->guardExpired === false
               && $H2->guardDeferred === false
               && $H2->outputDeadlines === []
               && $H2->backlogOffsets === []
               && $H2->streamDrainProgress === []
               && $H2->streamSent === []
               && $H2->window >= 16_384
               && $H2->Remote->window >= 16_384
               && $Package instanceof TCP_Packages
               && $H2->Package === $Package
               && $Package->rejected === false
               && $Package->closeAfterWrite === false
               && $Connection !== null
               && $Connection->status <= Encoder_HTTP2::STATUS_ESTABLISHED
               && $Package->lingering === 0
            ) {
               if ($bytes > 0) {
                  $H2->drainProgress += $bytes;
                  if ($H2->drainProgress >= 16_384) {
                     $H2->drainProgress = 0;
                  }
               }
               $H2->dispatched = true;
               $H2->uploadProgressed = false;
               $H2->windowProgressed = false;
               $H2->streamAtSec = time();

               return true;
            }
            else if (
               $early === false
               && ($pipelining || ($hasMore && $relaying))
               && $H2->opened > 0
               && $H2->incompleteCount === $H2->opened
               && $H2->outbox === ''
               && ($counters & Encoder_HTTP2::FLAG_DRAIN_FAILED) === 0
               && ($H2->expected | $H2->stalledSince | $H2->incompleteAborts | $H2->abortedAt | $H2->uncompletedAborts) === 0
               && $H2->stalledAborted === false
               && $H2->stalledProgressed === false
               && $H2->guardExpired === false
               && $H2->guardDeferred === false
               && $H2->outputDeadlines === []
               && $H2->backlogOffsets === []
               && $H2->streamDrainProgress === []
               && $H2->streamSent === []
               && $H2->window >= 16_384
               && $H2->Remote->window >= 16_384
               && $H2->reclaimIdle === false
               && $Package instanceof TCP_Packages
               && $H2->Package === $Package
               && $Package->rejected === false
               && $Package->closeAfterWrite === false
               && $Connection !== null
               && $Connection->status <= Encoder_HTTP2::STATUS_ESTABLISHED
               && $Package->lingering === 0
            ) {
               $now = time();
               $idleTimeout = TCP_Server_CLI::$connectionIdleTimeout;
               if (
                  $idleTimeout <= 0
                  || (
                     $H2->incompleteSince > 0
                     && ($now - $H2->incompleteSince) < $idleTimeout
                     && ($H2->idleDeadline === 0 || (int) hrtime(true) < $H2->idleDeadline)
                  )
               ) {
                  if ($bytes > 0) {
                     $H2->drainProgress += $bytes;
                     if ($H2->drainProgress >= 16_384) {
                        $H2->drainProgress = 0;
                     }
                  }
                  $H2->dispatched = true;
                  $H2->uploadProgressed = false;
                  $H2->windowProgressed = false;
                  $H2->streamAtSec = $now;

                  return true;
               }
            }
            $H2->outbox = ($outbox === '' && $H2->outbox === '')
               ? $frames
               : "{$outbox}{$frames}{$H2->outbox}";
            $H2->pipelining = $pipelining && ($Package instanceof TCP_Packages === false || $Package->closeAfterWrite === false);
            $H2->park(true, $bytes, false);

            return ($Package instanceof TCP_Packages) === false
               || (
                  $Package->rejected === false
                  && ($Connection === null || $Connection->status <= Encoder_HTTP2::STATUS_ESTABLISHED)
                  && $Package->lingering === 0
               );
         },
         null,
         Decoder_HTTP2::class
      );
   }


   /**
    * Serialize a routed Response into HTTP/2 frames for `$Request->stream`.
    *
    * On a stream that is not sustained (SSE), a buffered body that fits the
    * connection and stream send windows and one `Decoder_HTTP2::DATA_BATCH`
    * (framed into 1..N DATA frames sized to the peer frame limit, END_STREAM
    * on the last) leaves with its HEADERS in one pass without parking in the
    * stream's backlog — the same octets and window debits as `drain()`.
    * Its buffer reservation is still taken first, so a response refused
    * under pressure resets only its own stream. Any other body parks in the
    * backlog and drains under flow control.
    *
    * @param array<int, array<string, mixed>> $files Upload queue diverted from `$Package->uploading`.
    * @param int<0, max>|null $length
    * @param-out int<0, max> $length
    */
   public static function frame (
      Response $Response,
      int $code,
      Request $Request,
      array $files,
      Packages $Package,
      null|int &$length,
      null|Cancellation $Cancellation = null,
   ): string
   {
      // !
      $H2 = $Package->decoded;
      if ($H2 instanceof Decoder_HTTP2 === false) {
         $length = 0;
         return '';
      }

      // ? Buffered HTTP/2 trailers (D6 unary gRPC fast path): isolate into a
      //   dedicated method so ordinary HTTP/2 responses (`$trailers === []`)
      //   pay a single empty-array check with zero extra locals or branches.
      if ($Response->trailers !== [] && $Request->method !== 'HEAD') {
         return self::trail($Response, $code, $Request, $files, $Package, $length, $Cancellation);
      }

      if (self::$reboundBound === false) {
         self::bind();
      }

      $stream = $Request->stream;
      $limit = max(1, $H2->Remote->frame);
      // ? When TCP is already backpressured, keep buffered bodies and disk-backed
      //   file chunks parked on the Stream instead of materializing up to
      //   DATA_BATCH into `pendingBuffer` (`Packages::drain()` -> `resume()`
      //   drains them in order once the socket clears, H-HSC-28).
      $backpressured = $Package instanceof TCP_Packages
         && (
            $Package->pendingBuffer !== ''
            || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
            || $Package->writeRegistered
         );

      $Header = $Response->Header;
      $exactHeader = $Header::class === Header::class;
      $body = '';
      $chunks = [];
      $size = 0;
      $bytes = 0;
      $fitsBatch = false;
      $syncEligible = false;
      if ($files === []) {
         $body = $Response->Body->raw;
         $size = strlen($body);
         if ($Request->method === 'HEAD') {
            $body = '';
            $bytes = 0;
         }
         else {
            $bytes = $size;
         }
         if ($bytes > 0) {
            $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
         }
         $syncEligible = $Cancellation === null
            && $backpressured === false
            && $exactHeader
            && ($bytes === 0 || $fitsBatch);
      }

      // @ Resolve the active stream in one non-reference closure: admits an
      //   eligible unmaterialized sync GET directly, materializes fallback sync
      //   streams BEFORE stealing `$H2->outbox` (fail-closed if mid-handler
      //   budget exhausted), or fetches `$H2->RawStreams[$stream]` on POST.
      /** @var Closure(Decoder_HTTP2, int, int, bool): mixed $SyncAdmit */
      $SyncAdmit = self::$SyncAdmit;
      $admittedSync = $SyncAdmit($H2, $stream, $bytes, $syncEligible);

      // @ Pending control frames always ride along (single fwrite)
      $outbox = $H2->outbox;
      $H2->outbox = '';

      $syncState = 0;
      $Stream = null;
      if ($admittedSync instanceof Stream) {
         $Stream = $admittedSync;
         // ? Single-head backstop: never serialize a second HEADERS block onto a
         //   stream whose head was already committed (`Response::open()` / SSE).
         if ($Response->committed || $Stream->responded) {
            $length = strlen($outbox);
            return $outbox;
         }
      }
      else if (is_int($admittedSync)) {
         $syncState = $admittedSync;
      }
      else {
         // ? Stream already reset — the response has no destination
         $length = strlen($outbox);
         return $outbox;
      }

      if ($files !== []) {
         // ! Body: buffered raw + queued upload segments. HTTP/2 must frame file
         //   responses itself; the HTTP/1.1 `uploading[]` writer bypasses h2 DATA.
         //   Deferred until `$Stream !== null` is confirmed so reset streams never
         //   open/stat upload descriptors.
         $body = $Response->Body->raw;
         $queued = 0;
         $queue = self::queue($files);
         if ($queue === null) {
            $code = 500;
            $body = '';
         }
         else {
            [$chunks, $queued] = $queue;
         }

         $size = strlen($body) + $queued;

         // ? HEAD: full header block (with content-length), no DATA
         if ($Request->method === 'HEAD') {
            $body = '';
            $chunks = [];
            $bytes = 0;
         }
         else {
            $bytes = strlen($body);
            if ($bytes > 0 && $chunks === []) {
               $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
            }
         }
      }

      $Connection = $Package instanceof TCP_Packages
         ? ((self::$rebound === false && $Package instanceof Connection) ? $Package : $Package->Connection)
         : null;

      // @ Header block — cache hit when status/header block/length repeat
      // ? A Header subclass forced materialization ahead of `build()`, and may
      //   emit sibling frames, deny/reset/fail the stream, trigger transport
      //   backpressure, or alter peer frame limits re-entrantly during `build()`.
      //   Restore `$H2->outbox` ahead of a custom `build()` so any staged
      //   dynamic-table insertions/size updates preserve strict RFC 7541 order.
      if ($exactHeader) {
         $Header->build();
      }
      else {
         if ($outbox !== '') {
            $H2->outbox = $outbox;
            $outbox = '';
         }
         $Header->build();
         if (($H2->Streams[$stream] ?? null) !== $Stream) {
            if (
               $Connection !== null
               && (
                  $Package->rejected
                  || $Connection->status > self::STATUS_ESTABLISHED
                  || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
               )
            ) {
               $H2->outbox = '';
               $length = 0;
               return '';
            }
            $raw = $H2->outbox;
            $H2->outbox = '';
            $length = strlen($raw);
            return $raw;
         }
         $outbox = $H2->outbox;
         $H2->outbox = '';
         $limit = max(1, $H2->Remote->frame);
         $backpressured = $Package instanceof TCP_Packages
            && (
               $Package->pendingBuffer !== ''
               || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
               || $Package->writeRegistered
            );
         if ($bytes > 0 && $chunks === []) {
            $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
         }
      }
      $streamId = $stream & 0x7fffffff;

      // ? Unmaterialized sync stream refused under connection or worker budget
      if ($syncState === -1) {
         /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
         $Drop = self::$Drop;
         $Drop($H2, $stream, null);
         self::park($H2, false, 0, true);
         if (
            $Connection !== null
            && (
               $Package->rejected
               || $Connection->status > self::STATUS_ESTABLISHED
               || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
            )
         ) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
         if (self::curb($H2) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }

         $refuseBlock = $H2->prepend() . self::compress($code, $Header->raw, $size);
         $frames = self::pack($stream, $refuseBlock, $limit, 0);
         $frames .= Frame::pack(
            HTTP2::FRAME_RST_STREAM,
            0,
            $stream,
            pack('N', Errors::EnhanceYourCalm->value)
         );

         $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
         $length = strlen($raw);
         return $raw;
      }

      // @ DATA admission — evaluated before mutating the outbound dynamic table
      //   so refusal callbacks (`$Stream->close()`) cannot invert HPACK wire order.
      $sentBytes = 0;
      $direct = false;
      if ($body !== '' || $chunks !== []) {
         if ($syncState === 1) {
            $H2->window -= $bytes;
            $sentBytes = $bytes;
            $direct = true;
         }
         else {
            // ! Each held string at its allocator footprint
            $retained = Buffers::weigh($bytes);
            if ($chunks !== []) {
               foreach ($chunks as $chunk) {
                  if (is_string($chunk['data'] ?? null)) {
                     $retained += Buffers::weigh(strlen($chunk['data']));
                  }
               }
            }

            // ? Direct DATA fast-lane — a raw body fitting both send windows and one
            //   DATA_BATCH leaves with its HEADERS in one pass (1..N frames with
            //   END_STREAM on the final frame) without parking in Stream::$backlog.
            //   On exact `Decoder_HTTP2`, check connection + worker budget read-only
            //   without transient `Buffers::reserve()` / `$buffersEpoch++` churn.
            /** @var Stream $Stream */
            $canDirect = $backpressured === false
               && $chunks === []
               && $Stream->sustained === false
               && $fitsBatch
               && $bytes <= $H2->window
               && $bytes <= $Stream->window;
            $retained = $retained > PHP_INT_MAX - $Stream->head
               ? PHP_INT_MAX
               : $Stream->head + $retained;
            if ($canDirect) {
               /** @var Closure(Decoder_HTTP2, Stream, int): bool $AdmitDirect */
               $AdmitDirect = self::$AdmitDirect;
               $admitted = $AdmitDirect($H2, $Stream, $retained);
            }
            else {
               /** @var Closure(Decoder_HTTP2, Stream, int): bool $Charge */
               $Charge = self::$Charge;
               $admitted = $Charge($H2, $Stream, $retained);
            }
            if ($admitted === false) {
               /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
               $Drop = self::$Drop;
               $Drop($H2, $stream, $Stream);
               if ($outbox !== '') {
                  $H2->outbox = $outbox;
                  $outbox = '';
               }
               $Stream->close();
               self::park($H2, false, 0, true);
               if (
                  $Connection !== null
                  && (
                     $Package->rejected
                     || $Connection->status > self::STATUS_ESTABLISHED
                     || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                  )
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }
               if (self::curb($H2) === false) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $refuseBlock = $H2->prepend() . self::compress($code, $Header->raw, $size);
               $frames = self::pack($stream, $refuseBlock, $limit, 0);
               $frames .= Frame::pack(
                  HTTP2::FRAME_RST_STREAM,
                  0,
                  $stream,
                  pack('N', Errors::EnhanceYourCalm->value)
               );

               if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
                  $raw = "{$H2->outbox}{$frames}";
                  $H2->outbox = '';
               }
               else {
                  $raw = $frames;
               }
               $length = strlen($raw);
               return $raw;
            }

            if ($canDirect) {
               $H2->window -= $bytes;
               $Stream->window -= $bytes;
               $sentBytes = $bytes;
               $direct = true;
            }
         }
      }

      $Out = $H2->Outbound;
      $dynPrefix = '';
      $blockCached = false;
      if (
         $Out !== null
         && $exactHeader
         && $Header->sensitive === false
         && $Out->memoCode === $code
         && $Out->memoHeader === $Header->raw
      ) {
         if ($Out->memoSize === $size) {
            $block = $Out->memoBlock;
            $dynPrefix = $Out->memoHeadersPrefix;
         }
         else {
            $sizeStr = (string) $size;
            $block = "{$Out->memoBase}\x0f\x0d" . chr(strlen($sizeStr) & 0x7f) . $sizeStr;
         }
      }
      else {
         $resizePrefix = '';
         if ($Out === null) {
            $resizePrefix = $H2->equip();
            $Out = $H2->Outbound;
         }

         if ($Out === null && $resizePrefix === '' && $Header->sensitive === false && self::$cachedBlock !== '' && self::$cachedCode === $code && self::$cachedHeader === $Header->raw && self::$cachedSize === $size) {
            $block = self::$cachedBlock;
            $blockCached = true;
         }
         else {
            $cacheable = $Header->sensitive === false
               && strlen($Header->raw) <= 2048
               && str_contains($Header->raw, "\0") === false;
            if ($Out !== null && ($Out->maximum > 0 || $Out->pending >= 0 || $cacheable === false)) {
               $block = $Out->build($code, $Header->raw, $size, $cacheable, $limit);
            }
            else if (
               $cacheable === true
               && $resizePrefix === ''
               && self::$cachedBlock !== ''
               && self::$cachedCode === $code
               && self::$cachedHeader === $Header->raw
               && self::$cachedSize === $size
            ) {
               $block = self::$cachedBlock;
               $blockCached = true;
            }
            else if ($cacheable === true) {
               $now = time();
               if (self::$cachedSecond !== $now) {
                  self::$cachedSecond = $now;
                  self::$cachedBlocks = [];
               }
               $blockKey = "{$code}\0{$size}\0{$Header->raw}";
               if (isSet(self::$cachedBlocks[$blockKey])) {
                  $staticBlock = self::$cachedBlocks[$blockKey];
               }
               else {
                  $staticBlock = self::compress($code, $Header->raw, $size);
                  if (count(self::$cachedBlocks) >= self::HEADER_CACHE_LIMIT) {
                     unset(self::$cachedBlocks[array_key_first(self::$cachedBlocks)]);
                  }
                  self::$cachedBlocks[$blockKey] = $staticBlock;
               }

               self::$cachedCode = $code;
               self::$cachedHeader = $Header->raw;
               self::$cachedSize = $size;
               self::$cachedBlock = $staticBlock;
               self::$cachedHeaders = '';
               self::$cachedData = '';
               self::$cachedEndHeaders = '';
               if ($resizePrefix === '') {
                  $block = $staticBlock;
                  $blockCached = true;
               }
               else {
                  $block = "{$resizePrefix}{$staticBlock}";
               }
            }
            else {
               $staticBlock = self::compress($code, $Header->raw, $size);
               $block = $resizePrefix === '' ? $staticBlock : "{$resizePrefix}{$staticBlock}";
            }
         }
      }

      // @ HEADERS (+CONTINUATION when the block exceeds the peer frame size)
      $blockLen = strlen($block);
      $singleHeader = $blockLen <= $limit;

      if ($body !== '' || $chunks !== []) {
         if ($direct) {
            if ($singleHeader && $bytes <= $limit) {
               if ($dynPrefix !== '') {
                  if (self::$cachedDataBytes === $bytes) {
                     $dataPrefix = self::$cachedEndData;
                  }
                  else {
                     $dataPrefix = pack('NC', ($bytes << 8) | self::FRAME_DATA, self::FLAG_END_STREAM);
                     self::$cachedDataBytes = $bytes;
                     self::$cachedEndData = $dataPrefix;
                  }
                  $id = pack('N', $streamId);
                  $frames = $outbox === ''
                     ? "{$dynPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}"
                     : "{$outbox}{$dynPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}";
               }
               else if ($blockCached && $bytes === $size) {
                  $headersPrefix = self::$cachedHeaders;
                  if ($headersPrefix === '') {
                     $headersPrefix = pack('NC', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS);
                     self::$cachedHeaders = $headersPrefix;
                     self::$cachedData = pack('NC', ($bytes << 8) | self::FRAME_DATA, self::FLAG_END_STREAM);
                  }
                  $dataPrefix = self::$cachedData;
                  $id = pack('N', $streamId);
                  $frames = $outbox === ''
                     ? "{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}"
                     : "{$outbox}{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}";
               }
               else {
                  $headersHeader = pack('NCN', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS, $streamId);
                  $dataHeader = pack('NCN', ($bytes << 8) | self::FRAME_DATA, self::FLAG_END_STREAM, $streamId);
                  $frames = $outbox === ''
                     ? "{$headersHeader}{$block}{$dataHeader}{$body}"
                     : "{$outbox}{$headersHeader}{$block}{$dataHeader}{$body}";
               }
               $outbox = '';
            }
            else {
               if ($singleHeader) {
                  $headersHeader = pack('NCN', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS, $streamId);
                  $frames = "{$headersHeader}{$block}";
               }
               else {
                  $frames = self::pack($stream, $block, $limit, 0);
               }

               if ($bytes <= $limit) {
                  $dataHeader = pack('NCN', ($bytes << 8) | self::FRAME_DATA, self::FLAG_END_STREAM, $streamId);
                  $frames = "{$frames}{$dataHeader}{$body}";
               }
               else {
                  for ($offset = 0; $offset < $bytes; $offset += $limit) {
                     $chunkLen = $bytes - $offset;
                     $flags = 0;
                     if ($chunkLen > $limit) {
                        $chunkLen = $limit;
                     }
                     else {
                        $flags = self::FLAG_END_STREAM;
                     }
                     $dataHeader = pack('NCN', ($chunkLen << 8) | self::FRAME_DATA, $flags, $streamId);
                     $chunk = substr($body, $offset, $chunkLen);
                     $frames .= $dataHeader;
                     $frames .= $chunk;
                  }
               }
            }
         }
         else {
            /** @var Stream $Stream */
            if ($singleHeader) {
               $headersHeader = pack('NCN', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS, $streamId);
               $frames = "{$headersHeader}{$block}";
            }
            else {
               $frames = self::pack($stream, $block, $limit, 0);
            }
            $Stream->backlog = $body;
            $Stream->chunks = $chunks;
            $Stream->chunk = 0;
            // ! Start the flow-control clock at the moment bytes are parked.
            //   drain() advances it on every real consumption; without this
            //   stamp it would still read 0 here and the stall deadline would
            //   treat a brand-new backlog as infinitely old.
            $Stream->drained = time();

            if ($backpressured) {
               $Stream->responded = true;
               $Stream->deadline = 0;
               $Stream->idleDeadline = 0;
               if ($Stream->Reader !== null) {
                  $Stream->Reader->close();
                  $Stream->Reader = null;
               }
               // @ Release Connection ownership before park() so this already-
               //   finished deferred Fiber cannot disarm `guard()`'s idle timeout
               //   while leaving Stream teardown ownership intact until finish().
               if ($Cancellation !== null && $Connection !== null) {
                  Ownership::detach($Connection, $Cancellation);
               }
               self::park($H2, false, 0, false);
               if (
                  $Package->rejected
                  || ($Connection !== null && $Connection->status > self::STATUS_ESTABLISHED)
                  || $Package->lingering > 0
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $length = strlen($raw);
               return $raw;
            }

            // @ Stage opening HEADERS in `$H2->outbox` ahead of `drain()` when
            //   the stream has an owner so a file-segment open/read failure
            //   closing `$Stream` synchronously cannot let a sibling emit
            //   dynamic HPACK references ahead of this stream's insertions.
            $stagedDrain = false;
            if ($Stream->Owner !== null || Ownership::check($Stream)) {
               $H2->outbox = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $outbox = '';
               $frames = '';
               $stagedDrain = true;
            }
            [$data, $done] = $H2->drain($Stream, $stream);
            if ($stagedDrain) {
               if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
                  $frames = "{$H2->outbox}{$data}";
                  $H2->outbox = '';
               }
               else {
                  $frames = $data;
               }
            }
            else {
               $frames .= $data;
            }

            if ($done === false) {
               $Stream->responded = true;
               $Stream->deadline = 0;
               $Stream->idleDeadline = 0;
               if ($Stream->Reader !== null) {
                  $Stream->Reader->close();
                  $Stream->Reader = null;
               }
               // @ Release Connection ownership before park() so a zero-window
               //   deferred route cannot bypass `guard()`'s idle deadline; keep
               //   Stream ownership so `fail() -> Stream::close()` still cancels.
               if ($Cancellation !== null && $Connection !== null) {
                  Ownership::detach($Connection, $Cancellation);
               }
               self::park($H2, false, 0, false);
               if (
                  $Connection !== null
                  && (
                     $Package->rejected
                     || $Connection->status > self::STATUS_ESTABLISHED
                     || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                  )
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $length = strlen($raw);
               return $raw;
            }
         }
      }
      else if ($singleHeader) {
         if ($dynPrefix !== '') {
            $endPrefix = $dynPrefix;
            $endPrefix[4] = "\x05";
            $id = pack('N', $streamId);
            $frames = $outbox === ''
               ? "{$endPrefix}{$id}{$block}"
               : "{$outbox}{$endPrefix}{$id}{$block}";
            $outbox = '';
         }
         else if ($blockCached) {
            $headersPrefix = self::$cachedEndHeaders;
            if ($headersPrefix === '') {
               $headersPrefix = pack(
                  'NC',
                  ($blockLen << 8) | self::FRAME_HEADERS,
                  self::FLAG_END_HEADERS | self::FLAG_END_STREAM
               );
               self::$cachedEndHeaders = $headersPrefix;
            }
            $id = pack('N', $streamId);
            $frames = $outbox === ''
               ? "{$headersPrefix}{$id}{$block}"
               : "{$outbox}{$headersPrefix}{$id}{$block}";
            $outbox = '';
         }
         else {
            $headersHeader = pack(
               'NCN',
               ($blockLen << 8) | self::FRAME_HEADERS,
               self::FLAG_END_HEADERS | self::FLAG_END_STREAM,
               $streamId
            );
            $frames = $outbox === ''
               ? "{$headersHeader}{$block}"
               : "{$outbox}{$headersHeader}{$block}";
            $outbox = '';
         }
      }
      else {
         $frames = self::pack($stream, $block, $limit, self::FLAG_END_STREAM);
      }

      if ($syncState === 1) {
         $relaying = self::$Relaying === $Package;
         /** @var Closure(Decoder_HTTP2, Packages, null|Connection, int, string, string, bool, int, null|Stream): bool $Finish */
         $Finish = self::$Finish;
         if ($Finish($H2, $Package, $Connection, $sentBytes, $outbox, $frames, $relaying, $stream, null) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
      }
      else {
         /** @var Stream $Stream */
         // @ Fully responded — normal stream release must not masquerade as
         //   transport cancellation. Detach both Stream and Connection ownership
         //   ahead of `park(true)` so `guard()` does not see this already-finished
         //   deferred Fiber as an active owner while sibling Fibers stay protected.
         if ($Cancellation !== null) {
            Ownership::detach($Stream, $Cancellation);
            if ($Connection !== null) {
               Ownership::detach($Connection, $Cancellation);
            }
         }

         // @ Fully responded — release the stream, update `$weighCache`, close
         //   `$Stream`, and settle `Decoder_HTTP2` via `$Finish`. On the clean
         //   fast path `park()` cannot emit `GOAWAY`, so `$H2->outbox` staging
         //   is deferred to the slow path.
         $relaying = self::$Relaying === $Package;
         /** @var Closure(Decoder_HTTP2, Packages, null|Connection, int, string, string, bool, int, null|Stream): bool $Finish */
         $Finish = self::$Finish;
         if ($Finish($H2, $Package, $Connection, $sentBytes, $outbox, $frames, $relaying, 0, $Stream) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
      }

      // :
      if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
         $raw = $H2->outbox;
         $H2->outbox = '';
      }
      else {
         $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
      }
      $length = strlen($raw);
      return $raw;
   }

   /**
    * Dedicated buffered HTTP/2 trailer framing lane (`$Response->trailers !== []`,
    * zero-Fiber D6 fast path for unary gRPC and Buffered Trailers-Only responses).
    *
    * Outlined from `frame()` so ordinary HTTP/2 responses carry zero extra
    * local variables, branches, or header-cache churn.
    *
    * @param array<int, array<string, mixed>> $files
    * @param-out int<0, max> $length
    */
   private static function trail (
      Response $Response,
      int $code,
      Request $Request,
      array $files,
      Packages $Package,
      null|int &$length,
      null|Cancellation $Cancellation = null,
   ): string
   {
      /** @var Decoder_HTTP2 $H2 */
      $H2 = $Package->decoded;

      // ? Reject bodyless/informational statuses fail-closed BEFORE mutating `$H2`
      if ($code < 200 || $code === 204 || $code === 304) {
         throw new LogicException("Cannot send trailers for status {$code}.");
      }

      // ? Validate trailers BEFORE mutating `$H2` or outbound HPACK state so
      //   malformed trailers throw cleanly into Catcher; skip validation on
      //   canonical gRPC OK and on cached small non-sensitive trailer maps.
      $trailers = $Response->trailers;
      $grpcOk = $trailers === ['grpc-status' => '0'];
      $trailerPairs = [];
      if ($grpcOk) {
         $staticTrailerBlock = self::GRPC_OK_TRAILER_BLOCK;
      }
      else if (self::$cachedTrailerEncoded !== '' && $trailers === self::$cachedTrailers) {
         $staticTrailerBlock = self::$cachedTrailerEncoded;
         $trailerPairs = self::$cachedTrailerPairs;
      }
      else {
         $trailerPairs = Writer::validate($trailers);
         $staticTrailerBlock = HPACK::encode($trailerPairs);
         if (count($trailers) <= 2) {
            if (self::$secretTrailers === []) {
               self::$secretTrailers = Table::SENSITIVE;
               foreach (HTTP::SECRET_HEADERS as $secretName) {
                  self::$secretTrailers[strtolower($secretName)] = true;
               }
            }
            $cacheableTrailers = true;
            $totalChars = 0;
            $flat = [];
            foreach ($trailers as $k => $v) {
               $key = (string) $k;
               if (
                  is_string($v) === false
                  || isSet(self::$secretTrailers[$key])
                  || str_ends_with($key, '-bin')
               ) {
                  $cacheableTrailers = false;
                  break;
               }
               $totalChars += strlen($key) + strlen($v);
               if ($totalChars > 256) {
                  $cacheableTrailers = false;
                  break;
               }
               $flat[$key] = $v;
            }
            if ($cacheableTrailers) {
               self::$cachedTrailers = $flat;
               self::$cachedTrailerPairs = $trailerPairs;
               self::$cachedTrailerEncoded = $staticTrailerBlock;
            }
         }
      }

      if (self::$reboundBound === false) {
         self::bind();
      }

      $stream = $Request->stream;
      $limit = max(1, $H2->Remote->frame);
      $backpressured = $Package instanceof TCP_Packages
         && (
            $Package->pendingBuffer !== ''
            || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
            || $Package->writeRegistered
         );

      $Header = $Response->Header;
      $exactHeader = $Header::class === Header::class;
      $body = '';
      $chunks = [];
      $bytes = 0;
      $fitsBatch = false;
      $syncEligible = false;
      if ($files === []) {
         $body = $Response->Body->raw;
         $bytes = strlen($body);
         if ($bytes > 0) {
            $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
         }
         $syncEligible = $Cancellation === null
            && $backpressured === false
            && $exactHeader
            && ($bytes === 0 || $fitsBatch);
      }

      /** @var Closure(Decoder_HTTP2, int, int, bool): mixed $SyncAdmit */
      $SyncAdmit = self::$SyncAdmit;
      $admittedSync = $SyncAdmit($H2, $stream, $bytes, $syncEligible);

      $outbox = $H2->outbox;
      $H2->outbox = '';

      $syncState = 0;
      $Stream = null;
      if ($admittedSync instanceof Stream) {
         $Stream = $admittedSync;
         if ($Response->committed || $Stream->responded) {
            $length = strlen($outbox);
            return $outbox;
         }
      }
      else if (is_int($admittedSync)) {
         $syncState = $admittedSync;
      }
      else {
         $length = strlen($outbox);
         return $outbox;
      }

      $queueFailed = false;
      if ($files !== []) {
         $body = $Response->Body->raw;
         $queue = self::queue($files);
         if ($queue === null) {
            $code = 500;
            $body = '';
            $queueFailed = true;
            $grpcOk = false;
            $staticTrailerBlock = '';
            $trailerPairs = [];
         }
         else {
            [$chunks] = $queue;
         }
         $bytes = strlen($body);
         if ($bytes > 0 && $chunks === []) {
            $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
         }
      }

      $Connection = $Package instanceof TCP_Packages
         ? ((self::$rebound === false && $Package instanceof Connection) ? $Package : $Package->Connection)
         : null;

      if ($exactHeader) {
         $Header->build();
      }
      else {
         if ($outbox !== '') {
            $H2->outbox = $outbox;
            $outbox = '';
         }
         $Header->build();
         if (($H2->Streams[$stream] ?? null) !== $Stream) {
            if (
               $Connection !== null
               && (
                  $Package->rejected
                  || $Connection->status > self::STATUS_ESTABLISHED
                  || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
               )
            ) {
               $H2->outbox = '';
               $length = 0;
               return '';
            }
            $raw = $H2->outbox;
            $H2->outbox = '';
            $length = strlen($raw);
            return $raw;
         }
         $outbox = $H2->outbox;
         $H2->outbox = '';
         $limit = max(1, $H2->Remote->frame);
         $backpressured = $Package instanceof TCP_Packages
            && (
               $Package->pendingBuffer !== ''
               || (self::$hasPendingResponses && self::$HasPending !== null && (self::$HasPending)($Package))
               || $Package->writeRegistered
            );
         if ($bytes > 0 && $chunks === []) {
            $fitsBatch = ($bytes <= $limit ? $bytes + 9 : $bytes + ((intdiv($bytes - 1, $limit) + 1) * 9)) <= self::DATA_BATCH;
         }
      }

      $trailersOnly = $body === '' && $chunks === [];
      $streamId = $stream & 0x7fffffff;

      if ($syncState === -1) {
         /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
         $Drop = self::$Drop;
         $Drop($H2, $stream, null);
         self::park($H2, false, 0, true);
         if (
            $Connection !== null
            && (
               $Package->rejected
               || $Connection->status > self::STATUS_ESTABLISHED
               || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
            )
         ) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
         if (self::curb($H2) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }

         $refuseBlock = $H2->prepend() . (
            $queueFailed
               ? self::compress(500, $Header->raw, 0)
               : self::compress($code, $Header->raw, null, [], stripLength: true)
         );
         $frames = self::pack($stream, $refuseBlock, $limit, 0);
         $frames .= Frame::pack(
            HTTP2::FRAME_RST_STREAM,
            0,
            $stream,
            pack('N', Errors::EnhanceYourCalm->value)
         );

         $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
         $length = strlen($raw);
         return $raw;
      }

      $sentBytes = 0;
      if ($trailersOnly === false) {
         $direct = false;
         if ($syncState === 1) {
            if ($grpcOk === false) {
               $trailerLen = strlen($staticTrailerBlock);
               if ($trailerLen > 256) {
                  $combinedWeigh = Buffers::weigh($bytes) + Buffers::weigh($trailerLen);
                  /** @var Closure(Decoder_HTTP2, int, int): bool $AdmitSyncBlock */
                  $AdmitSyncBlock = self::$AdmitSyncBlock;
                  if ($AdmitSyncBlock($H2, $stream, $combinedWeigh) === false) {
                     /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
                     $Drop = self::$Drop;
                     $Drop($H2, $stream, null);
                     self::park($H2, false, 0, true);
                     if (
                        $Connection !== null
                        && (
                           $Package->rejected
                           || $Connection->status > self::STATUS_ESTABLISHED
                           || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                        )
                     ) {
                        $H2->outbox = '';
                        $length = 0;
                        return '';
                     }
                     if (self::curb($H2) === false) {
                        $H2->outbox = '';
                        $length = 0;
                        return '';
                     }

                     $refuseBlock = $H2->prepend() . self::compress($code, $Header->raw, null, [], stripLength: true);
                     $frames = self::pack($stream, $refuseBlock, $limit, 0);
                     $frames .= Frame::pack(
                        HTTP2::FRAME_RST_STREAM,
                        0,
                        $stream,
                        pack('N', Errors::EnhanceYourCalm->value)
                     );

                     $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
                     $length = strlen($raw);
                     return $raw;
                  }
               }
            }

            $H2->window -= $bytes;
            $sentBytes = $bytes;
            $direct = true;
         }
         else {
            $retained = Buffers::weigh($bytes) + Buffers::weigh(strlen($staticTrailerBlock));
            if ($chunks !== []) {
               foreach ($chunks as $chunk) {
                  if (is_string($chunk['data'] ?? null)) {
                     $retained += Buffers::weigh(strlen($chunk['data']));
                  }
               }
            }

            /** @var Stream $Stream */
            $canDirect = $backpressured === false
               && $chunks === []
               && $Stream->sustained === false
               && $fitsBatch
               && $bytes <= $H2->window
               && $bytes <= $Stream->window;
            $retained = $retained > PHP_INT_MAX - $Stream->head
               ? PHP_INT_MAX
               : $Stream->head + $retained;
            if ($canDirect) {
               /** @var Closure(Decoder_HTTP2, Stream, int): bool $AdmitDirect */
               $AdmitDirect = self::$AdmitDirect;
               $admitted = $AdmitDirect($H2, $Stream, $retained);
            }
            else {
               /** @var Closure(Decoder_HTTP2, Stream, int): bool $Charge */
               $Charge = self::$Charge;
               $admitted = $Charge($H2, $Stream, $retained);
            }
            if ($admitted === false) {
               /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
               $Drop = self::$Drop;
               $Drop($H2, $stream, $Stream);
               if ($outbox !== '') {
                  $H2->outbox = $outbox;
                  $outbox = '';
               }
               $Stream->close();
               self::park($H2, false, 0, true);
               if (
                  $Connection !== null
                  && (
                     $Package->rejected
                     || $Connection->status > self::STATUS_ESTABLISHED
                     || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                  )
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }
               if (self::curb($H2) === false) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $refuseBlock = $H2->prepend() . self::compress($code, $Header->raw, null, [], stripLength: true);
               $frames = self::pack($stream, $refuseBlock, $limit, 0);
               $frames .= Frame::pack(
                  HTTP2::FRAME_RST_STREAM,
                  0,
                  $stream,
                  pack('N', Errors::EnhanceYourCalm->value)
               );

               if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
                  $raw = "{$H2->outbox}{$frames}";
                  $H2->outbox = '';
               }
               else {
                  $raw = $frames;
               }
               $length = strlen($raw);
               return $raw;
            }

            if ($canDirect) {
               $H2->window -= $bytes;
               $Stream->window -= $bytes;
               $sentBytes = $bytes;
               $direct = true;
            }
         }

         $Out = $H2->Outbound;
         // @ Ultra-hot steady-state unary gRPC dynamic-HPACK memo lane:
         //   4-byte opening HEADERS + DATA + 1-byte trailing HEADERS with zero
         //   loops, zero `strlen()`/`str_contains()`, and one `pack('N', $streamId)`.
         //   Cold/miss encoding is outlined into `Table::compose()` so PHP tracing JIT
         //   always compiles this straight-line fast trace cleanly across all workers.
         if (
            $direct
            && $grpcOk
            && $exactHeader
            && $Header->sensitive === false
            && $code === 200
            && $bytes <= $limit
            && $Out !== null
            && $Out->grpcStamp === $Header->raw
         ) {
            $id = pack('N', $streamId);
            if (self::$cachedTrailerBytes === $bytes) {
               $dataPrefix = self::$cachedTrailerData;
            }
            else {
               $dataPrefix = pack('NC', ($bytes << 8) | self::FRAME_DATA, 0);
               self::$cachedTrailerBytes = $bytes;
               self::$cachedTrailerData = $dataPrefix;
            }
            $dynTrailerPrefix = self::GRPC_OK_DYN_TRAILER_PREFIX;
            $frames = $outbox === ''
               ? "{$Out->memoHeadersPrefix}{$id}{$Out->memoBase}{$dataPrefix}{$id}{$body}{$dynTrailerPrefix}{$id}{$Out->grpcOkBlock}"
               : "{$outbox}{$Out->memoHeadersPrefix}{$id}{$Out->memoBase}{$dataPrefix}{$id}{$body}{$dynTrailerPrefix}{$id}{$Out->grpcOkBlock}";
            $outbox = '';
         }
         else if ($direct) {
            $cacheable = $Header->sensitive === false
               && strlen($Header->raw) <= 2048
               && str_contains($Header->raw, "\0") === false;
            $resizePrefix = '';
            if ($Out === null) {
               $resizePrefix = $H2->equip();
               $Out = $H2->Outbound;
            }

            $blockCached = false;
            if ($Out !== null && ($Out->maximum > 0 || $Out->pending >= 0 || $cacheable === false)) {
               [$block, $trailerBlock] = $Out->compose(
                  $code,
                  $Header->raw,
                  $cacheable,
                  $limit,
                  $grpcOk,
                  $trailerPairs
               );
            }
            else {
               if (
                  $cacheable === true
                  && $resizePrefix === ''
                  && self::$cachedTrailerBlock !== ''
                  && self::$cachedTrailerCode === $code
                  && self::$cachedTrailerHeader === $Header->raw
               ) {
                  $block = self::$cachedTrailerBlock;
                  $blockCached = true;
               }
               else if ($cacheable === true) {
                  $baseBlock = self::compress($code, $Header->raw, null, [], stripLength: true);
                  self::$cachedTrailerCode = $code;
                  self::$cachedTrailerHeader = $Header->raw;
                  self::$cachedTrailerBlock = $baseBlock;
                  self::$cachedTrailerHeaders = '';
                  if ($resizePrefix === '') {
                     $block = $baseBlock;
                     $blockCached = true;
                  }
                  else {
                     $block = "{$resizePrefix}{$baseBlock}";
                  }
               }
               else {
                  $baseBlock = self::compress($code, $Header->raw, null, [], stripLength: true);
                  $block = $resizePrefix === '' ? $baseBlock : "{$resizePrefix}{$baseBlock}";
               }
               $trailerBlock = $staticTrailerBlock;
            }

            $blockLen = strlen($block);
            $singleHeader = $blockLen <= $limit;
            if ($singleHeader && $bytes <= $limit) {
               $id = pack('N', $streamId);
               if ($blockCached) {
                  $headersPrefix = self::$cachedTrailerHeaders;
                  if ($headersPrefix === '') {
                     $headersPrefix = pack('NC', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS);
                     self::$cachedTrailerHeaders = $headersPrefix;
                  }
               }
               else {
                  $headersPrefix = pack('NC', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS);
               }
               if (self::$cachedTrailerBytes === $bytes) {
                  $dataPrefix = self::$cachedTrailerData;
               }
               else {
                  $dataPrefix = pack('NC', ($bytes << 8) | self::FRAME_DATA, 0);
                  self::$cachedTrailerBytes = $bytes;
                  self::$cachedTrailerData = $dataPrefix;
               }
               if ($grpcOk && strlen($trailerBlock) <= $limit) {
                  $okPrefix = strlen($trailerBlock) === 1
                     ? self::GRPC_OK_DYN_TRAILER_PREFIX
                     : ($trailerBlock === self::GRPC_OK_TRAILER_BLOCK
                        ? self::GRPC_OK_TRAILER_PREFIX
                        : pack('NC', (strlen($trailerBlock) << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS | self::FLAG_END_STREAM));
                  $frames = $outbox === ''
                     ? "{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}{$okPrefix}{$id}{$trailerBlock}"
                     : "{$outbox}{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}{$okPrefix}{$id}{$trailerBlock}";
               }
               else {
                  $trailerFrames = self::pack($stream, $trailerBlock, $limit, self::FLAG_END_STREAM);
                  $frames = $outbox === ''
                     ? "{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}{$trailerFrames}"
                     : "{$outbox}{$headersPrefix}{$id}{$block}{$dataPrefix}{$id}{$body}{$trailerFrames}";
               }
               $outbox = '';
            }
            else {
               if ($singleHeader) {
                  $headersHeader = pack('NCN', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS, $streamId);
                  $frames = "{$headersHeader}{$block}";
               }
               else {
                  $frames = self::pack($stream, $block, $limit, 0);
               }

               if ($bytes <= $limit) {
                  $dataHeader = pack('NCN', ($bytes << 8) | self::FRAME_DATA, 0, $streamId);
                  $frames = "{$frames}{$dataHeader}{$body}";
               }
               else {
                  for ($offset = 0; $offset < $bytes; $offset += $limit) {
                     $chunkLen = $bytes - $offset;
                     if ($chunkLen > $limit) {
                        $chunkLen = $limit;
                     }
                     $dataHeader = pack('NCN', ($chunkLen << 8) | self::FRAME_DATA, 0, $streamId);
                     $chunk = substr($body, $offset, $chunkLen);
                     $frames .= $dataHeader;
                     $frames .= $chunk;
                  }
               }

               $frames .= self::pack($stream, $trailerBlock, $limit, self::FLAG_END_STREAM);
            }
         }
         else {
            /** @var Stream $Stream */
            $block = self::prepare($H2, $Out, $Header, $code);
            $blockLen = strlen($block);
            if ($blockLen <= $limit) {
               $headersHeader = pack('NCN', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS, $streamId);
               $frames = "{$headersHeader}{$block}";
            }
            else {
               $frames = self::pack($stream, $block, $limit, 0);
            }
            $Stream->backlog = $body;
            $Stream->chunks = $chunks;
            $Stream->chunk = 0;
            // ! Parked trailers stay strictly context-free so interleaved
            //   responses or SETTINGS resizes never desynchronize HPACK;
            //   `Decoder_HTTP2::drain()` prepends any pending table resize.
            $Stream->trailers = $staticTrailerBlock;
            $Stream->drained = time();

            if ($backpressured) {
               $Stream->responded = true;
               $Stream->deadline = 0;
               $Stream->idleDeadline = 0;
               if ($Stream->Reader !== null) {
                  $Stream->Reader->close();
                  $Stream->Reader = null;
               }
               if ($Cancellation !== null && $Connection !== null) {
                  Ownership::detach($Connection, $Cancellation);
               }
               self::park($H2, false, 0, false);
               if (
                  $Package->rejected
                  || ($Connection !== null && $Connection->status > self::STATUS_ESTABLISHED)
                  || $Package->lingering > 0
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $length = strlen($raw);
               return $raw;
            }

            $stagedDrain = false;
            if ($Stream->Owner !== null || Ownership::check($Stream)) {
               $H2->outbox = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $outbox = '';
               $frames = '';
               $stagedDrain = true;
            }
            [$data, $done] = $H2->drain($Stream, $stream);
            if ($stagedDrain) {
               if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
                  $frames = "{$H2->outbox}{$data}";
                  $H2->outbox = '';
               }
               else {
                  $frames = $data;
               }
            }
            else {
               $frames .= $data;
            }

            if ($done === false) {
               $Stream->responded = true;
               $Stream->deadline = 0;
               $Stream->idleDeadline = 0;
               if ($Stream->Reader !== null) {
                  $Stream->Reader->close();
                  $Stream->Reader = null;
               }
               if ($Cancellation !== null && $Connection !== null) {
                  Ownership::detach($Connection, $Cancellation);
               }
               self::park($H2, false, 0, false);
               if (
                  $Connection !== null
                  && (
                     $Package->rejected
                     || $Connection->status > self::STATUS_ESTABLISHED
                     || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                  )
               ) {
                  $H2->outbox = '';
                  $length = 0;
                  return '';
               }

               $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
               $length = strlen($raw);
               return $raw;
            }
         }
      }
      else {
         // # Trailers-Only (or failed upload queue → 500 with `content-length: 0`):
         //   For large blocks that could trigger the `> 256` budget refusal
         //   (which emits `RST_STREAM` without `HEADERS`), check admission
         //   BEFORE touching outbound HPACK dynamic state so refusal never
         //   desynchronizes the connection.
         $canDynamic = $queueFailed === false
            && (strlen($Header->raw) + strlen($staticTrailerBlock) + 32) <= 240;

         if ($canDynamic) {
            $cacheable = $Header->sensitive === false
               && strlen($Header->raw) <= 2048
               && str_contains($Header->raw, "\0") === false;
            $Out = $H2->Outbound;
            $resizePrefix = '';
            if ($Out === null) {
               $resizePrefix = $H2->equip();
               $Out = $H2->Outbound;
            }

            if ($Out !== null && ($Out->maximum > 0 || $Out->pending >= 0 || $cacheable === false)) {
               $fields = Table::parse($code, $Header->raw, stripLength: true);
               if ($grpcOk) {
                  $fields[] = ['grpc-status', '0'];
               }
               else {
                  foreach ($trailerPairs as $pair) {
                     $fields[] = $pair;
                  }
               }
               $block = $Out->encode($fields);
            }
            else {
               $baseBlock = self::compress($code, $Header->raw, null, [], stripLength: true);
               $block = $resizePrefix === ''
                  ? "{$baseBlock}{$staticTrailerBlock}"
                  : "{$resizePrefix}{$baseBlock}{$staticTrailerBlock}";
            }
            $blockLen = strlen($block);
         }
         else {
            $block = $queueFailed
               ? self::compress(500, $Header->raw, 0)
               : self::compress($code, $Header->raw, null, [], stripLength: true) . $staticTrailerBlock;
            $blockLen = strlen($block);

            // ? Charge large Trailers-Only header blocks against connection & worker budgets (`R1-04`)
            if ($blockLen > 256) {
               $blockWeigh = Buffers::weigh($blockLen);
               if ($syncState === 1) {
                  /** @var Closure(Decoder_HTTP2, int, int): bool $AdmitSyncBlock */
                  $AdmitSyncBlock = self::$AdmitSyncBlock;
                  $blockAdmitted = $AdmitSyncBlock($H2, $stream, $blockWeigh);
               }
               else {
                  /** @var Stream $Stream */
                  $retained = $blockWeigh > PHP_INT_MAX - $Stream->head
                     ? PHP_INT_MAX
                     : $Stream->head + $blockWeigh;
                  /** @var Closure(Decoder_HTTP2, Stream, int): bool $AdmitDirect */
                  $AdmitDirect = self::$AdmitDirect;
                  $blockAdmitted = $AdmitDirect($H2, $Stream, $retained);
               }

               if ($blockAdmitted === false) {
                  /** @var Closure(Decoder_HTTP2, int, null|Stream): void $Drop */
                  $Drop = self::$Drop;
                  $Drop($H2, $stream, $Stream);
                  if ($outbox !== '') {
                     $H2->outbox = $outbox;
                     $outbox = '';
                  }
                  $Stream?->close();
                  self::park($H2, false, 0, true);
                  if (
                     $Connection !== null
                     && (
                        $Package->rejected
                        || $Connection->status > self::STATUS_ESTABLISHED
                        || $Package->lingering > 0 // @phpstan-ignore property.notFound ($Connection !== null implies $Package instanceof TCP_Packages)
                     )
                  ) {
                     $H2->outbox = '';
                     $length = 0;
                     return '';
                  }
                  if (self::curb($H2) === false) {
                     $H2->outbox = '';
                     $length = 0;
                     return '';
                  }

                  $frames = Frame::pack(
                     HTTP2::FRAME_RST_STREAM,
                     0,
                     $stream,
                     pack('N', Errors::EnhanceYourCalm->value)
                  );
                  if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
                     $raw = "{$H2->outbox}{$frames}";
                     $H2->outbox = '';
                  }
                  else {
                     $raw = $frames;
                  }
                  $length = strlen($raw);
                  return $raw;
               }
            }

            $resizePrefix = $H2->prepend();
            if ($resizePrefix !== '') {
               $block = "{$resizePrefix}{$block}";
               $blockLen = strlen($block);
            }
         }

         if ($blockLen <= $limit) {
            $headersHeader = pack(
               'NCN',
               ($blockLen << 8) | self::FRAME_HEADERS,
               self::FLAG_END_HEADERS | self::FLAG_END_STREAM,
               $streamId
            );
            $frames = $outbox === ''
               ? "{$headersHeader}{$block}"
               : "{$outbox}{$headersHeader}{$block}";
            $outbox = '';
         }
         else {
            $frames = self::pack($stream, $block, $limit, self::FLAG_END_STREAM);
         }
      }

      if ($syncState === 1) {
         $relaying = self::$Relaying === $Package;
         /** @var Closure(Decoder_HTTP2, Packages, null|Connection, int, string, string, bool, int, null|Stream): bool $Finish */
         $Finish = self::$Finish;
         if ($Finish($H2, $Package, $Connection, $sentBytes, $outbox, $frames, $relaying, $stream, null) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
      }
      else {
         /** @var Stream $Stream */
         if ($Cancellation !== null) {
            Ownership::detach($Stream, $Cancellation);
            if ($Connection !== null) {
               Ownership::detach($Connection, $Cancellation);
            }
         }

         $relaying = self::$Relaying === $Package;
         /** @var Closure(Decoder_HTTP2, Packages, null|Connection, int, string, string, bool, int, null|Stream): bool $Finish */
         $Finish = self::$Finish;
         if ($Finish($H2, $Package, $Connection, $sentBytes, $outbox, $frames, $relaying, 0, $Stream) === false) {
            $H2->outbox = '';
            $length = 0;
            return '';
         }
      }

      // :
      if ($H2->outbox !== '') { // @phpstan-ignore notIdentical.alwaysFalse
         $raw = $H2->outbox;
         $H2->outbox = '';
      }
      else {
         $raw = $outbox === '' ? $frames : "{$outbox}{$frames}";
      }
      $length = strlen($raw);
      return $raw;
   }

   /**
    * Notify `Decoder_HTTP2` after a stream closes or parks on flow control so
    * zero-stream, incomplete-body, and window-stalled connections arm their
    * watchdog timers and capacity reclaimability (H-HSC-18, H-HSC-24).
    */
   private static function park (Decoder_HTTP2 $H2, bool $completed = false, int $bytes = 0, bool $aborted = false): void
   {
      self::$Park ??= Closure::bind(
         static function (Decoder_HTTP2 $H2, bool $completed, int $bytes, bool $aborted): void {
            if ($aborted) {
               $H2->weighCache = -1;
            }
            $H2->park($completed, $bytes, $aborted);
         },
         null,
         Decoder_HTTP2::class
      );
      (self::$Park)($H2, $completed, $bytes, $aborted);
   }

   /**
    * Charge the per-connection response-budget refusal cap in `Decoder_HTTP2`
    * so zero-window peers cannot amplify `permit() === false` resets (H-HSC-31).
    */
   private static function curb (Decoder_HTTP2 $H2): bool
   {
      self::$Curb ??= Closure::bind(
         static fn (Decoder_HTTP2 $H2): bool => $H2->curb(),
         null,
         Decoder_HTTP2::class
      );

      return (self::$Curb)($H2);
   }

   /**
    * Pack one header block into HEADERS (+CONTINUATION when the block
    * exceeds `$limit`, the peer frame size). `$flags` (e.g. END_STREAM)
    * rides on the HEADERS frame; END_HEADERS lands on the last frame of
    * the sequence. Interim (1xx) and sustained-stream heads pass `0`.
    */
   public static function pack (int $stream, string $block, int $limit, int $flags = 0): string
   {
      // ?: Single HEADERS frame
      if (strlen($block) <= $limit) {
         return Frame::pack(
            self::FRAME_HEADERS, self::FLAG_END_HEADERS | $flags, $stream, $block
         );
      }

      // @ HEADERS + CONTINUATION tail
      $frames = Frame::pack(
         self::FRAME_HEADERS, $flags, $stream, substr($block, 0, $limit)
      );
      $offset = $limit;
      $total = strlen($block);
      while ($offset < $total) {
         $chunk = substr($block, $offset, $limit);
         $offset += $limit;
         $frames .= Frame::pack(
            HTTP2::FRAME_CONTINUATION,
            $offset >= $total ? self::FLAG_END_HEADERS : 0,
            $stream,
            $chunk
         );
      }

      // :
      return $frames;
   }

   /**
    * Encode opening HEADERS for parked/backpressured trailer-bearing streams.
    */
   private static function prepare (
      Decoder_HTTP2 $H2,
      null|Table $Out,
      Header $Header,
      int $code,
   ): string
   {
      $cacheable = $Header->sensitive === false
         && strlen($Header->raw) <= 2048
         && str_contains($Header->raw, "\0") === false;
      $resizePrefix = '';
      if ($Out === null) {
         $resizePrefix = $H2->equip();
         $Out = $H2->Outbound;
      }

      if ($Out !== null && ($Out->maximum > 0 || $Out->pending >= 0 || $cacheable === false)) {
         $fields = Table::parse($code, $Header->raw, stripLength: true);

         return $Out->encode($fields);
      }

      $baseBlock = self::compress($code, $Header->raw, null, [], stripLength: true);

      return $resizePrefix === '' ? $baseBlock : "{$resizePrefix}{$baseBlock}";
   }

   /**
    * Build a context-free HPACK block from the built header string.
    *
    * `:status` leads; names are lowercased; connection-specific fields are
    * stripped (RFC 9113 §8.2.2); `content-length` is appended from the body
    * when `$size !== null`. Optional `$extra` pairs (e.g. validated trailers
    * for a Trailers-Only single-HEADERS frame) follow regular headers.
    *
    * @param array<int, array{0: string, 1: string}> $extra
    */
   public static function compress (
      int $code,
      string $header,
      null|int $size,
      array $extra = [],
      bool $stripLength = false
   ): string
   {
      // !
      $fields = [
         [':status', (string) $code]
      ];
      $stripLength = $stripLength || ($size === null && $extra !== []);

      // @@ One "Name: value" line per field (Set-Cookie repeats naturally)
      foreach (explode("\r\n", $header) as $line) {
         if ($line === '') {
            continue;
         }

         $mark = strpos($line, ':');
         if ($mark === false || $mark === 0) {
            continue;
         }

         $name = strtolower(substr($line, 0, $mark));
         // ? Connection-specific fields do not exist in HTTP/2 (RFC 9113 §8.2.2)
         if (
            $name === 'connection'
            || $name === 'keep-alive'
            || $name === 'proxy-connection'
            || $name === 'te'
            || $name === 'transfer-encoding'
            || $name === 'upgrade'
            || ($stripLength && $name === 'content-length')
         ) {
            continue;
         }

         $fields[] = [$name, ltrim(substr($line, $mark + 1), " \t")];
      }

      if ($size !== null) {
         $fields[] = ['content-length', (string) $size];
      }

      if ($extra !== []) {
         foreach ($extra as $pair) {
            $fields[] = $pair;
         }
      }

      // :
      return HPACK::encode($fields);
   }

   /**
    * Normalize queued upload file parts into streamable DATA segments.
    *
    * @param array<int, array<string, mixed>> $files
    *
    * @return null|array{0: array<int, array<string, mixed>>, 1: int}
    */
   protected static function queue (array $files): null|array
   {
      $chunks = [];
      $size = 0;

      // @@
      foreach ($files as $queued) {
         $file = $queued['file'] ?? null;
         $identity = $queued['identity'] ?? null;
         if (
            is_string($file) === false
            || $file === ''
            || ! is_array($identity)
            || ! is_int($identity['device'] ?? null)
            || ! is_int($identity['inode'] ?? null)
            || ! is_int($identity['mode'] ?? null)
            || ! is_int($identity['size'] ?? null)
            || ! is_int($identity['modified'] ?? null)
            || ! is_int($identity['changed'] ?? null)
         ) {
            return null;
         }

         $Handler = @fopen($file, 'rb');
         if ($Handler === false) {
            return null;
         }
         try {
            $state = @fstat($Handler);
         }
         finally {
            @fclose($Handler);
         }
         if (
            $state === false
            || $state['dev'] !== $identity['device']
            || $state['ino'] !== $identity['inode']
            || $state['mode'] !== $identity['mode']
            || $state['size'] !== $identity['size']
            || $state['mtime'] !== $identity['modified']
            || $state['ctime'] !== $identity['changed']
         ) {
            return null;
         }
         $fileSize = $identity['size'];

         $parts = is_array($queued['parts'] ?? null) ? $queued['parts'] : [];
         $pads = is_array($queued['pads'] ?? null) ? $queued['pads'] : [];

         foreach ($parts as $index => $part) {
            if (is_array($part) === false) {
               continue;
            }
            $offset = $part['offset'] ?? null;
            $bytes = $part['length'] ?? null;
            if (
               is_int($offset) === false
               || is_int($bytes) === false
               || $offset < 0
               || $bytes < 1
               || $offset > $fileSize
               || $bytes > $fileSize - $offset
            ) {
               continue;
            }

            $pad = $pads[$index] ?? null;
            if (is_array($pad)) {
               $prepend = $pad['prepend'] ?? '';
               if (is_string($prepend) && $prepend !== '') {
                  $chunks[] = ['data' => $prepend, 'position' => 0];
                  $size += strlen($prepend);
               }
            }

            $chunks[] = [
               'file' => $file,
               'offset' => $offset,
               'length' => $bytes,
               'position' => 0,
               // ! Reopen identity: flow-control callbacks never retain the
               //   descriptor, so pathname replacement is rejected before a
               //   later file read continues.
               'identity' => $identity,
            ];
            $size += $bytes;

            if (is_array($pad)) {
               $append = $pad['append'] ?? '';
               if (is_string($append) && $append !== '') {
                  $chunks[] = ['data' => $append, 'position' => 0];
                  $size += strlen($append);
               }
            }
         }
      }

      // :
      return [$chunks, $size];
   }
}
