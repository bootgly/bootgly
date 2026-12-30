<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;


use const PHP_INT_MAX;
use function fclose;
use function is_resource;
use function is_string;
use function strlen;
use Throwable;

use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Lifetime;
use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;


/**
 * One HTTP/2 stream (RFC 9113 §5) on a `Decoder_HTTP2` connection.
 *
 * Holds the decoded request head (pseudo-header targets + regular fields)
 * and accumulates the request body until END_STREAM, when the stream is
 * dispatched as a Bootgly Request.
 *
 * Built once per request, so every property that can take a default declares
 * it: a typed property that starts uninitialized sends the write that
 * initializes it through PHP's generic property handler, while one that
 * starts at its default takes the typed-property fast path from its first
 * write. Only the object slots and the readonly `$id` start uninitialized.
 */
final class Stream implements Lifetime
{
   // * Data
   // # Request head (from the HEADERS block pseudo-headers)
   public string $method = '';
   public string $target = '';
   public string $scheme = '';
   public string $authority = '';
   /** @var array<string, string|array<int, string>> lowercased regular fields */
   public array $fields = [];
   // # Request body (DATA frames accumulate here until END_STREAM)
   public string $body = '';
   public Bodies $Bodies;
   // @ Parser of a `multipart/form-data` body: it takes `$body` a batch at a
   //   time, and writes the files to disk.
   public null|Decoder_Downloading $Downloading = null;
   // @ Octets of a form received, those `$Downloading` already took included
   //   (the `$body` of any other request holds all of its own).
   public int $received = 0;
   // @ Pull-based request body reader attached on opt-in streamed HTTP/2 routes
   public null|Reader $Reader = null;
   // @ Pre-encoded HPACK trailer block to emit with END_STREAM once parked
   //   outbound backlog drains cleanly (`Response\Writer::close($trailers)`)
   public null|string $trailers = null;
   // @ Monotonic NS idle deadline for an opt-in streamed request body (requires
   //   >= 16 KiB real DATA progress to refresh by default; 0 when unused or paused on 0 supply)
   public int $idleDeadline = 0;
   // @ Optional per-stream wall-time override in seconds (`null` = server default, `0` = disabled);
   //   get-only virtual hook reading `$Reader` (canonical setter: `Body::tune()` / `Reader::tune()`),
   //   preserving Stream's exact 29 backed instance slots (+0 B/stream on ordinary HTTP).
   public null|int $wallTimeout {
      get => $this->Reader?->wallTimeout;
   }
   // @ Optional per-stream idle-time override in seconds (`null` = server default, `0` = disabled)
   public null|int $idleTimeout {
      get => $this->Reader?->idleTimeout;
   }
   // @ Optional per-stream idle progress quantum in bytes (`null` = default 16 KiB)
   public null|int $idleQuantum {
      get => $this->Reader !== null && $this->Reader->idleQuantum !== Reader::IDLE_QUANTUM
         ? $this->Reader->idleQuantum
         : null;
   }

   // * Metadata
   public readonly int $id;
   // @ Price of the persistent decoded request head, admitted by the decoder
   //   on `$Buffers` before the stream adopts the head. It stays part of
   //   that one token until close(): every resize of the token states it
   //   through measure() (head + outbound tail).
   public int $head = 0;
   // @ Absolute monotonic deadline for receiving END_STREAM. Zero means the
   //   remote side already ended while the opening HEADERS was resolved.
   public int $deadline = 0;
   // # Flow control
   // @ Outbound (send) window — decremented by DATA we send, raised by
   //   WINDOW_UPDATE / SETTINGS_INITIAL_WINDOW_SIZE deltas from the peer.
   public int $window = 0;
   // @ Inbound (receive) window we granted the peer — decremented by every
   //   DATA payload, credited back by the WINDOW_UPDATEs we emit; a peer
   //   driving it negative gets RST_STREAM(FLOW_CONTROL_ERROR).
   public int $supply = 0;
   // @ Inbound octets pending replenishment (since the last stream WINDOW_UPDATE).
   public int $pending = 0;
   // @ Outbound DATA blocked by an exhausted window, waiting for credit.
   public string $backlog = '';
   // @ Worker-wide reservation for this stream: its decoded head (`$head`)
   //   plus its in-memory outbound tail — one token, sized by measure().
   public Buffers $Buffers;
   // @ Flow-control progress clock: stamped when backlog bytes are actually
   //   CONSUMED by drain() and when a write first parks bytes into an empty
   //   backlog. A non-empty backlog whose clock stops advancing is a real
   //   stall — net-size sampling alone cannot tell progress from
   //   replenishment (SSE stall deadline reads this).
   public int $drained = 0;
   /** @var array<int, array<string, mixed>> Outbound file/pad segments. */
   public array $chunks = [];
   // @ Current outbound file/pad segment index.
   public int $chunk = 0;
   // # State
   // @ Declared `content-length` (mismatch at END_STREAM is a stream error)
   public null|int $length = null;
   // @ Remote side closed (END_STREAM received)
   public bool $ended = false;
   // @ Local side responded (response frames fully emitted or head committed)
   public bool $responded = false;
   // @ Long-lived local stream (e.g. SSE / streamed response) — `drain()`/`pump()`
   //   never emit END_STREAM nor release the stream while set
   public bool $sustained = false;
   /**
    * Whether close() ran. It turns true once, before close() calls
    * `Ownership::close()`, and never back: a stream nobody attached to gets
    * no `Ownership` tombstone, and a late attach reads this flag instead.
    */
   public private(set) bool $closed = false;
   // @ Teardown owner of a sustained stream (e.g. the SSE resource) —
   //   notified exactly once by close(), on every release path (RST_STREAM,
   //   GOAWAY, connection teardown, graceful end)
   public null|Disconnecting $Owner = null;


   public function __construct (
      int $id,
      int $window,
      int $supply,
      Bodies $Bodies,
      int $deadline = 0
   )
   {
      // * Data
      // ! Every other property starts at its declared default
      $this->Bodies = $Bodies;

      // * Metadata
      $this->id = $id;
      if ($deadline !== 0) {
         $this->deadline = $deadline;
      }
      $this->window = $window;
      $this->supply = $supply;
      // ! The share passed explicitly: the enum default would be evaluated
      //   again on every construction
      $this->Buffers = new Buffers(Shares::Transport);
   }

   public function close (): void
   {
      if ($this->closed) {
         return;
      }

      // ! Commit before callbacks: re-entrant close is a no-op and owners
      //   attached from a teardown callback observe closure immediately.
      //   Also before Ownership::close(), which reads it (Lifetime): a
      //   stream nobody attached to gets no tombstone only because the flag
      //   already says it closed — a late attach reads it instead. Set
      //   after, every stream would write the tombstone again.
      $this->closed = true;

      // ! Capture and clear the primary owner before invoking registry
      //   callbacks. Re-entrant close cannot consume or replace this owner.
      $Owner = $this->Owner;
      if ($Owner !== null) {
         $this->Owner = null;
      }
      if ($this->trailers !== null) {
         $this->trailers = null;
      }
      if ($this->idleDeadline !== 0) {
         $this->idleDeadline = 0;
      }
      if ($this->Bodies->latchedPeak !== 0) {
         $this->Bodies->drop($this->id);
      }

      // @ Close any attached streamed request body reader before ownership
      //   cancellation so queued body bytes are released back to `$Bodies`
      //   and an abrupt teardown before completion (including full-duplex
      //   peer TCP drops where `$this->sustained` is still true) records a
      //   concrete disconnect failure.
      $Reader = $this->Reader;
      if ($Reader !== null) {
         $this->Reader = null;
         if (
            $Reader->ended === false
            && $Reader->Failure === null
            && ($this->responded === false || $this->sustained)
         ) {
            $Reader->fail(Causes::Disconnected, 'HTTP/2 stream closed before request body completed.');
         }
         $Reader->close();
      }

      // @ Additional stream-scoped work observes closure before any primary
      //   owner callback can re-enter and attach more work.
      Ownership::close($this);

      // @ Drop the request-head owners. Clearing matters when a
      //   sustained-stream resource still references this object after
      //   decoder removal; their budget is returned with the tail below.
      $this->method = '';
      $this->target = '';
      $this->scheme = '';
      $this->authority = '';
      $this->fields = [];
      if ($this->deadline !== 0) {
         $this->deadline = 0;
      }

      // @ Body accounting is stream-owned and idempotent: every normal,
      //   reset, denial, GOAWAY, and transport teardown already converges
      //   here before removing the stream from its decoder.
      if ($this->body !== '') {
         $this->Bodies->release(strlen($this->body));
         $this->body = '';
      }
      // ? An upload cut short: its temporary files go with it
      if ($this->Downloading !== null) {
         $Downloading = $this->Downloading;
         $this->Downloading = null;
         $this->Bodies->count(-$Downloading->Bodies->retained);
         $Downloading->disconnect();
      }

      if ($this->chunks !== []) {
         foreach ($this->chunks as $chunk) {
            $Handler = $chunk['handler'] ?? null;
            if (is_resource($Handler)) {
               @fclose($Handler);
            }
         }
         $this->chunks = [];
      }
      if ($this->chunk !== 0) {
         $this->chunk = 0;
      }
      if ($this->backlog !== '') {
         $this->backlog = '';
      }
      // @ One release returns head and tail together, after every owner of
      //   either is gone. `head` is zeroed first: a resize after close (an
      //   SSE write, a drain reconcile) measures 0 and can never re-charge
      //   the head of a closed stream.
      if ($this->head !== 0) {
         $this->head = 0;
      }
      $this->Buffers->release();

      // # Notify the owning unit exactly once (disconnect() is idempotent)
      if ($Owner !== null) {
         try {
            $Owner->disconnect();
         }
         catch (Throwable) {
            // One owner cannot suppress the remaining stream teardown.
         }
      }

   }

   /**
    * Measure what the stream's one token (`$Buffers`) holds: the admitted
    * request-head price (`$head`) plus the persistent in-memory outbound
    * tail, each held string at its allocator footprint (`Buffers::weigh()`).
    *
    * File ranges remain disk-backed and are intentionally excluded. Only
    * unread raw backlog and in-memory pad segments are charged. A total past
    * `PHP_INT_MAX` saturates there, so it never fits a budget.
    */
   public function measure (): int
   {
      $bytes = Buffers::weigh(strlen($this->backlog));
      if ($this->trailers !== null) {
         $trailerBytes = Buffers::weigh(strlen($this->trailers));
         $bytes = $trailerBytes > PHP_INT_MAX - $bytes
            ? PHP_INT_MAX
            : $bytes + $trailerBytes;
      }

      foreach ($this->chunks as $index => $segment) {
         if ($index < $this->chunk || ! is_string($segment['data'] ?? null)) {
            continue;
         }

         // ! `position` is a send cursor, not a memory cursor: substr() used
         //   by drain() does not compact this source string. Charge the whole
         //   allocation until drain() clears `data` on complete consumption.
         $bytes += Buffers::weigh(strlen($segment['data']));
      }

      // ? Head + tail past what an int holds: saturate
      if ($bytes > PHP_INT_MAX - $this->head) {
         return PHP_INT_MAX;
      }

      return $this->head + $bytes;
   }
}
