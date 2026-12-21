<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;


use function count;
use function intdiv;
use function is_int;
use function max;
use function ord;
use function pack;
use function preg_match;
use function strlen;
use function substr;
use function time;
use function unpack;
use Closure;
use WeakMap;

use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Modules\WS;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\Frame;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message\UTF8;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;


class Decoder_Framing extends Decoders
{
   // * Config
   //   Up to this many PING frames per fixed `PING_WINDOW` on a healthy
   //   (unbackpressured) connection are answered 1:1 with PONG frames
   //   (preserving Autobahn 2.10/2.11 10-PING bursts); beyond this or under
   //   outbound backpressure, PONGs coalesce to the latest PING per RFC 6455 §5.5.3.
   private const int MAX_UNCOALESCED_PINGS = 16;
   //   Fixed wall-second window and per-window ceiling for client PING frames
   //   (H-WS-7, CVE-2026-109932). A fixed 10 s window bounds PING floods even
   //   when interleaved with 0-byte data frames, while allowing receive-only
   //   keepalive WebSocket clients to live indefinitely.
   private const int PING_WINDOW = 10;
   private const int MAX_PINGS_PER_WINDOW = 20;
   //   Fixed-window ceiling for unsolicited client PONG frames when the server
   //   is not awaiting a heartbeat reply (`Session::$awaitingPong === false`,
   //   H-WS-8): preserves Autobahn 2.7-2.9 while blocking PONG floods.
   private const int MAX_UNSOLICITED_PONGS_PER_WINDOW = 20;
   //   Per-message fragment ceiling (H-WS-8): well above Autobahn 9.x (1,024
   //   fragments) while bounding 0-byte CONTINUATION fragment floods.
   private const int MAX_FRAGMENTS = 2_048;
   //   Fixed-window ceiling for 0-byte completed data messages (H-WS-8):
   //   allows legitimate empty TEXT/BINARY frames (Autobahn 1.1.1/1.2.1) while
   //   halting 10,922-frame-per-read empty-message CPU floods.
   private const int MAX_EMPTY_FRAMES_PER_WINDOW = 64;
   //   Outbound pending-buffer watermark past which excessive incoming PINGs
   //   (> MAX_UNCOALESCED_PINGS in the window) close the connection with 1008
   //   instead of growing the PONG queue.
   private const int MAX_PONG_BACKPRESSURE = 65_536;

   // * Metadata
   //   Reference alias to `TCP_Packages::$pipelineOffset`, bound once per worker
   //   so pipelined frames decode in O(n) without `substr($input, $offset)`.
   private static int $pipelineOffset = 0;
   //   Reference alias to `Session::$anyBuffered`, bound once per worker so
   //   single-frame unfragmented WS traffic pays one bool check with zero
   //   `Session::$Buffers` allocation while still honoring manual reservations.
   private static bool $anyBuffered = false;
   private static bool $bound = false;
   //   Wall second captured once on the opening frame of each transport read so
   //   non-blocking pipelined frames 1..N reuse it without calling `time()` per
   //   frame (assuming synchronous handlers complete within one read turn).
   private static int $readNow = 0;
   /** @var null|Closure(TCP_Packages, Decoder): void */
   private static null|Closure $MarkOffset = null;
   /** @var null|Closure(Session): bool */
   private static null|Closure $Retained = null;
   /**
    * Fixed-window client PING counts per Session. Allocated lazily on the
    * first PING so data-only sessions pay one null check, and released
    * automatically when a Session is collected.
    *
    * @var null|WeakMap<Session, array{window: int, count: int}>
    */
   private null|WeakMap $Pings = null;
   /**
    * Fixed-window unsolicited client PONG counts per Session (H-WS-8).
    *
    * @var null|WeakMap<Session, array{window: int, count: int}>
    */
   private null|WeakMap $Pongs = null;
   /**
    * In-progress fragment counts per Session (H-WS-8). Only touched for
    * fragmented messages (`FIN=0`); single-frame messages pay zero overhead.
    *
    * @var null|WeakMap<Session, int>
    */
   private null|WeakMap $Fragments = null;
   /**
    * Fixed-window 0-byte completed data-message counts per Session (H-WS-8).
    *
    * @var null|WeakMap<Session, array{window: int, count: int}>
    */
   private null|WeakMap $EmptyFrames = null;

   public function decode (Packages $Package, string $buffer, int $size): States
   {
      if (self::$bound === false) {
         self::bind();
      }

      /** @var TCP_Packages $Package */
      $Session = $Package->decoded;
      if ($Session instanceof Session === false) {
         return States::Rejected;
      }
      // ? A closed session (its close frame still draining) reads nothing more
      if ($Session->disconnected) {
         $Package->consumed = $size - self::$pipelineOffset;
         return States::Incomplete;
      }
      // @ Zero-copy cursor on pipelined re-entry (`$startOffset > 0`): frame 0
      //   already emptied `$Session->carry` and stamped `self::$readNow`, so
      //   frames 1..N decode straight out of `$buffer` without `substr()` or
      //   per-frame `time()` calls (H-WS-8).
      $startOffset = self::$pipelineOffset;
      if ($startOffset > 0) {
         $now = self::$readNow ?: (self::$readNow = time());
         $carryBefore = 0;
         $data = $buffer;
         $dataLength = $size;
         $offset = $startOffset;
      }
      else {
         $now = self::$readNow = time();
         // @ Prepend carried partial-frame bytes from a previous read.
         $carryBefore = strlen($Session->carry);
         $data = $carryBefore === 0 ? $buffer : "{$Session->carry}{$buffer}";
         $Session->carry = '';
         $dataLength = strlen($data);
         $offset = 0;
      }

      // @ Read the hook into a local once: passed straight as a call argument,
      //   its read crashed PHP 8.5's tracing JIT.
      $limit = $Session->frameLimit;

      // ? Single-frame non-empty FIN data fast path (common echo/API traffic):
      //   skips `$pongs` array setup, reassembly write+clear, `WeakMap` lookup,
      //   and `UTF8::validate()` framing loop (direct C PCRE `//u` check is
      //   exact for complete unfragmented UTF-8 messages).
      $Frame = Frame::decode($data, $offset, $limit);
      if (
         $Frame !== null
         && $Frame->error === 0
         && $Frame->fin
         && $Frame->masked
         && ($Frame->rsv1 | $Frame->rsv2 | $Frame->rsv3) === 0
         && ($Frame->opcode === WS::OPCODE_TEXT || $Frame->opcode === WS::OPCODE_BINARY)
         && $Session->reassemblyOpcode === 0
         && $Frame->payload !== ''
      ) {
         $payload = $Frame->payload;
         if (strlen($payload) > $Session->messageLimit) {
            return $this->fail($Package, $Session, 1009);
         }
         if ($Frame->opcode === WS::OPCODE_TEXT && preg_match('//u', $payload) !== 1) {
            return $this->fail($Package, $Session, 1007);
         }
         $Session->lastActivity = $now;
         $Session->Message = new Message($Frame->opcode, $payload);
         if (
            $Session->deadline !== 0
            || $carryBefore !== 0
            || (self::$anyBuffered && (self::$Retained)($Session)) // @phpstan-ignore callable.nonCallable (self::bind() initializes $Retained alongside $anyBuffered)
         ) {
            $Session->hold(0, 0);
         }

         $nextOffset = $offset + $Frame->consumed;
         if ($startOffset === 0 && $nextOffset < $dataLength) {
            self::mark($Package, $this);
         }
         $Package->consumed = $nextOffset - $startOffset - $carryBefore;
         return States::Complete;
      }

      // @ Control/fragment offset loop: consumes consecutive PING/PONG frames
      //   and non-FIN data fragments inside one `decode()` call so a 64 KiB
      //   burst never triggers O(n²) tail copies in `Packages::reading()`.
      /** @var list<string> $pongs */
      $pongs = [];
      $coalescedPong = null;
      $processed = false;
      $active = false;
      $first = true;

      while ($offset < $dataLength) {
         if ($first) {
            $first = false;
         }
         else {
            $Frame = Frame::decode($data, $offset, $limit);
         }

         // ? Partial frame — flush any PONGs from earlier frames in this read,
         //   then carry the remaining suffix and wait. Never refresh liveness
         //   on a split/partial PONG frame (H-WS-8): solicited PONGs refresh
         //   `$Session->lastActivity` once complete, while split unsolicited
         //   PONG drips must not defeat heartbeat or idle-timeout reaping.
         if ($Frame === null) {
            if ($active || (ord($data[$offset]) & 0x0F) !== WS::OPCODE_PONG) {
               $Session->lastActivity = $now;
            }
            foreach ($pongs as $pong) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $pong);
            }
            if ($coalescedPong !== null) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $coalescedPong);
            }

            $tail = $offset === 0 ? $data : substr($data, $offset);
            // ? Worker-wide inbound budget (the transport ledger). A carry of
            //   half a transport read or more may be that read, adopted whole.
            $carry = strlen($tail);
            if ($carry >= intdiv(TCP_Packages::READ, 2)) {
               $carry = max($carry, TCP_Packages::READ);
            }
            if ($Session->hold($carry, strlen($Session->reassembly)) === false) {
               return $this->fail($Package, $Session, 1009);
            }
            $Session->carry = $tail;
            $Package->consumed = $size - $startOffset;
            return $Session->outbox !== '' ? States::Complete : States::Incomplete;
         }

         // ? Fatal framing fault detected from the header (oversize / bad length).
         if ($Frame->error !== 0) {
            return $this->fail($Package, $Session, $Frame->error);
         }

         // ? RSV2/RSV3 must always be clear. RSV1 marks a permessage-deflate
         //   compressed message and is valid only on the first data frame when
         //   the extension was negotiated.
         if ($Frame->rsv2 !== 0 || $Frame->rsv3 !== 0) {
            return $this->fail($Package, $Session, 1002);
         }
         if (
            $Frame->rsv1 !== 0
            && (
               $Session->extensions === []
               || $Frame->opcode === WS::OPCODE_CONTINUATION
               || $Frame->opcode >= WS::OPCODE_CLOSE
            )
         ) {
            return $this->fail($Package, $Session, 1002);
         }

         // ? Client-to-server frames MUST be masked (§5.1).
         if ($Frame->masked === false) {
            return $this->fail($Package, $Session, 1002);
         }

         $opcode = $Frame->opcode;

         // # Control frames (close / ping / pong): <=125 bytes, never fragmented.
         if ($opcode >= WS::OPCODE_CLOSE) {
            if (
               $opcode !== WS::OPCODE_CLOSE
               && $opcode !== WS::OPCODE_PING
               && $opcode !== WS::OPCODE_PONG
            ) {
               return $this->fail($Package, $Session, 1002);
            }
            if ($Frame->length > 125 || $Frame->fin === false) {
               return $this->fail($Package, $Session, 1002);
            }

            if ($opcode === WS::OPCODE_PING) {
               $this->Pings ??= new WeakMap;
               $entry = $this->Pings[$Session] ?? null;
               if ($entry === null || ($now - $entry['window']) >= self::PING_WINDOW) {
                  $entry = ['window' => $now, 'count' => 1];
               }
               else {
                  $entry['count']++;
               }
               $this->Pings[$Session] = $entry;
               $count = $entry['count'];

               // ? Reject sustained PING floods and backpressured PONG buildup
               //   with Close 1008 without emitting queued PONGs. Single
               //   keepalive PINGs during normal >64 KiB server output coalesce
               //   instead of terminating the session.
               if (
                  $count > self::MAX_PINGS_PER_WINDOW
                  || ($count > self::MAX_UNCOALESCED_PINGS && strlen($Package->pendingBuffer) >= self::MAX_PONG_BACKPRESSURE)
               ) {
                  return $this->fail($Package, $Session, 1008);
               }

               // @ Coalesce under outbound backpressure or past the 1:1 burst
               //   threshold (RFC 6455 §5.5.3); otherwise keep 1:1 order.
               if (
                  $Package->pendingBuffer !== ''
                  || $count > self::MAX_UNCOALESCED_PINGS
                  || count($pongs) >= self::MAX_UNCOALESCED_PINGS
               ) {
                  $pongs = [];
                  $coalescedPong = $Frame->payload;
               }
               else {
                  if ($coalescedPong !== null) {
                     $pongs[] = $coalescedPong;
                     $coalescedPong = null;
                  }
                  $pongs[] = $Frame->payload;
               }

               $Session->hold(0, strlen($Session->reassembly));
               $offset += $Frame->consumed;
               $processed = true;
               $active = true;
               continue;
            }

            if ($opcode === WS::OPCODE_PONG) {
               if ($Session->awaitingPong) {
                  $Session->awaitingPong = false;
                  $active = true;
               }
               else {
                  // ? Unsolicited PONG (H-WS-8): bound per fixed 10 s window
                  //   and do NOT refresh `$Session->lastActivity` indefinitely.
                  $this->Pongs ??= new WeakMap;
                  $entry = $this->Pongs[$Session] ?? null;
                  if ($entry === null || ($now - $entry['window']) >= self::PING_WINDOW) {
                     $entry = ['window' => $now, 'count' => 1];
                  }
                  else {
                     $entry['count']++;
                  }
                  $this->Pongs[$Session] = $entry;
                  if ($entry['count'] > self::MAX_UNSOLICITED_PONGS_PER_WINDOW) {
                     return $this->fail($Package, $Session, 1008);
                  }
               }

               $Session->hold(0, strlen($Session->reassembly));
               $offset += $Frame->consumed;
               $processed = true;
               continue;
            }

            // @ CLOSE frame: flush any preceding PONGs, then handle close echo.
            $Session->lastActivity = $now;
            foreach ($pongs as $pong) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $pong);
            }
            if ($coalescedPong !== null) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $coalescedPong);
            }

            $fault = $this->handle($Package, $Session, $Frame);
            if ($fault !== 0) {
               return $this->fail($Package, $Session, $fault);
            }

            // @ Only the unfinished message (if any) stays held: a finished
            //   control frame outside one ends the deadline.
            $Session->hold(0, strlen($Session->reassembly));

            $Package->consumed = ($offset + $Frame->consumed) - $startOffset - $carryBefore;
            return States::Complete;
         }

         // ? Flush earlier PONGs from this read BEFORE a FIN data frame
         //   populates `$Session->Message`: `Encoder_::encode()` drains
         //   `outbox` and returns early, so sharing a single Complete return
         //   would strand `$Session->Message` (and RFC 6455 §5.4 allows
         //   interleaved PINGs inside fragmented messages). Stopping at
         //   `$offset` lets `Packages::reading()` write the PONG(s) first and
         //   re-enter `decode()` at this FIN frame on the next pipeline step.
         if ($Frame->fin && ($pongs !== [] || $coalescedPong !== null)) {
            if ($active) {
               $Session->lastActivity = $now;
            }
            foreach ($pongs as $pong) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $pong);
            }
            if ($coalescedPong !== null) {
               $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $coalescedPong);
            }

            if ($startOffset === 0 && $offset < $dataLength) {
               self::mark($Package, $this);
            }
            $Package->consumed = $offset - $startOffset - $carryBefore;
            return States::Complete;
         }

         // # Data frames (continuation / text / binary).
         $active = true;

         if ($opcode === WS::OPCODE_CONTINUATION) {
            // ? Continuation without an in-progress message.
            if ($Session->reassemblyOpcode === 0) {
               return $this->fail($Package, $Session, 1002);
            }
            // ? Per-message fragment count cap (H-WS-8).
            $this->Fragments ??= new WeakMap;
            $fragments = ($this->Fragments[$Session] ?? 1) + 1;
            if ($fragments > self::MAX_FRAGMENTS) {
               return $this->fail($Package, $Session, 1008);
            }
            $this->Fragments[$Session] = $fragments;
            // ? Cumulative message-size cap, then the worker budget for a
            //   fragment that stays held — both BEFORE materializing it.
            $length = strlen($Session->reassembly) + strlen($Frame->payload);
            if ($length > $Session->messageLimit) {
               return $this->fail($Package, $Session, 1009);
            }
            if ($Frame->fin === false && $Session->hold(0, $length) === false) {
               return $this->fail($Package, $Session, 1009);
            }
            $Session->reassembly .= $Frame->payload;
         }
         else if ($opcode === WS::OPCODE_TEXT || $opcode === WS::OPCODE_BINARY) {
            // ? New data frame while a fragmented message is still open.
            if ($Session->reassemblyOpcode !== 0) {
               return $this->fail($Package, $Session, 1002);
            }
            if ($Frame->fin === false && $Frame->payload !== '' && $Session->hold(0, strlen($Frame->payload)) === false) {
               return $this->fail($Package, $Session, 1009);
            }
            $Session->reassemblyOpcode = $opcode;
            $Session->reassemblyCompressed = $Frame->rsv1 !== 0;
            $Session->reassembly = $Frame->payload;
            $Session->utf8Pending = '';
            if ($Frame->fin === false) {
               if ($Frame->payload === '') {
                  // @ 0-byte opening fragment still opens reassembly and must
                  //   arm `maxMessageWallTime` now that `reassemblyOpcode !== 0`.
                  $Session->hold(0, 0);
               }
               $this->Fragments ??= new WeakMap;
               $this->Fragments[$Session] = 1;
            }
         }
         else {
            // ? Reserved data opcode (0x3..0x7).
            return $this->fail($Package, $Session, 1002);
         }

         // ? Cumulative message-size cap.
         if (strlen($Session->reassembly) > $Session->messageLimit) {
            return $this->fail($Package, $Session, 1009);
         }

         // ? Incremental UTF-8 validation (fail-fast) for non-compressed text:
         //   validate THIS fragment's bytes as they arrive, so an invalid sequence
         //   closes 1007 mid-stream — not only after the final fragment (§8.1,
         //   Autobahn 6.4.*). Compressed text is validated post-inflate at FIN.
         if (
            $Session->reassemblyOpcode === WS::OPCODE_TEXT
            && $Session->reassemblyCompressed === false
         ) {
            $pending = UTF8::validate($Session->utf8Pending, $Frame->payload);
            if ($pending === null) {
               return $this->fail($Package, $Session, 1007);
            }
            $Session->utf8Pending = $pending;
         }

         // ? Non-final fragment: keep advancing inside this read without
         //   returning to `Packages::reading()`'s `substr()` loop.
         if ($Frame->fin === false) {
            $offset += $Frame->consumed;
            $processed = true;
            continue;
         }

         // ? Final fragment — surface the complete message to the encoder.
         if ($this->Fragments !== null && isSet($this->Fragments[$Session])) {
            unset($this->Fragments[$Session]);
         }
         $messageOpcode = $Session->reassemblyOpcode;

         if ($Session->reassemblyCompressed) {
            $payload = $Session->inflate($Session->reassembly);
            // ? Invalid compressed data (RFC 7692 §7.2).
            if ($payload === false) {
               return $this->fail($Package, $Session, 1007);
            }
            // ? Incremental inflater refused the expansion before retention.
            if (is_int($payload)) {
               $Session->reassembly = '';
               $Session->reassemblyOpcode = 0;
               $Session->reassemblyCompressed = false;
               $Session->utf8Pending = '';

               return $this->fail($Package, $Session, $payload);
            }
            // ? Defense in depth around the bounded inflater contract.
            if (strlen($payload) > $Session->messageLimit) {
               $Session->reassembly = '';
               $Session->reassemblyOpcode = 0;
               $Session->reassemblyCompressed = false;
               $Session->utf8Pending = '';

               return $this->fail($Package, $Session, 1009);
            }
            // ? Compressed text is validated here, on the inflated plaintext —
            //   it is only available after inflation at message end (§8.1).
            if ($messageOpcode === WS::OPCODE_TEXT && preg_match('//u', $payload) !== 1) {
               return $this->fail($Package, $Session, 1007);
            }
         }
         else {
            $payload = $Session->reassembly;
            // ? Non-compressed text was validated incrementally per fragment;
            //   a leftover partial sequence means the message ended mid-character
            //   (§8.1).
            if ($messageOpcode === WS::OPCODE_TEXT && $Session->utf8Pending !== '') {
               return $this->fail($Package, $Session, 1007);
            }
         }

         // ? Bound 0-byte completed data-frame floods (H-WS-8): zero cost on
         //   non-empty messages while closing 10,922-frame empty floods at 65.
         if ($payload === '') {
            $this->EmptyFrames ??= new WeakMap;
            $entry = $this->EmptyFrames[$Session] ?? null;
            if ($entry === null || ($now - $entry['window']) >= self::PING_WINDOW) {
               $entry = ['window' => $now, 'count' => 1];
            }
            else {
               $entry['count']++;
            }
            $this->EmptyFrames[$Session] = $entry;
            if ($entry['count'] > self::MAX_EMPTY_FRAMES_PER_WINDOW) {
               $Session->reassembly = '';
               $Session->reassemblyOpcode = 0;
               $Session->reassemblyCompressed = false;
               $Session->utf8Pending = '';

               return $this->fail($Package, $Session, 1008);
            }
         }

         $Session->lastActivity = $now;
         $Session->Message = new Message($messageOpcode, $payload);
         $Session->reassembly = '';
         $Session->reassemblyOpcode = 0;
         $Session->reassemblyCompressed = false;
         // @ Nothing stays held: return the reservation, end the deadline
         //   (a whole single-frame message holds nothing — no call, no lazy Buffers alloc).
         if (
            $Session->deadline !== 0
            || $carryBefore !== 0
            || (self::$anyBuffered && (self::$Retained)($Session)) // @phpstan-ignore callable.nonCallable (self::bind() initializes $Retained alongside $anyBuffered)
         ) {
            $Session->hold(0, 0);
         }

         // :
         $nextOffset = $offset + $Frame->consumed;
         if ($startOffset === 0 && $nextOffset < $dataLength) {
            self::mark($Package, $this);
         }
         $Package->consumed = $nextOffset - $startOffset - $carryBefore;
         return States::Complete;
      }

      if ($active) {
         $Session->lastActivity = $now;
      }
      foreach ($pongs as $pong) {
         $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $pong);
      }
      if ($coalescedPong !== null) {
         $Session->outbox .= Frame::encode(WS::OPCODE_PONG, $coalescedPong);
      }

      // :
      $Package->consumed = $offset - $startOffset - $carryBefore;
      return $processed ? States::Complete : States::Incomplete;
   }

   /** Alias `TCP_Packages::$pipelineOffset` and `Session::$anyBuffered` once per worker process. */
   private static function bind (): void
   {
      self::$bound = true;
      $Ref = Closure::bind(
         static function & (): int {
            return TCP_Packages::$pipelineOffset;
         },
         null,
         TCP_Packages::class
      );
      self::$pipelineOffset = &$Ref();
      $BufferedRef = Closure::bind(
         static function & (): bool {
            return Session::$anyBuffered;
         },
         null,
         Session::class
      );
      self::$anyBuffered = &$BufferedRef();
      self::$Retained = Closure::bind(
         static fn (Session $Session): bool => $Session->buffered && $Session->Buffers->retained !== 0,
         null,
         Session::class
      );
   }

   /** Opt this Package into zero-copy offset re-entry for the current read. */
   private static function mark (TCP_Packages $Package, Decoder $Decoder): void
   {
      self::$MarkOffset ??= Closure::bind(
         static function (TCP_Packages $Package, Decoder $Decoder): void {
            if (
               TCP_Packages::$readingDepth > 0
               && (TCP_Packages::$OffsetOwner === null || TCP_Packages::$OffsetOwner === $Package)
            ) {
               TCP_Packages::$OffsetOwner = $Package;
               TCP_Packages::$OffsetTarget = $Decoder;
               if (TCP_Packages::$OffsetDecoders !== null && isSet(TCP_Packages::$OffsetDecoders[$Package])) {
                  unset(TCP_Packages::$OffsetDecoders[$Package]);
                  if (count(TCP_Packages::$OffsetDecoders) === 0) {
                     TCP_Packages::$OffsetDecoders = null;
                  }
               }
            }
            else {
               $Package->OffsetDecoder = $Decoder;
            }
         },
         null,
         TCP_Packages::class
      );
      (self::$MarkOffset)($Package, $Decoder);
   }

   /**
    * Handle a CLOSE control frame (RFC 6455 §5.5.1): validate close code and
    * UTF-8 reason, echo the close code, and mark the connection for teardown.
    *
    * @return int `0` on success, or a close code to fail the connection with.
    */
   private function handle (TCP_Packages $Package, Session $Session, Frame $Frame): int
   {
      $length = strlen($Frame->payload);
      // ? A 1-byte close payload is illegal (§5.5.1).
      if ($length === 1) {
         return 1002;
      }

      $code = 1000;
      if ($length >= 2) {
         $unpacked = unpack('n', substr($Frame->payload, 0, 2));
         $code = $unpacked !== false
            ? (int) $unpacked[1]
            : 1000;
         // ? Reserved / illegal close codes (§7.4.1).
         $valid = ($code >= 1000 && $code <= 1003)
            || ($code >= 1007 && $code <= 1011)
            || ($code >= 3000 && $code <= 4999);
         if ($valid === false) {
            return 1002;
         }
         // ? Close reason MUST be valid UTF-8 (§8.1).
         if (preg_match('//u', substr($Frame->payload, 2)) !== 1) {
            return 1007;
         }
      }

      // @ Echo the close code (§5.5.1) then close after writing it.
      $Session->outbox .= Frame::encode(WS::OPCODE_CLOSE, pack('n', $code));
      $Package->closeAfterWrite = true;
      $Session->disconnect();

      // :
      return 0;
   }

   /**
    * Queue a close frame for a protocol fault and tear the connection down.
    */
   private function fail (TCP_Packages $Package, Session $Session, int $code): States
   {
      if ($this->Fragments !== null && isSet($this->Fragments[$Session])) {
         unset($this->Fragments[$Session]);
      }
      $Session->outbox .= Frame::encode(WS::OPCODE_CLOSE, pack('n', $code));
      $Package->closeAfterWrite = true;
      $Session->disconnect();

      // : Complete so the encoder flushes the close; nothing is consumed: the
      //   transport ends the read on `closeAfterWrite` — after writing the
      //   Close, also for a frame decoded behind others of the same read.
      $Package->consumed = 0;
      return States::Complete;
   }
}
