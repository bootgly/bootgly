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


use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function hrtime;
use function is_resource;
use function ord;
use function pack;
use function str_repeat;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function time;
use function unpack;
use Closure;
use Generator;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_Framing;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame as WSFrame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


/**
 * Hot-path optimization invariants (v1.4.18):
 * - (A) `Packages::reading()` / `ingest()` / `relay()` / `settle()` nested re-entry, throw restoration & `OffsetDecoder` cleanup;
 * - (B) `Decoder_HTTP2` inline 9-byte `ord()` frame header boundaries (24-bit len incl. >= 65536 & 4-byte 31-bit MSB stream ID);
 * - (C) `Decoder_HTTP2` O(1) `expire()` gate, `$incompleteCount`, re-entrant `expire()`, `stage()`, `unwind()`, `guardDeferred`, `$checkedAuthority` cap & `$markDeferred`;
 * - (D) `Encoder_HTTP2` inline HEADERS/DATA packing, pre-existing `$outbox`, CONTINUATION (body + bodyless), `$Finish` fast/slow/fail paths, `permit() === false` & pipelined deferral;
 * - (E) `Decoder_Framing` single-frame non-empty FIN fast path, `$carryBefore > 0` reassembly, `$readNow` caching, `OffsetDecoder` handoff & all fallbacks;
 * - (F) `Decoder_` HTTP/1.1 memo scan short-circuit on pipelined, query-string, non-memoizable, header-`?` & cacheable requests.
 */
return new Test(
   description: 'Hot-path optimizations preserve protocol invariants across TCP, HTTP/1.1, HTTP/2 and WS',
   test: new Assertions(
      Case: function (): Generator {
         $getStatic = static function (string $class, string $prop): mixed {
            $Ref = new ReflectionProperty($class, $prop);
            return $Ref->getValue(null);
         };
         $setStatic = static function (string $class, string $prop, mixed $val): void {
            $Ref = new ReflectionProperty($class, $prop);
            $Ref->setValue(null, $val);
         };
         $getProp = static function (object $Obj, string $prop, null|string $class = null): mixed {
            $Ref = new ReflectionProperty($class ?? $Obj, $prop);
            return $Ref->getValue($Obj);
         };
         $setProp = static function (object $Obj, string $prop, mixed $val, null|string $class = null): void {
            $Ref = new ReflectionProperty($class ?? $Obj, $prop);
            $Ref->setValue($Obj, $val);
         };

         // @ Save all global/static state touched by this test (strict suite-order isolation)
         $savedDecoder = TCP_Server_CLI::$Decoder;
         $savedEncoder = TCP_Server_CLI::$Encoder;
         $savedContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : [];
         $savedIdleTimeout = TCP_Server_CLI::$connectionIdleTimeout;
         $savedMaxPending = TCP_Server_CLI::$maxPendingBytes;
         $savedMaxWorkerPending = TCP_Server_CLI::$maxWorkerPendingBytes;
         $savedHandler = isSet(SAPI::$Handler) ? SAPI::$Handler : null;
         $savedRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
         $savedResponse = isSet(HTTP_Server_CLI::$Response) ? HTTP_Server_CLI::$Response : null;
         $savedRouter = isSet(HTTP_Server_CLI::$Router) ? HTTP_Server_CLI::$Router : null;
         $savedAllowedHosts = Request::$allowedHosts;
         $savedMaxStreams = Decoder_HTTP2::$streams;
         $savedRequestWall = Decoder_HTTP2::$maxRequestWallTime;
         $savedWsMaxMsg = Session::$maxMessageSize;
         $savedConns = Connections::$Connections;
         $savedSupervised = $getStatic(Connections::class, 'Supervised');
         $savedSweeper = $getStatic(Connections::class, 'Sweeper');
         $savedSweep = $getStatic(Connections::class, 'sweep');
         $savedLingering = $getStatic(Connections::class, 'Lingering');
         $savedSlowLingering = $getStatic(Connections::class, 'SlowLingering');
         $savedCarrying = $getStatic(Connections::class, 'Carrying');

         // ! Clear encoder/TLS context so `reading()` invokes raw `SAPI::$Handler` identically in standalone and full-suite runs
         TCP_Server_CLI::$Encoder = null;
         TCP_Server_CLI::$context = [];

         $portSeq = 54000;
         $makePair = static function () use (&$portSeq): array {
            $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($pair === false) {
               throw new RuntimeException('stream_socket_pair failed');
            }
            stream_set_blocking($pair[0], false);
            stream_set_blocking($pair[1], false);
            $Conn = new Connection($pair[0], '127.0.0.1', ++$portSeq);
            return [$Conn, $Conn, $pair[0], $pair[1]];
         };

         $makeMaskedWS = static function (int $opcode, string $payload, bool $fin = true, int $rsv = 0, bool $masked = true): string {
            $b0 = ($fin ? 0x80 : 0x00) | ($rsv & 0x70) | ($opcode & 0x0F);
            $len = strlen($payload);
            $m = $masked ? 0x80 : 0x00;
            if ($len < 126) {
               $hdr = pack('CC', $b0, $m | $len);
            }
            else if ($len <= 0xFFFF) {
               $hdr = pack('CCn', $b0, $m | 126, $len);
            }
            else {
               $hdr = pack('CCJ', $b0, $m | 127, $len);
            }
            if ($masked === false) {
               return "{$hdr}{$payload}";
            }
            $mask = "\x37\xFA\x21\x3D";
            $out = $payload;
            for ($i = 0; $i < $len; $i++) {
               $out[$i] = $out[$i] ^ $mask[$i & 3];
            }
            return "{$hdr}{$mask}{$out}";
         };

         $parseH2Frames = static function (string $wire): array {
            $frames = [];
            $off = 0;
            $len = strlen($wire);
            while ($len - $off >= 9) {
               $plen = (ord($wire[$off]) << 16) | (ord($wire[$off + 1]) << 8) | ord($wire[$off + 2]);
               $type = ord($wire[$off + 3]);
               $flags = ord($wire[$off + 4]);
               $sid = ((ord($wire[$off + 5]) & 0x7f) << 24)
                  | (ord($wire[$off + 6]) << 16)
                  | (ord($wire[$off + 7]) << 8)
                  | ord($wire[$off + 8]);
               if ($len - $off < 9 + $plen) {
                  break;
               }
               $frames[] = [
                  'len' => $plen,
                  'type' => $type,
                  'flags' => $flags,
                  'stream' => $sid,
                  'payload' => substr($wire, $off + 9, $plen),
               ];
               $off += 9 + $plen;
            }
            return [$frames, $off === $len];
         };

         $toClose = [];

         try {
            // ================================================================
            // (A) Packages::reading() / ingest() / relay() / settle()
            // ================================================================
            [$ConnA1, $PkgA1, $sA1, $cA1] = $makePair();
            [$ConnA2, $PkgA2, $sA2, $cA2] = $makePair();
            $toClose[] = [$ConnA1, $sA1, $cA1];
            $toClose[] = [$ConnA2, $sA2, $cA2];

            $innerSawZero = false;
            $outerRestoredNormal = false;
            $outerRestoredThrow = false;
            $nestedThrowCaught = false;
            $outerCount = 0;

            $OuterDec = new class (
               $PkgA1,
               $PkgA2,
               $sA2,
               $cA2,
               $getStatic,
               $getProp,
               $setProp,
               $innerSawZero,
               $outerRestoredNormal,
               $outerRestoredThrow,
               $nestedThrowCaught,
               $outerCount
            ) implements Decoder {
               private Packages $Outer;
               private Packages $Inner;
               /** @var resource */
               private mixed $innerSock;
               /** @var resource */
               private mixed $innerPeer;
               private Closure $GetStatic;
               private Closure $GetProp;
               private Closure $SetProp;
               private bool $innerSawZero;
               private bool $outerRestoredNormal;
               private bool $outerRestoredThrow;
               private bool $nestedThrowCaught;
               private int $outerCount;

               /**
                * @param resource $innerSock
                * @param resource $innerPeer
                */
               public function __construct (
                  Packages $Outer,
                  Packages $Inner,
                  mixed $innerSock,
                  mixed $innerPeer,
                  Closure $GetStatic,
                  Closure $GetProp,
                  Closure $SetProp,
                  bool &$innerSawZero,
                  bool &$outerRestoredNormal,
                  bool &$outerRestoredThrow,
                  bool &$nestedThrowCaught,
                  int &$outerCount
               )
               {
                  $this->Outer = $Outer;
                  $this->Inner = $Inner;
                  $this->innerSock = $innerSock;
                  $this->innerPeer = $innerPeer;
                  $this->GetStatic = $GetStatic;
                  $this->GetProp = $GetProp;
                  $this->SetProp = $SetProp;
                  $this->innerSawZero = &$innerSawZero;
                  $this->outerRestoredNormal = &$outerRestoredNormal;
                  $this->outerRestoredThrow = &$outerRestoredThrow;
                  $this->nestedThrowCaught = &$nestedThrowCaught;
                  $this->outerCount = &$outerCount;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $this->outerCount++;
                  $Package->consumed = 1;
                  if ($this->outerCount === 1 && $size > 1) {
                     // @ Opt into OffsetDecoder so outer relay() holds non-zero $pipelineOffset & non-null $OffsetDecoder
                     ($this->SetProp)($this->Outer, 'OffsetDecoder', $this, Packages::class);
                  }
                  else if ($this->outerCount === 2) {
                     // @ Pre-seed a non-null sentinel onto `$this->Inner->OffsetDecoder` so nested
                     //   `reading()` non-vacuously proves per-instance clear & restore (R2-M3).
                     $Sentinel = new class implements Decoder {
                        public function decode (ServerPackages $Package, string $buffer, int $size): States
                        {
                           return States::Incomplete;
                        }
                     };
                     ($this->SetProp)($this->Inner, 'OffsetDecoder', $Sentinel, Packages::class);

                     // @ Trigger nested re-entrant reading() while outer relay() holds $pipelining=true, depth=1, offset=1
                     fwrite($this->innerPeer, 'X');
                     $saved = TCP_Server_CLI::$Decoder;
                     TCP_Server_CLI::$Decoder = new class ($this->GetStatic, $this->GetProp, $this->Inner, $this->innerSawZero) implements Decoder {
                        private Closure $GetStatic;
                        private Closure $GetProp;
                        private Packages $Inner;
                        private bool $sawZero;

                        public function __construct (Closure $GetStatic, Closure $GetProp, Packages $Inner, bool &$sawZero)
                        {
                           $this->GetStatic = $GetStatic;
                           $this->GetProp = $GetProp;
                           $this->Inner = $Inner;
                           $this->sawZero = &$sawZero;
                        }
                        public function decode (ServerPackages $Package, string $buffer, int $size): States
                        {
                           $this->sawZero = ($this->GetStatic)(Packages::class, 'pipelining') === false
                              && ($this->GetStatic)(Packages::class, 'pipelineDepth') === 0
                              && ($this->GetStatic)(Packages::class, 'pipelineOffset') === 0
                              && ($this->GetProp)($this->Inner, 'OffsetDecoder', Packages::class) === null;
                           $Package->consumed = $size;
                           return States::Complete;
                        }
                     };
                     $sock = $this->innerSock;
                     $this->Inner->reading($sock);
                     $this->outerRestoredNormal = ($this->GetStatic)(Packages::class, 'pipelining') === true
                        && ($this->GetStatic)(Packages::class, 'pipelineDepth') === 1
                        && ($this->GetStatic)(Packages::class, 'pipelineOffset') === 1
                        && ($this->GetProp)($this->Outer, 'OffsetDecoder', Packages::class) === $this
                        && ($this->GetProp)($this->Inner, 'OffsetDecoder', Packages::class) === $Sentinel;

                     // @ Nested re-entrant reading() that throws must still restore both static cursors and `$Inner->OffsetDecoder`
                     fwrite($this->innerPeer, 'Y');
                     TCP_Server_CLI::$Decoder = new class implements Decoder {
                        public function decode (ServerPackages $Package, string $buffer, int $size): States
                        {
                           throw new RuntimeException('nested-boom');
                        }
                     };
                     try {
                        $this->Inner->reading($sock);
                     }
                     catch (RuntimeException) {
                        $this->nestedThrowCaught = true;
                     }
                     $this->outerRestoredThrow = ($this->GetStatic)(Packages::class, 'pipelining') === true
                        && ($this->GetStatic)(Packages::class, 'pipelineDepth') === 1
                        && ($this->GetStatic)(Packages::class, 'pipelineOffset') === 1
                        && ($this->GetProp)($this->Outer, 'OffsetDecoder', Packages::class) === $this
                        && ($this->GetProp)($this->Inner, 'OffsetDecoder', Packages::class) === $Sentinel;
                     ($this->SetProp)($this->Inner, 'OffsetDecoder', null, Packages::class);
                     TCP_Server_CLI::$Decoder = $saved;
                  }
                  return States::Complete;
               }
            };

            TCP_Server_CLI::$Decoder = $OuterDec;
            SAPI::$Handler = static fn (): string => 'ok';

            // A1: Non-pipelined single-byte read
            fwrite($cA1, 'A');
            $PkgA1->reading($sA1);
            $a1SingleClean = $getStatic(Packages::class, 'pipelining') === false
               && $getStatic(Packages::class, 'pipelineDepth') === 0
               && $getStatic(Packages::class, 'pipelineOffset') === 0
               && $getProp($PkgA1, 'OffsetDecoder', Packages::class) === null;

            // A2: Pipelined 3-byte read triggering nested re-entry (normal + throwing)
            $outerCount = 0;
            fwrite($cA1, 'BCD');
            $PkgA1->reading($sA1);
            $a1AfterPipeClean = $getStatic(Packages::class, 'pipelining') === false
               && $getStatic(Packages::class, 'pipelineDepth') === 0
               && $getStatic(Packages::class, 'pipelineOffset') === 0
               && $getProp($PkgA1, 'OffsetDecoder', Packages::class) === null
               && $getProp($PkgA1, 'gathering', Packages::class) === false
               && $getProp($PkgA2, 'gathering', Packages::class) === false;

            // A3: Top-level relay() throw cleans cursors & gathering; settle() clears leaked OffsetDecoder (R1-M2)
            [$ConnA3, $PkgA3, $sA3, $cA3] = $makePair();
            $toClose[] = [$ConnA3, $sA3, $cA3];
            $throwOnSecond = 0;
            TCP_Server_CLI::$Decoder = new class ($PkgA3, $setProp, $throwOnSecond) implements Decoder {
               private Packages $Pkg;
               private Closure $SetProp;
               private int $calls;

               public function __construct (Packages $Pkg, Closure $SetProp, int &$calls)
               {
                  $this->Pkg = $Pkg;
                  $this->SetProp = $SetProp;
                  $this->calls = &$calls;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  $this->calls++;
                  if ($this->calls === 1) {
                     ($this->SetProp)($this->Pkg, 'OffsetDecoder', $this, Packages::class);
                     $Package->consumed = 1;
                     return States::Complete;
                  }
                  throw new RuntimeException('relay-boom');
               }
            };
            fwrite($cA3, 'ZZ');
            $relayThrowCaught = false;
            try {
               $PkgA3->reading($sA3);
            }
            catch (RuntimeException) {
               $relayThrowCaught = true;
            }
            $relayThrowClean = $relayThrowCaught
               && $getStatic(Packages::class, 'pipelining') === false
               && $getStatic(Packages::class, 'pipelineDepth') === 0
               && $getStatic(Packages::class, 'pipelineOffset') === 0
               && $getProp($PkgA3, 'OffsetDecoder', Packages::class) === null
               && $getProp($PkgA3, 'gathering', Packages::class) === false;

            // A4: Incomplete/Rejected settle() clears any OffsetDecoder set before exit (R1-M2)
            [$ConnA4, $PkgA4, $sA4, $cA4] = $makePair();
            $toClose[] = [$ConnA4, $sA4, $cA4];
            TCP_Server_CLI::$Decoder = new class ($PkgA4, $setProp) implements Decoder {
               private Packages $Pkg;
               private Closure $SetProp;

               public function __construct (Packages $Pkg, Closure $SetProp)
               {
                  $this->Pkg = $Pkg;
                  $this->SetProp = $SetProp;
               }
               public function decode (ServerPackages $Package, string $buffer, int $size): States
               {
                  ($this->SetProp)($this->Pkg, 'OffsetDecoder', $this, Packages::class);
                  $Package->consumed = 0;
                  return States::Rejected;
               }
            };
            fwrite($cA4, 'Q');
            $PkgA4->reading($sA4);
            $settleClearsOffset = $getProp($PkgA4, 'OffsetDecoder', Packages::class) === null;

            // A5: Decoder_HTTP2 flush() failure (Rejected) never leaks OffsetDecoder (R1-M2)
            [$ConnA5, $PkgA5, $sA5, $cA5] = $makePair();
            $toClose[] = [$ConnA5, $sA5, $cA5];
            $H2A5 = new Decoder_HTTP2;
            $PkgA5->Decoder = $H2A5;
            $PkgA5->decoded = $H2A5;
            $HPA5 = new HPACK;
            $hdrsA5 = $HPA5->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/f'],
               [':authority', 'a5.example'],
            ]);
            // Close peer socket so flush() of SETTINGS + ACK inside decode() fails and returns Rejected
            fclose($cA5);
            $wA5 = HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $hdrsA5)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $hdrsA5);
            $stA5 = $H2A5->decode($PkgA5, $wA5, strlen($wA5));
            $h2RejectNoOffsetLeak = $stA5 === States::Rejected
               && $getProp($PkgA5, 'OffsetDecoder', Packages::class) === null;

            yield new Assertion(
               description: 'A: Packages::reading()/relay()/settle() isolates/restores all cursors across single, pipelined, nested, throwing, and H2-rejected exits'
            )
               ->expect([
                  'single_clean' => $a1SingleClean,
                  'inner_saw_zero' => $innerSawZero,
                  'outer_restored_normal' => $outerRestoredNormal,
                  'nested_throw_caught' => $nestedThrowCaught,
                  'outer_restored_throw' => $outerRestoredThrow,
                  'outer_count' => $outerCount,
                  'after_clean' => $a1AfterPipeClean,
                  'relay_throw_clean' => $relayThrowClean,
                  'settle_clears_offset' => $settleClearsOffset,
                  'h2_reject_no_offset_leak' => $h2RejectNoOffsetLeak,
               ])
               ->to->be([
                  'single_clean' => true,
                  'inner_saw_zero' => true,
                  'outer_restored_normal' => true,
                  'nested_throw_caught' => true,
                  'outer_restored_throw' => true,
                  'outer_count' => 3,
                  'after_clean' => true,
                  'relay_throw_clean' => true,
                  'settle_clears_offset' => true,
                  'h2_reject_no_offset_leak' => true,
               ])->assert();

            // ================================================================
            // (B) Decoder_HTTP2 inline 9-byte ord() header boundaries
            // ================================================================
            [$ConnB1, $PkgB1, $sB1, $cB1] = $makePair();
            $toClose[] = [$ConnB1, $sB1, $cB1];
            $H2B1 = new Decoder_HTTP2;
            $H2B1->Local->frame = 65_536; // allow 0x010000 payload to verify high length byte [$offset]
            $PkgB1->Decoder = $H2B1;
            $PkgB1->decoded = $H2B1;
            $HPB = new HPACK;
            $getHdrs = $HPB->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/ord'],
               [':authority', 'example.test'],
            ]);

            // Exercise all 3 payload-length bytes (0, 255, 256, 16384, 65536 = 0x010000)
            // and all 4 stream-ID bytes with reserved MSB set (0x92345679 -> 0x12345679)
            $wireB1 = HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . pack('NCN', (0 << 8) | 0xEE, 0, 0x80000000)
               . pack('NCN', (255 << 8) | 0xEE, 0, 0) . str_repeat('a', 255)
               . pack('NCN', (256 << 8) | 0xEE, 0, 0) . str_repeat('b', 256)
               . pack('NCN', (16_384 << 8) | 0xEE, 0, 0) . str_repeat('c', 16_384)
               . pack('NCN', (65_536 << 8) | 0xEE, 0, 0) . str_repeat('e', 65_536)
               . pack('NCN', (strlen($getHdrs) << 8) | HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 0x92345679)
               . $getHdrs;

            $stateB1 = $H2B1->decode($PkgB1, $wireB1, strlen($wireB1));
            $b1Stream = HTTP_Server_CLI::$Request->stream ?? 0;
            $b1Path = HTTP_Server_CLI::$Request->URI ?? '';

            // 65537-byte frame (1 byte above 65536 Local->frame) -> FRAME_SIZE_ERROR (Rejected)
            $wireB2 = pack('NCN', (65_537 << 8) | 0xEE, 0, 0) . str_repeat('d', 65_537);
            $stateB2 = $H2B1->decode($PkgB1, $wireB2, strlen($wireB2));

            yield new Assertion(
               description: 'B: Decoder_HTTP2 inline ord() header decodes all 24-bit lengths (0..65536), masks 4-byte MSB stream IDs (0x92345679 -> 0x12345679), and rejects oversize'
            )
               ->expect([
                  'valid_complete' => $stateB1 === States::Complete,
                  'msb_masked_4byte_stream' => $b1Stream === 0x12345679,
                  'path_ok' => $b1Path === '/ord',
                  'oversize_rejected' => $stateB2 === States::Rejected,
               ])
               ->to->be([
                  'valid_complete' => true,
                  'msb_masked_4byte_stream' => true,
                  'path_ok' => true,
                  'oversize_rejected' => true,
               ])->assert();

            // ================================================================
            // (C) Decoder_HTTP2 O(1) expire() gate, $incompleteCount, stage(),
            //     unwind(), guardDeferred, $checkedAuthority cap, $markDeferred
            // ================================================================
            [$ConnC, $PkgC, $sC, $cC] = $makePair();
            $toClose[] = [$ConnC, $sC, $cC];
            $H2C = new class extends Decoder_HTTP2 {
               public int $expireCalls = 0;

               protected function expire (): bool
               {
                  $this->expireCalls++;
                  return parent::expire();
               }
            };
            $PkgC->Decoder = $H2C;
            $PkgC->decoded = $H2C;
            $HPC = new HPACK;
            $postHdrs = $HPC->encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/up'],
               [':authority', 'good.example'],
            ]);
            $trailers = $HPC->encode([['x-trailer', '1']]);
            $badAuthHdrs = $HPC->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/bad'],
               [':authority', 'bad@host.example'],
            ]);
            $longAuth = str_repeat('a', 300) . '.example';
            $longAuthHdrs = $HPC->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/long-auth'],
               [':authority', $longAuth],
            ]);

            // Gate test 1: unsettled (settled === false, opened === 0) MUST invoke expire()
            $wC0 = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '');
            $H2C->decode($PkgC, $wC0, strlen($wC0));
            $expUnsettled = $H2C->expireCalls;

            // Gate test 2: settled === true, idleDeadline === 0, opened === 0 MUST SKIP expire()
            $setProp($H2C, 'idleDeadline', 0, Decoder_HTTP2::class);
            $wCPing = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, '12345678');
            $H2C->decode($PkgC, $wCPing, strlen($wCPing));
            $expSettledIdle0 = $H2C->expireCalls;

            // Gate test 3: settled === true, idleDeadline > 0, opened === 0 MUST invoke expire()
            $setProp($H2C, 'idleDeadline', (int) hrtime(true) + 60_000_000_000, Decoder_HTTP2::class);
            $H2C->decode($PkgC, $wCPing, strlen($wCPing));
            $expIdleArmed = $H2C->expireCalls;

            // 1. Open two incomplete streams (1 and 3) -> verify stage() post-conditions
            $setProp($H2C, 'idleDeadline', 0, Decoder_HTTP2::class);
            $wC1 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postHdrs)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 3, $postHdrs);
            $H2C->decode($PkgC, $wC1, strlen($wC1));
            $incAfter2 = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            $stageArmed = $getProp($H2C, 'incompleteSince', Decoder_HTTP2::class) > 0
               && $getProp($H2C, 'reclaimable', Decoder_HTTP2::class) === true
               && $getProp($H2C, 'reclaimIdle', Decoder_HTTP2::class) === false;
            $authCached = $getProp($H2C, 'checkedAuthority', Decoder_HTTP2::class);

            // Gate test 4: opened > 0 MUST invoke expire()
            $expBeforeOpened = $H2C->expireCalls;
            $wC2 = Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, 'hi');
            $stData = $H2C->decode($PkgC, $wC2, strlen($wC2));
            $expWithOpened = $H2C->expireCalls > $expBeforeOpened;
            $incAfterData = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);

            // 3. RST_STREAM on already-ended stream 1 must NOT decrement $incompleteCount
            $wC3 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', 8));
            $H2C->decode($PkgC, $wC3, strlen($wC3));
            $incAfterEndedRst = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);

            // 4. End stream 3 via trailing HEADERS(END_STREAM)
            $wC4 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $trailers);
            $stTrail = $H2C->decode($PkgC, $wC4, strlen($wC4));
            $incAfterTrail = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            // Clear stream 3 cleanly
            unset($H2C->Streams[3]);
            $H2C->opened--;

            // 5. Open stream 5 incomplete, then RST_STREAM -> 1 -> 0
            $wC5 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 5, $postHdrs);
            $H2C->decode($PkgC, $wC5, strlen($wC5));
            $incOpen5 = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            $wC6 = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 5, pack('N', 8));
            $H2C->decode($PkgC, $wC6, strlen($wC6));
            $incRst5 = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);

            // 6. Re-entrant expire() guard (R1-L2): open streams 7 and 9 incomplete,
            //    both expired; stream 7's Owner closes stream 9 re-entrantly via deny(9) -> no underflow!
            $wC7 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 7, $postHdrs)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 9, $postHdrs);
            $H2C->decode($PkgC, $wC7, strlen($wC7));
            $incOpen79 = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            $pastNS = (int) hrtime(true) - 1_000_000_000;
            $H2C->Streams[7]->deadline = $pastNS;
            $H2C->Streams[9]->deadline = $pastNS;
            $H2C->Streams[7]->Owner = new class ($H2C) implements Disconnecting {
               private Decoder_HTTP2 $H2;

               public function __construct (Decoder_HTTP2 $H2)
               {
                  $this->H2 = $H2;
               }
               public function disconnect (): void
               {
                  $this->H2->deny(9, 408);
               }
            };
            $H2C->decode($PkgC, $wCPing, strlen($wCPing));
            $incExp79 = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            $openedExp79 = $H2C->opened;

            // 7. Changed invalid :authority emits real :status 400 HEADERS on $cC (flush drains outbox)
            // Drain prior frames from $cC first
            while (fread($cC, 65_536) !== '') {}
            $H2C->outbox = '';
            $wC8 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 11, $badAuthHdrs);
            $stBadAuth = $H2C->decode($PkgC, $wC8, strlen($wC8));
            $wireBadAuth = (string) fread($cC, 65_536);
            [$framesBadAuth] = $parseH2Frames($wireBadAuth);
            $badAuthStatus = '';
            $HPClientC = new HPACK;
            foreach ($framesBadAuth as $fr) {
               if ($fr['type'] === HTTP2::FRAME_HEADERS && $fr['stream'] === 11) {
                  $decHdrs = $HPClientC->decode($fr['payload'], 16_384);
                  foreach ($decHdrs ?? [] as [$hn, $hv]) {
                     if ($hn === ':status') {
                        $badAuthStatus = $hv;
                     }
                  }
               }
            }
            $badAuthRefused = $stBadAuth === States::Incomplete
               && $badAuthStatus === '400'
               && $getProp($H2C, 'checkedAuthority', Decoder_HTTP2::class) === 'good.example';

            // 8. > 255-byte valid :authority passes without polluting $checkedAuthority (R1-L1)
            //    AND dispatch() fast path clears stale $guardDeferred (R1-H2)
            $setProp($H2C, 'stalledSince', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'incompleteSince', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'incompleteAborts', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'abortedAt', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'idleDeadline', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'handshakeDeadline', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'timer', 0, Decoder_HTTP2::class);
            $setProp($H2C, 'guardExpired', false, Decoder_HTTP2::class);
            $setProp($H2C, 'guardDeferred', true, Decoder_HTTP2::class);
            $wC9 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 13, $longAuthHdrs);
            $stLongAuth = $H2C->decode($PkgC, $wC9, strlen($wC9));
            $longAuthNotCached = $stLongAuth === States::Complete
               && $getProp($H2C, 'checkedAuthority', Decoder_HTTP2::class) === 'good.example';
            $guardDefClearedFast = $getProp($H2C, 'guardDeferred', Decoder_HTTP2::class) === false;
            unset($H2C->Streams[13]);
            $H2C->opened--;

            // 9. unwind() slow path clears $idleDeadline and $guardDeferred when $preserveIdle === false
            $setProp($H2C, 'idleDeadline', (int) hrtime(true) + 60_000_000_000, Decoder_HTTP2::class);
            $setProp($H2C, 'guardDeferred', true, Decoder_HTTP2::class);
            $wC10 = Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 15, $longAuthHdrs);
            $H2C->decode($PkgC, $wC10, strlen($wC10));
            $unwindCleared = $getProp($H2C, 'idleDeadline', Decoder_HTTP2::class) === 0
               && $getProp($H2C, 'guardDeferred', Decoder_HTTP2::class) === false;

            // 10. disconnect() resets $incompleteCount and $checkedAuthority
            $H2C->disconnect();
            $incAfterDisc = $getProp($H2C, 'incompleteCount', Decoder_HTTP2::class);
            $authAfterDisc = $getProp($H2C, 'checkedAuthority', Decoder_HTTP2::class);

            // 11. Pipelined clean fast path stamps $streamAtSec immediately so trailing PING never sees a stale anchor (R1-M1, R2-L1)
            [$ConnCM, $PkgCM, $sCM, $cCM] = $makePair();
            $toClose[] = [$ConnCM, $sCM, $cCM];
            $H2CM = new Decoder_HTTP2;
            $PkgCM->Decoder = $H2CM;
            $PkgCM->decoded = $H2CM;
            $HPCM = new HPACK;
            $hdrsCM = $HPCM->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/m'],
               [':authority', 'cm.example'],
            ]);
            TCP_Server_CLI::$connectionIdleTimeout = 5;
            TCP_Server_CLI::$Decoder = $H2CM;
            $tBefore = time();
            SAPI::$Handler = static function () use ($PkgCM, $H2CM, $setProp): string {
               $Req = HTTP_Server_CLI::$Request;
               if ($Req->stream === 3) {
                  // Backdate streamAtSec far past idleTimeout while stream 3 runs (simulating slow sync handler)
                  $setProp($H2CM, 'streamAtSec', time() - 30, Decoder_HTTP2::class);
               }
               $Res = (new Response)(code: 200, body: 'ok');
               $len = null;
               return Encoder_HTTP2::frame($Res, 200, $Req, [], $PkgCM, $len);
            };
            fwrite(
               $cCM,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $hdrsCM)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $hdrsCM)
               . Frame::pack(HTTP2::FRAME_PING, 0, 0, 'PINGTAIL')
            );
            $PkgCM->reading($sCM);
            TCP_Server_CLI::$connectionIdleTimeout = $savedIdleTimeout;
            $markRefreshedNoGoaway = $PkgCM->rejected === false
               && $ConnCM->status === Connections::STATUS_ESTABLISHED
               && $getProp($H2CM, 'streamAtSec', Decoder_HTTP2::class) >= $tBefore;

            yield new Assertion(
               description: 'C: Decoder_HTTP2 O(1) expire() gate, $incompleteCount, re-entrant expire(), stage()/unwind()/guardDeferred, $checkedAuthority cap, and pipelined $streamAtSec trailing-PING safety'
            )
               ->expect([
                  'exp_unsettled' => $expUnsettled === 1,
                  'exp_settled_skipped' => $expSettledIdle0 === 1,
                  'exp_idle_armed' => $expIdleArmed === 2,
                  'exp_with_opened' => $expWithOpened,
                  'inc_2' => $incAfter2,
                  'stage_armed' => $stageArmed,
                  'auth_cached' => $authCached,
                  'data_complete' => $stData === States::Complete,
                  'inc_after_data' => $incAfterData,
                  'inc_after_ended_rst' => $incAfterEndedRst,
                  'trail_complete' => $stTrail === States::Complete,
                  'inc_after_trail' => $incAfterTrail,
                  'inc_open_5' => $incOpen5,
                  'inc_rst_5' => $incRst5,
                  'inc_open_79' => $incOpen79,
                  'reentrant_expire_no_underflow' => $incExp79 === 0 && $openedExp79 === 0,
                  'bad_auth_400_wire' => $badAuthRefused,
                  'long_auth_not_cached' => $longAuthNotCached,
                  'guard_deferred_cleared_fast' => $guardDefClearedFast,
                  'unwind_cleared' => $unwindCleared,
                  'disc_reset' => $incAfterDisc === 0 && $authAfterDisc === '',
                  'mark_deferred_refreshed' => $markRefreshedNoGoaway,
               ])
               ->to->be([
                  'exp_unsettled' => true,
                  'exp_settled_skipped' => true,
                  'exp_idle_armed' => true,
                  'exp_with_opened' => true,
                  'inc_2' => 2,
                  'stage_armed' => true,
                  'auth_cached' => 'good.example',
                  'data_complete' => true,
                  'inc_after_data' => 1,
                  'inc_after_ended_rst' => 1,
                  'trail_complete' => true,
                  'inc_after_trail' => 0,
                  'inc_open_5' => 1,
                  'inc_rst_5' => 0,
                  'inc_open_79' => 2,
                  'reentrant_expire_no_underflow' => true,
                  'bad_auth_400_wire' => true,
                  'long_auth_not_cached' => true,
                  'guard_deferred_cleared_fast' => true,
                  'unwind_cleared' => true,
                  'disc_reset' => true,
                  'mark_deferred_refreshed' => true,
               ])->assert();

            // ================================================================
            // (D) Encoder_HTTP2 inline packing, CONTINUATION, $Finish paths
            // ================================================================
            [$ConnD, $PkgD, $sD, $cD] = $makePair();
            $toClose[] = [$ConnD, $sD, $cD];
            $H2D = new Decoder_HTTP2;
            $PkgD->Decoder = $H2D;
            $PkgD->decoded = $H2D;
            $HPD = new HPACK;
            $reqHdrsD = $HPD->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/enc'],
               [':authority', 'enc.example'],
            ]);

            // Direct multi-frame decode ($startOffset === 0 => $pipelining === false)
            $initD = HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $reqHdrsD)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $reqHdrsD);
            $H2D->decode($PkgD, $initD, strlen($initD));
            $directPipeliningFalse = $getProp($H2D, 'pipelining') === false;

            // D1: One-frame HEADERS + DATA inline pack WITH non-empty pre-existing $outbox on fast path
            $H2D->outbox = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'PREOUTBX');
            $ResD1 = (new Response)(code: 200, body: 'hello-h2');
            $lenD1 = null;
            $wireD1 = Encoder_HTTP2::frame($ResD1, 200, HTTP_Server_CLI::$Request, [], $PkgD, $lenD1);
            [$framesD1, $exactD1] = $parseH2Frames($wireD1);
            $d1ReclaimEager = $getProp($H2D, 'reclaimable') === true;

            // D2: Bodyless HEADERS inline pack + re-entrant Stream::close() writing to $H2->outbox
            $H2D->decode($PkgD, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $reqHdrsD), 9 + strlen($reqHdrsD));
            $H2D->outbox = '';
            $sentinel = Frame::pack(HTTP2::FRAME_PING, HTTP2::FLAG_ACK, 0, 'REENTRAN');
            $H2D->Streams[5]->Owner = new class ($H2D, $sentinel) implements Disconnecting {
               private Decoder_HTTP2 $H2;
               private string $bytes;

               public function __construct (Decoder_HTTP2 $H2, string $bytes)
               {
                  $this->H2 = $H2;
                  $this->bytes = $bytes;
               }
               public function disconnect (): void
               {
                  $this->H2->outbox .= $this->bytes;
               }
            };
            $ResD2 = (new Response)(code: 204, body: '');
            $lenD2 = null;
            $wireD2 = Encoder_HTTP2::frame($ResD2, 204, HTTP_Server_CLI::$Request, [], $PkgD, $lenD2);
            [$framesD2, $exactD2] = $parseH2Frames($wireD2);
            $d2OrderOk = count($framesD2) === 2
               && $framesD2[0]['type'] === HTTP2::FRAME_HEADERS
               && $framesD2[0]['stream'] === 5
               && ($framesD2[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
               && $framesD2[1]['type'] === HTTP2::FRAME_PING
               && $framesD2[1]['payload'] === 'REENTRAN';

            // D3: CONTINUATION fallback for BOTH body+headers and bodyless 204 when $Remote->frame < strlen($block)
            $H2D->Remote->frame = 16;
            $H2D->decode($PkgD, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $reqHdrsD), 9 + strlen($reqHdrsD));
            $H2D->outbox = '';
            $ResD3 = (new Response)(code: 200, body: 'ok');
            $ResD3->Header->set('X-Long-Header', str_repeat('z', 48));
            $lenD3 = null;
            $wireD3 = Encoder_HTTP2::frame($ResD3, 200, HTTP_Server_CLI::$Request, [], $PkgD, $lenD3);
            [$framesD3, $exactD3] = $parseH2Frames($wireD3);
            $d3HasCont = count($framesD3) >= 3
               && $framesD3[0]['type'] === HTTP2::FRAME_HEADERS
               && ($framesD3[0]['flags'] & HTTP2::FLAG_END_HEADERS) === 0
               && $framesD3[1]['type'] === HTTP2::FRAME_CONTINUATION
               && $framesD3[count($framesD3) - 1]['type'] === HTTP2::FRAME_DATA
               && $framesD3[count($framesD3) - 1]['payload'] === 'ok';

            // Bodyless CONTINUATION
            $H2D->decode($PkgD, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 9, $reqHdrsD), 9 + strlen($reqHdrsD));
            $H2D->outbox = '';
            $ResD3b = (new Response)(code: 204, body: '');
            $ResD3b->Header->set('X-Long-Empty', str_repeat('q', 48));
            $lenD3b = null;
            $wireD3b = Encoder_HTTP2::frame($ResD3b, 204, HTTP_Server_CLI::$Request, [], $PkgD, $lenD3b);
            [$framesD3b, $exactD3b] = $parseH2Frames($wireD3b);
            $d3bBodylessCont = $exactD3b
               && count($framesD3b) >= 2
               && $framesD3b[0]['type'] === HTTP2::FRAME_HEADERS
               && ($framesD3b[0]['flags'] & HTTP2::FLAG_END_STREAM) !== 0
               && ($framesD3b[0]['flags'] & HTTP2::FLAG_END_HEADERS) === 0
               && $framesD3b[count($framesD3b) - 1]['type'] === HTTP2::FRAME_CONTINUATION
               && ($framesD3b[count($framesD3b) - 1]['flags'] & HTTP2::FLAG_END_HEADERS) !== 0;

            // D4: Anti-vacuous pipelined 3-frame H2 batch via Packages::reading() (raw SAPI::$Handler):
            //     verifies per-stream pipelining flag, reclaimable/markDeferred transitions, and actual wire delivery on $cD4
            [$ConnD4, $PkgD4, $sD4, $cD4] = $makePair();
            $toClose[] = [$ConnD4, $sD4, $cD4];
            $H2D4 = new Decoder_HTTP2;
            $PkgD4->Decoder = $H2D4;
            $PkgD4->decoded = $H2D4;
            $HPD4 = new HPACK;
            $reqHdrsD4 = $HPD4->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/pipe'],
               [':authority', 'pipe.example'],
            ]);
            TCP_Server_CLI::$Decoder = $H2D4;
            $d4Trace = [];
            SAPI::$Handler = static function () use ($PkgD4, $H2D4, $getProp, &$d4Trace): string {
               $Req = HTTP_Server_CLI::$Request;
               $pipeBefore = $getProp($H2D4, 'pipelining');
               $Res = (new Response)(code: 200, body: "s{$Req->stream}");
               $len = null;
               $wire = Encoder_HTTP2::frame($Res, 200, $Req, [], $PkgD4, $len);
               $d4Trace[$Req->stream] = [
                  'pipe_before' => $pipeBefore,
                  'pipe_after' => $getProp($H2D4, 'pipelining'),
                  'reclaimable' => $getProp($H2D4, 'reclaimable'),
                  'stream_sec_set' => $getProp($H2D4, 'streamAtSec') > 0,
                  'parked_response' => $getProp($H2D4, 'parkedResponse'),
               ];
               return $wire;
            };
            fwrite(
               $cD4,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $reqHdrsD4)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $reqHdrsD4)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $reqHdrsD4)
            );
            $PkgD4->reading($sD4);
            $d4Wire = (string) fread($cD4, 65_536);
            [$d4Frames] = $parseH2Frames($d4Wire);
            $d4Bodies = [];
            foreach ($d4Frames as $fr) {
               if ($fr['type'] === HTTP2::FRAME_DATA) {
                  $d4Bodies[$fr['stream']] = $fr['payload'];
               }
            }
            $d4StateOk = ($d4Trace[1] ?? null) === [
                  'pipe_before' => false,
                  'pipe_after' => false,
                  'reclaimable' => true,
                  'stream_sec_set' => true,
                  'parked_response' => true,
               ]
               && ($d4Trace[3] ?? null) === [
                  'pipe_before' => true,
                  'pipe_after' => false,
                  'reclaimable' => false,
                  'stream_sec_set' => true,
                  'parked_response' => true,
               ]
               && ($d4Trace[5] ?? null) === [
                  'pipe_before' => false,
                  'pipe_after' => false,
                  'reclaimable' => true,
                  'stream_sec_set' => true,
                  'parked_response' => true,
               ]
               && $getProp($PkgD4, 'ReclaimableDecoder', Packages::class) === $H2D4
               && $d4Bodies === [1 => 's1', 3 => 's3', 5 => 's5'];

            // D5: $Finish slow paths: (a) opened > 0 does not mark idle; (b) window < 16384 falls through to park();
            //     (c) park()->fail() rejecting $Package returns '' with $length === 0
            [$ConnD5, $PkgD5, $sD5, $cD5] = $makePair();
            $toClose[] = [$ConnD5, $sD5, $cD5];
            $H2D5 = new Decoder_HTTP2;
            $PkgD5->Decoder = $H2D5;
            $PkgD5->decoded = $H2D5;
            $HPD5 = new HPACK;
            $postD5 = $HPD5->encode([
               [':method', 'POST'],
               [':scheme', 'http'],
               [':path', '/s'],
               [':authority', 'd5.example'],
            ]);
            $getD5 = $HPD5->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/g'],
               [':authority', 'd5.example'],
            ]);
            // Open incomplete stream 1 + complete stream 3
            $H2D5->decode(
               $PkgD5,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, $postD5)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 3, $getD5),
               24 + 9 + (9 + strlen($postD5)) + (9 + strlen($getD5))
            );
            $H2D5->outbox = '';
            $lenD5a = null;
            $wireD5a = Encoder_HTTP2::frame((new Response)(code: 200, body: 'a'), 200, HTTP_Server_CLI::$Request, [], $PkgD5, $lenD5a);
            $d5aNotIdle = $wireD5a !== ''
               && $H2D5->opened === 1
               && $getProp($H2D5, 'reclaimIdle') === false;

            // Close stream 1, lower send window below 16384 -> slow path park() does NOT mark healthy idle
            $H2D5->decode($PkgD5, Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', 8)), 13);
            $H2D5->window = 1024;
            $H2D5->decode($PkgD5, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 5, $getD5), 9 + strlen($getD5));
            $H2D5->outbox = '';
            $lenD5b = null;
            $wireD5b = Encoder_HTTP2::frame((new Response)(code: 200, body: 'b'), 200, HTTP_Server_CLI::$Request, [], $PkgD5, $lenD5b);
            $d5bLowWinSlow = $wireD5b !== ''
               && $getProp($H2D5, 'reclaimable') === true
               && $getProp($H2D5, 'reclaimIdle') === false;

            // D5c: $Finish returns false when $Package already rejected/closed during park()
            $H2D5->window = 65_535;
            $H2D5->decode($PkgD5, Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 7, $getD5), 9 + strlen($getD5));
            $H2D5->outbox = '';
            $H2D5->Streams[7]->Owner = new class ($PkgD5) implements Disconnecting {
               private Packages $Pkg;

               public function __construct (Packages $Pkg)
               {
                  $this->Pkg = $Pkg;
               }
               public function disconnect (): void
               {
                  $this->Pkg->reject('');
               }
            };
            $lenD5c = null;
            $wireD5c = Encoder_HTTP2::frame((new Response)(code: 200, body: 'c'), 200, HTTP_Server_CLI::$Request, [], $PkgD5, $lenD5c);
            $d5cRejectedEmpty = $wireD5c === '' && $lenD5c === 0 && $H2D5->outbox === '';

            // D6: Encoder_HTTP2 permit() === false branch emits HEADERS + RST_STREAM(ENHANCE_YOUR_CALM)
            [$ConnD6, $PkgD6, $sD6, $cD6] = $makePair();
            $toClose[] = [$ConnD6, $sD6, $cD6];
            $H2D6 = new Decoder_HTTP2;
            $PkgD6->Decoder = $H2D6;
            $PkgD6->decoded = $H2D6;
            $HPD6 = new HPACK;
            $getD6 = $HPD6->encode([
               [':method', 'GET'],
               [':scheme', 'http'],
               [':path', '/big'],
               [':authority', 'd6.example'],
            ]);
            $H2D6->decode(
               $PkgD6,
               HTTP2::PREFACE
               . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0, '')
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $getD6),
               24 + 9 + (9 + strlen($getD6))
            );
            $H2D6->outbox = '';
            TCP_Server_CLI::$maxPendingBytes = 1024;
            $lenD6 = null;
            $wireD6 = Encoder_HTTP2::frame((new Response)(code: 200, body: str_repeat('B', 4096)), 200, HTTP_Server_CLI::$Request, [], $PkgD6, $lenD6);
            TCP_Server_CLI::$maxPendingBytes = $savedMaxPending;
            [$framesD6, $exactD6] = $parseH2Frames($wireD6);
            $d6PermitRst = $exactD6
               && count($framesD6) === 2
               && $framesD6[0]['type'] === HTTP2::FRAME_HEADERS
               && $framesD6[1]['type'] === HTTP2::FRAME_RST_STREAM
               && $framesD6[1]['payload'] === pack('N', Errors::EnhanceYourCalm->value);

            yield new Assertion(
               description: 'D: Encoder_HTTP2 inline packing, pre-existing outbox, CONTINUATION (body/bodyless), anti-vacuous pipelined deferral, $Finish slow/fail paths, and permit() refusal'
            )
               ->expect([
                  'direct_pipelining_false' => $directPipeliningFalse,
                  'd1_exact' => $exactD1,
                  'd1_types' => [$framesD1[0]['type'] ?? -1, $framesD1[1]['type'] ?? -1, $framesD1[2]['type'] ?? -1],
                  'd1_pre_outbox' => $framesD1[0]['payload'] ?? '',
                  'd1_body' => $framesD1[2]['payload'] ?? '',
                  'd1_reclaim_eager' => $d1ReclaimEager,
                  'd2_exact' => $exactD2,
                  'd2_order_ok' => $d2OrderOk,
                  'd3_exact' => $exactD3,
                  'd3_has_cont' => $d3HasCont,
                  'd3b_bodyless_cont' => $d3bBodylessCont,
                  'd4_state_and_wire_ok' => $d4StateOk,
                  'd5a_opened_not_idle' => $d5aNotIdle,
                  'd5b_low_win_slow' => $d5bLowWinSlow,
                  'd5c_rejected_empty' => $d5cRejectedEmpty,
                  'd6_permit_rst' => $d6PermitRst,
               ])
               ->to->be([
                  'direct_pipelining_false' => true,
                  'd1_exact' => true,
                  'd1_types' => [HTTP2::FRAME_PING, HTTP2::FRAME_HEADERS, HTTP2::FRAME_DATA],
                  'd1_pre_outbox' => 'PREOUTBX',
                  'd1_body' => 'hello-h2',
                  'd1_reclaim_eager' => true,
                  'd2_exact' => true,
                  'd2_order_ok' => true,
                  'd3_exact' => true,
                  'd3_has_cont' => true,
                  'd3b_bodyless_cont' => true,
                  'd4_state_and_wire_ok' => true,
                  'd5a_opened_not_idle' => true,
                  'd5b_low_win_slow' => true,
                  'd5c_rejected_empty' => true,
                  'd6_permit_rst' => true,
               ])->assert();

            // ================================================================
            // (E) Decoder_Framing single-frame FIN fast path & all fallbacks
            // ================================================================
            $Framing = new Decoder_Framing;
            $runWSFrame = static function (string $bytes, null|int $msgLimit = null) use ($makePair, $Framing, &$toClose): array {
               [$Conn, $Pkg, $s, $c] = $makePair();
               $toClose[] = [$Conn, $s, $c];
               $Sess = new Session($Conn);
               $prevLimit = Session::$maxMessageSize;
               if ($msgLimit !== null) {
                  Session::$maxMessageSize = $msgLimit;
               }
               $Pkg->Decoder = $Framing;
               $Pkg->decoded = $Sess;
               try {
                  $state = $Framing->decode($Pkg, $bytes, strlen($bytes));
               }
               finally {
                  Session::$maxMessageSize = $prevLimit;
               }
               $closeCode = 0;
               if ($Sess->outbox !== '') {
                  $F = WSFrame::decode($Sess->outbox, 0, 1024);
                  if ($F !== null && $F->opcode === WS::OPCODE_CLOSE && strlen($F->payload) >= 2) {
                     /** @var array{1: int} $u */
                     $u = unpack('n', substr($F->payload, 0, 2));
                     $closeCode = $u[1];
                  }
               }
               return [
                  'state' => $state,
                  'msg' => $Sess->Message?->payload,
                  'opcode' => $Sess->Message?->opcode,
                  'close' => $closeCode,
                  'consumed' => $Pkg->consumed,
               ];
            };

            $eText = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, 'olá-🚀'));
            $eBadUtf8 = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, "\xFF\xFE"));
            $eSurrogate = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, "\xED\xA0\x80"));
            $eOverlong = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, "\xC0\xAF"));
            $eBinary = $runWSFrame($makeMaskedWS(WS::OPCODE_BINARY, "\xFF\xFE\x00"));
            $eTooBig = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, str_repeat('a', 32)), 16);
            $eRsv = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, 'hi', true, 0x40));
            $eUnmasked = $runWSFrame($makeMaskedWS(WS::OPCODE_TEXT, 'hi', true, 0, false));

            // 0-byte empty FIN TEXT bypasses fast path and hits 65th empty-frame cap (1008)
            [$ConnEE, $PkgEE, $sEE, $cEE] = $makePair();
            $toClose[] = [$ConnEE, $sEE, $cEE];
            $SessEE = new Session($ConnEE);
            $PkgEE->Decoder = $Framing;
            $PkgEE->decoded = $SessEE;
            $emptyWire = $makeMaskedWS(WS::OPCODE_TEXT, '');
            $emptyClose = 0;
            for ($k = 0; $k < 65; $k++) {
               $SessEE->outbox = '';
               $Framing->decode($PkgEE, $emptyWire, strlen($emptyWire));
               if ($SessEE->disconnected) {
                  $F = WSFrame::decode($SessEE->outbox, 0, 1024);
                  if ($F !== null && $F->opcode === WS::OPCODE_CLOSE && strlen($F->payload) >= 2) {
                     /** @var array{1: int} $u */
                     $u = unpack('n', substr($F->payload, 0, 2));
                     $emptyClose = $u[1];
                  }
                  break;
               }
            }

            // Fragmented FIN=0 + CONTINUATION FIN=1
            [$ConnEF, $PkgEF, $sEF, $cEF] = $makePair();
            $toClose[] = [$ConnEF, $sEF, $cEF];
            $SessEF = new Session($ConnEF);
            $PkgEF->Decoder = $Framing;
            $PkgEF->decoded = $SessEF;
            $fragWire = $makeMaskedWS(WS::OPCODE_TEXT, 'part1-', false)
               . $makeMaskedWS(WS::OPCODE_CONTINUATION, 'part2', true);
            $stFrag = $Framing->decode($PkgEF, $fragWire, strlen($fragWire));
            $fragMsg = $SessEF->Message?->payload;

            // Mid-fragmentation guard: FIN=1 TEXT while reassemblyOpcode !== 0 must bypass fast path and close 1002
            [$ConnEM, $PkgEM, $sEM, $cEM] = $makePair();
            $toClose[] = [$ConnEM, $sEM, $cEM];
            $SessEM = new Session($ConnEM);
            $PkgEM->Decoder = $Framing;
            $PkgEM->decoded = $SessEM;
            $partOpen = $makeMaskedWS(WS::OPCODE_TEXT, 'open', false);
            $Framing->decode($PkgEM, $partOpen, strlen($partOpen));
            $illegalFin = $makeMaskedWS(WS::OPCODE_TEXT, 'nested', true);
            $Framing->decode($PkgEM, $illegalFin, strlen($illegalFin));
            $midFragClose = 0;
            if ($SessEM->outbox !== '') {
               $FM = WSFrame::decode($SessEM->outbox, 0, 1024);
               if ($FM !== null && $FM->opcode === WS::OPCODE_CLOSE && strlen($FM->payload) >= 2) {
                  /** @var array{1: int} $uM */
                  $uM = unpack('n', substr($FM->payload, 0, 2));
                  $midFragClose = $uM[1];
               }
            }

            // Split single-frame ($carryBefore > 0) reassembly onto fast path + trailing pipelined frame:
            // clears $Session->Buffers->retained === 0 and $Session->deadline === 0, exact $consumed
            [$ConnEC, $PkgEC, $sEC, $cEC] = $makePair();
            $toClose[] = [$ConnEC, $sEC, $cEC];
            $SessEC = new Session($ConnEC);
            $PkgEC->Decoder = $Framing;
            $PkgEC->decoded = $SessEC;
            $full1 = $makeMaskedWS(WS::OPCODE_TEXT, 'split-fast');
            $full2 = $makeMaskedWS(WS::OPCODE_TEXT, 'tail-frame');
            $cut = 4;
            $p1 = substr($full1, 0, $cut);
            $p2 = substr($full1, $cut) . $full2;
            $stEC1 = $Framing->decode($PkgEC, $p1, strlen($p1));
            $carryHeld = $stEC1 === States::Incomplete && $SessEC->Buffers->retained > 0;
            $stEC2 = $Framing->decode($PkgEC, $p2, strlen($p2));
            $carryFastClean = $stEC2 === States::Complete
               && $SessEC->Message?->payload === 'split-fast'
               && $SessEC->Buffers->retained === 0
               && $SessEC->deadline === 0
               && $PkgEC->consumed === strlen($full1) - $cut;

            // Pipelined 2 single-frame FIN TEXT frames via Packages::reading():
            // proves OffsetDecoder === $Framing DURING frame 1, $readNow reused on frame 2, refreshed on next read
            [$ConnEP, $PkgEP, $sEP, $cEP] = $makePair();
            $toClose[] = [$ConnEP, $sEP, $cEP];
            $SessEP = new Session($ConnEP);
            $PkgEP->Decoder = $Framing;
            $PkgEP->decoded = $SessEP;
            TCP_Server_CLI::$Decoder = $Framing;
            $seenMsgs = [];
            $offsetDuringFrame1 = false;
            $frame2Activity = 0;
            $sentinelTs = 1_700_000_123;
            SAPI::$Handler = static function () use ($PkgEP, $Framing, $SessEP, $getProp, $setStatic, $sentinelTs, &$seenMsgs, &$offsetDuringFrame1, &$frame2Activity): string {
               $payload = $SessEP->Message?->payload ?? '';
               $seenMsgs[] = $payload;
               if ($payload === 'frame-1') {
                  $offsetDuringFrame1 = $getProp($PkgEP, 'OffsetDecoder', Packages::class) === $Framing;
                  // Stamp sentinel into $readNow between frame 1 and frame 2 to prove frame 2 reuses cached $readNow
                  $setStatic(Decoder_Framing::class, 'readNow', $sentinelTs);
               }
               else if ($payload === 'frame-2') {
                  $frame2Activity = $SessEP->lastActivity;
               }
               return '';
            };
            fwrite(
               $cEP,
               $makeMaskedWS(WS::OPCODE_TEXT, 'frame-1')
               . $makeMaskedWS(WS::OPCODE_TEXT, 'frame-2')
            );
            $PkgEP->reading($sEP);
            $epOffsetCleared = $getProp($PkgEP, 'OffsetDecoder', Packages::class) === null;
            // Fresh read ($startOffset === 0) must refresh $readNow away from $sentinelTs
            fwrite($cEP, $makeMaskedWS(WS::OPCODE_TEXT, 'frame-3'));
            $PkgEP->reading($sEP);
            $readNowRefreshed = $SessEP->lastActivity !== $sentinelTs && $SessEP->lastActivity >= time() - 5;

            yield new Assertion(
               description: 'E: Decoder_Framing single-frame FIN fast path enforces UTF-8, binary, size, RSV, mask, empty cap, mid-frag 1002, carry reassembly, OffsetDecoder handoff, and $readNow caching'
            )
               ->expect([
                  'text_ok' => $eText['state'] === States::Complete && $eText['msg'] === 'olá-🚀',
                  'bad_utf8_1007' => $eBadUtf8['close'] === 1007,
                  'surrogate_1007' => $eSurrogate['close'] === 1007,
                  'overlong_1007' => $eOverlong['close'] === 1007,
                  'binary_ok' => $eBinary['state'] === States::Complete && $eBinary['msg'] === "\xFF\xFE\x00" && $eBinary['opcode'] === WS::OPCODE_BINARY,
                  'toobig_1009' => $eTooBig['close'] === 1009,
                  'rsv_1002' => $eRsv['close'] === 1002,
                  'unmasked_1002' => $eUnmasked['close'] === 1002,
                  'empty_65_1008' => $emptyClose === 1008,
                  'frag_ok' => $stFrag === States::Complete && $fragMsg === 'part1-part2',
                  'mid_frag_1002' => $midFragClose === 1002,
                  'carry_held' => $carryHeld,
                  'carry_fast_clean' => $carryFastClean,
                  'pipe_msgs' => $seenMsgs,
                  'offset_during_frame1' => $offsetDuringFrame1,
                  'frame2_reused_readnow' => $frame2Activity === $sentinelTs,
                  'offset_cleared' => $epOffsetCleared,
                  'readnow_refreshed' => $readNowRefreshed,
               ])
               ->to->be([
                  'text_ok' => true,
                  'bad_utf8_1007' => true,
                  'surrogate_1007' => true,
                  'overlong_1007' => true,
                  'binary_ok' => true,
                  'toobig_1009' => true,
                  'rsv_1002' => true,
                  'unmasked_1002' => true,
                  'empty_65_1008' => true,
                  'frag_ok' => true,
                  'mid_frag_1002' => true,
                  'carry_held' => true,
                  'carry_fast_clean' => true,
                  'pipe_msgs' => ['frame-1', 'frame-2', 'frame-3'],
                  'offset_during_frame1' => true,
                  'frame2_reused_readnow' => true,
                  'offset_cleared' => true,
                  'readnow_refreshed' => true,
               ])->assert();

            // ================================================================
            // (F) Decoder_ HTTP/1.1 memo scan short-circuit
            // ================================================================
            $H1 = new Decoder_;
            [$ConnF1, $PkgF1, $sF1, $cF1] = $makePair();
            $toClose[] = [$ConnF1, $sF1, $cF1];
            $pipeBuf = "GET /pipeline HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n"
               . "GET /pipeline HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
            $stF1 = $H1->decode($PkgF1, $pipeBuf, strlen($pipeBuf));
            $f1NoMemo = $PkgF1->known === '' && $PkgF1->consumed === 43;

            $queryBuf = "GET /baseline11?a=1&b=1 HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
            $stF2 = $H1->decode($PkgF1, $queryBuf, strlen($queryBuf));
            $f2NoMemo = $PkgF1->known === '' && $PkgF1->consumed === strlen($queryBuf);

            // Non-MEMOIZABLE header (Authorization) MUST skip L0 (proves header allowlist loop runs)
            $authBuf = "GET /secret HTTP/1.1\r\nHost: 127.0.0.1\r\nAuthorization: Bearer tok\r\n\r\n";
            $stFAuth = $H1->decode($PkgF1, $authBuf, strlen($authBuf));
            $fAuthNoMemo = $stFAuth === States::Complete && $PkgF1->known === '';

            // `?` only inside a memoizable header value ($query > $line) MUST still memoize
            $hdrQBuf = "GET /ua HTTP/1.1\r\nHost: 127.0.0.1\r\nUser-Agent: app?v=1\r\n\r\n";
            $stFHdrQ = $H1->decode($PkgF1, $hdrQBuf, strlen($hdrQBuf));
            $fHdrQMemo = $stFHdrQ === States::Complete && $PkgF1->known === $hdrQBuf;

            // Consecutive repeat populates L0 Template and hits L0 on 3rd decode
            $cacheBuf = "GET /pipeline HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
            $stF3 = $H1->decode($PkgF1, $cacheBuf, strlen($cacheBuf));
            $f3MemoPopulated = $PkgF1->known === $cacheBuf;
            $stF4 = $H1->decode($PkgF1, $cacheBuf, strlen($cacheBuf));
            $f4TemplateInstalled = $PkgF1->Template !== null;
            $stF5 = $H1->decode($PkgF1, $cacheBuf, strlen($cacheBuf));

            yield new Assertion(
               description: 'F: Decoder_ short-circuits pipelined, query-string, and non-memoizable requests out of L0 while memoizing header-? and consecutive bodyless requests'
            )
               ->expect([
                  'pipe_complete' => $stF1 === States::Complete,
                  'pipe_no_memo' => $f1NoMemo,
                  'query_complete' => $stF2 === States::Complete,
                  'query_no_memo' => $f2NoMemo,
                  'auth_no_memo' => $fAuthNoMemo,
                  'hdr_q_memo' => $fHdrQMemo,
                  'cache_complete' => $stF3 === States::Complete && $stF4 === States::Complete && $stF5 === States::Complete,
                  'cache_populated' => $f3MemoPopulated,
                  'template_installed' => $f4TemplateInstalled,
               ])
               ->to->be([
                  'pipe_complete' => true,
                  'pipe_no_memo' => true,
                  'query_complete' => true,
                  'query_no_memo' => true,
                  'auth_no_memo' => true,
                  'hdr_q_memo' => true,
                  'cache_complete' => true,
                  'cache_populated' => true,
                  'template_installed' => true,
               ])->assert();
         }
         finally {
            foreach ($toClose as [$Conn, $s, $c]) {
               try {
                  $Conn->close();
               }
               catch (Throwable) {}
               if (is_resource($s)) {
                  @fclose($s);
               }
               if (is_resource($c)) {
                  @fclose($c);
               }
            }
            Timer::del();
            Buffers::reset();
            $setStatic(Packages::class, 'pipelining', false);
            $setStatic(Packages::class, 'pipelineDepth', 0);
            $setStatic(Packages::class, 'pipelineOffset', 0);
            $setStatic(Decoder_Framing::class, 'readNow', 0);
            $setStatic(Connections::class, 'Supervised', $savedSupervised);
            $setStatic(Connections::class, 'Sweeper', $savedSweeper);
            $setStatic(Connections::class, 'sweep', $savedSweep);
            $setStatic(Connections::class, 'Lingering', $savedLingering);
            $setStatic(Connections::class, 'SlowLingering', $savedSlowLingering);
            $setStatic(Connections::class, 'Carrying', $savedCarrying);
            Connections::$Connections = $savedConns;
            TCP_Server_CLI::$Decoder = $savedDecoder;
            TCP_Server_CLI::$Encoder = $savedEncoder;
            TCP_Server_CLI::$context = $savedContext;
            TCP_Server_CLI::$connectionIdleTimeout = $savedIdleTimeout;
            TCP_Server_CLI::$maxPendingBytes = $savedMaxPending;
            TCP_Server_CLI::$maxWorkerPendingBytes = $savedMaxWorkerPending;
            if ($savedHandler !== null) {
               SAPI::$Handler = $savedHandler;
            }
            if ($savedRequest !== null) {
               HTTP_Server_CLI::$Request = $savedRequest;
            }
            if ($savedResponse !== null) {
               HTTP_Server_CLI::$Response = $savedResponse;
            }
            if ($savedRouter !== null) {
               HTTP_Server_CLI::$Router = $savedRouter;
            }
            Request::$allowedHosts = $savedAllowedHosts;
            Decoder_HTTP2::$streams = $savedMaxStreams;
            Decoder_HTTP2::$maxRequestWallTime = $savedRequestWall;
            Session::$maxMessageSize = $savedWsMaxMsg;
         }
      }
   )
);
