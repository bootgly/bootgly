<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Session;


use function strlen;
use function substr;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP;


/**
 * One HTTP/2 stream (RFC 9113 §5) on a client `Session` connection.
 *
 * Assembles the response head, body (or streamed chunk queue) and trailers,
 * carries both flow-control windows and tracks the outbound request tail by
 * byte offset across drain passes so small WINDOW_UPDATE credits stay O(N).
 */
final class Stream
{
   use Redactable;


   // * Data
   // # Response head
   /** `:status` code of the final (non-interim) response head. */
   public int $code = 0;
   /** Synthesized `name: value\r\n` lines from the non-pseudo response fields. */
   #[Secret]
   public string $head = '';
   // # Response body
   /** DATA payloads accumulate here until END_STREAM (buffered mode). */
   public string $body = '';
   /** @var array<int,string> Inbound DATA slices awaiting `$Sink` consumption (streaming mode). */
   public array $chunks = [];
   /** @var array<string,string|array<int,string>> Validated response trailer fields. */
   #[Secret(HTTP::SECRET_HEADERS, suffixes: ['-bin'])]
   public array $trailers = [];
   // # Streaming & accounting state (driven by `Session`)
   /** Total decoded DATA octets received on this stream. */
   public int $received = 0;
   /** Accumulated raw HTTP/2 frame wire octets (frame headers, HEADERS/CONTINUATION padding/priority/fragments + HPACK expansion, and DATA payload/padding) when `Session::$wireLimit > 0`. */
   public int $wireBytes = 0;
   /** Interim (1xx) HEADERS blocks received on this stream. */
   public int $interims = 0;
   /** Consecutive non-END_STREAM empty/padding-only DATA frames received on this stream. */
   public int $emptyData = 0;
   /** Accounted head bytes (all 1xx heads + final head + trailers) for `Session::$limit`. */
   public int $headBytes = 0;
   /** Undelivered DATA bytes currently queued in `$chunks` (streaming mode). */
   public int $undelivered = 0;
   /** Whether inbound DATA streams to `$chunks` and replenishes on consumption. */
   public bool $streaming = false;
   /** Whether peer progress (`HEADERS`/`DATA`) is reported for idle-timeout refresh. */
   public bool $tracked = false;
   /** Whether inbound DATA is being discarded (followed 3xx / retryOn) and bounded by total received bytes. */
   public bool $discarding = false;
   /** Whether this stream framed outbound DATA since the last transport write drain. */
   public bool $uploading = false;
   /** Whether the local request body has ended (all DATA queued; END_STREAM may follow). */
   public bool $sourceEnded = true;
   /** Whether a completed `2xx` response (`END_STREAM`) immediately aborts any active upload with `RST_STREAM(NO_ERROR)`. */
   public bool $abortEarly = false;

   // * Metadata
   public readonly int $id;
   // # Flow control
   /** Outbound (send) window — spent by request DATA, raised by peer credit. */
   public int $window;
   /** Inbound (receive) window we granted the peer (RFC 9113 §6.9). */
   public int $supply;
   /** Inbound octets pending replenishment (since the last stream WINDOW_UPDATE). */
   public int $pending = 0;
   /** Outbound request DATA backing buffer (drained by `$offset`, compacted lazily). */
   private string $queued = '';
   /** Byte offset already framed from `$queued`. */
   private int $offset = 0;
   /**
    * Outbound request DATA blocked by an exhausted window, awaiting credit.
    * Reading returns the unsent tail; writing replaces the queue at offset 0.
    */
   public string $backlog {
      get => $this->offset === 0 ? $this->queued : substr($this->queued, $this->offset);
      set (string $value) {
         $this->queued = $value;
         $this->offset = 0;
         $this->remaining = strlen($value);
      }
   }
   /** Unsent bytes remaining in the outbound request tail. */
   public private(set) int $remaining = 0;
   // # State
   /** Declared `content-length` (`null` = absent). */
   public null|int $length = null;
   /** HEAD request — a content-length mismatch is not an error (RFC 9113 §8.1.1). */
   public bool $headless = false;
   /** Final (non-interim) response head received. */
   public bool $headed = false;
   /** Remote side closed (END_STREAM received). */
   public bool $ended = false;


   public function __construct (int $id, int $window, int $supply)
   {
      // * Metadata
      $this->id = $id;
      $this->window = $window;
      $this->supply = $supply;
   }

   /**
    * Append outbound request body bytes to the tail queue without discarding the offset.
    *
    * @param string $bytes
    *
    * @return void
    */
   public function queue (string $bytes): void
   {
      if ($bytes === '') {
         return;
      }

      if ($this->remaining === 0) {
         $this->queued = $bytes;
         $this->offset = 0;
         $this->remaining = strlen($bytes);
         return;
      }

      $this->queued .= $bytes;
      $this->remaining += strlen($bytes);
   }

   /**
    * Read up to `$size` bytes from the current offset and advance, compacting
    * at most once per half-buffer (>= 64 KiB) to keep small-credit drains O(N).
    *
    * @param int<1,max> $size
    *
    * @return string
    */
   public function slice (int $size): string
   {
      $length = strlen($this->queued);
      $payload = ($this->offset === 0 && $size >= $length)
         ? $this->queued
         : substr($this->queued, $this->offset, $size);

      $taken = strlen($payload);
      $this->offset += $taken;
      $this->remaining -= $taken;

      if ($this->remaining <= 0) {
         $this->queued = '';
         $this->offset = 0;
         $this->remaining = 0;
      }
      else if ($this->offset >= 65536 && $this->offset * 2 >= $length) {
         $this->queued = substr($this->queued, $this->offset);
         $this->offset = 0;
      }

      // :
      return $payload;
   }

   /**
    * Discard any unsent outbound request tail immediately.
    *
    * @return void
    */
   public function clear (): void
   {
      $this->queued = '';
      $this->offset = 0;
      $this->remaining = 0;
   }
}
