<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP\Client;


use const PHP_INT_MAX;
use function ctype_digit;
use function ltrim;
use function str_contains;
use function str_starts_with;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function substr;
use InvalidArgumentException;
use OverflowException;

use Bootgly\WPI\Modules\HTTP\Client\SSE\Event;


/**
 * Incremental Server-Sent Events decoder (WHATWG HTML — `text/event-stream`).
 *
 * The client-side counterpart of `Bootgly\WPI\Modules\HTTP\Server\SSE`: accepts
 * arbitrary chunk boundaries (including 1-byte splits across the UTF-8 BOM,
 * CRLF endings, field names and values), ignores comment lines, enforces
 * WHATWG `id`/`retry`/`event`/`data` semantics, and bounds single-event memory
 * via `$maxEventBytes`.
 */
final class SSE
{
   public const string TYPE = 'text/event-stream';
   /** UTF-8 Byte Order Mark stripped once at the beginning of a stream. */
   private const string BOM = "\xEF\xBB\xBF";

   // * Config
   /**
    * Maximum buffered bytes for one in-progress line or event (`0` = unbounded).
    * Comments do not count toward this cap so long-lived keepalive streams never trip it.
    */
   public int $maxEventBytes;

   // * Metadata
   /** Last event ID committed at an event boundary (for `Last-Event-ID` resume). */
   public private(set) string $lastEventId = '';
   /** Latest valid reconnection delay in milliseconds announced via `retry:`. */
   public private(set) null|int $retry = null;
   /** Whether the stream start has not yet resolved the optional leading UTF-8 BOM. */
   private bool $bomPending = true;
   /** Leading bytes buffered while probing for a split UTF-8 BOM (at most 2 bytes). */
   private string $bomBuffer = '';
   /** Whether a trailing CR from the previous chunk should absorb a leading LF in the next. */
   private bool $skipLF = false;
   /** Incomplete line carry across chunks. */
   private string $lineBuffer = '';
   /** Accumulated `data:` lines (each suffixed with LF) for the current event. */
   private string $dataBuffer = '';
   /** Current event's `event:` field buffer. */
   private string $eventType = '';
   /** Pending `id:` value committed to `$lastEventId` on the next blank line. */
   private string $lastEventIdBuffer = '';
   /** Valid `retry:` value observed during the current event block, if any. */
   private null|int $eventRetry = null;
   /** Whether an `id:` line updated `$lastEventIdBuffer` during the current event block. */
   private bool $idChanged = false;


   /**
    * @param int $maxEventBytes Maximum buffered bytes for a single line or event (`0` = unbounded).
    *
    * @throws InvalidArgumentException When `$maxEventBytes` is negative.
    */
   public function __construct (int $maxEventBytes = 1_048_576)
   {
      if ($maxEventBytes < 0) {
         throw new InvalidArgumentException('Invalid SSE $maxEventBytes: expected a non-negative integer.');
      }

      // * Config
      $this->maxEventBytes = $maxEventBytes;
   }

   /**
    * Feed the next decoded HTTP body chunk and return every dispatched Event.
    *
    * @param string $chunk Arbitrary byte slice from a `text/event-stream` response.
    *
    * @return array<int,Event> Dispatched events in wire order.
    * @throws OverflowException When an incomplete line or single event exceeds `$maxEventBytes`.
    */
   public function feed (string $chunk): array
   {
      if ($chunk === '') {
         return [];
      }

      // @ Resolve one optional leading UTF-8 BOM across arbitrary chunk splits
      if ($this->bomPending) {
         $probe = "{$this->bomBuffer}{$chunk}";
         $probeLen = strlen($probe);

         if ($probeLen < 3) {
            if (str_starts_with(self::BOM, $probe)) {
               $this->bomBuffer = $probe;

               return [];
            }

            $this->bomPending = false;
            $this->bomBuffer = '';
            $chunk = $probe;
         }
         else {
            $this->bomPending = false;
            $this->bomBuffer = '';
            $chunk = str_starts_with($probe, self::BOM) ? substr($probe, 3) : $probe;

            if ($chunk === '') {
               return [];
            }
         }
      }

      $offset = 0;
      $length = strlen($chunk);

      // @ Absorb the LF half of a CRLF split across chunk boundaries
      if ($this->skipLF) {
         $this->skipLF = false;
         if ($chunk[0] === "\n") {
            $offset = 1;
            if ($offset >= $length) {
               return [];
            }
         }
      }

      $Events = [];

      // @@ Split lines on CR, LF or CRLF
      while ($offset < $length) {
         // @ Fast-path consecutive blank lines when no line or event state is pending
         if (
            $this->lineBuffer === ''
            && $this->dataBuffer === ''
            && $this->idChanged === false
            && $this->eventType === ''
            && $this->eventRetry === null
         ) {
            $blank = strspn($chunk, "\r\n", $offset);
            if ($blank > 0) {
               $offset += $blank;
               if ($offset >= $length) {
                  $this->skipLF = $chunk[$length - 1] === "\r";
                  break;
               }
            }
         }

         $span = strcspn($chunk, "\r\n", $offset);

         // ?: No line ending in the remainder of this chunk — carry it forward
         if ($offset + $span >= $length) {
            $tail = $offset === 0 ? $chunk : substr($chunk, $offset);
            $this->lineBuffer = $this->lineBuffer === '' ? $tail : "{$this->lineBuffer}{$tail}";

            if ($this->maxEventBytes > 0 && strlen($this->lineBuffer) > $this->maxEventBytes) {
               $this->clear();
               throw new OverflowException("SSE line exceeded maxEventBytes ({$this->maxEventBytes}).");
            }

            break;
         }

         $piece = $span === 0 ? '' : substr($chunk, $offset, $span);
         if ($this->lineBuffer !== '') {
            $line = "{$this->lineBuffer}{$piece}";
            $this->lineBuffer = '';
         }
         else {
            $line = $piece;
         }

         $eolPos = $offset + $span;
         $eolChar = $chunk[$eolPos];
         if ($eolChar === "\r") {
            if ($eolPos + 1 < $length) {
               $offset = $chunk[$eolPos + 1] === "\n" ? $eolPos + 2 : $eolPos + 1;
            }
            else {
               $this->skipLF = true;
               $offset = $eolPos + 1;
            }
         }
         else {
            $offset = $eolPos + 1;
         }

         if ($this->maxEventBytes > 0 && strlen($line) > $this->maxEventBytes) {
            $this->clear();
            throw new OverflowException("SSE line exceeded maxEventBytes ({$this->maxEventBytes}).");
         }

         $this->parse($line, $Events);
      }

      // :
      return $Events;
   }

   /**
    * Signal end-of-stream (EOF).
    *
    * Per WHATWG HTML event-stream parsing, any trailing event without a
    * terminating blank line is discarded on EOF and never dispatched.
    *
    * @return array<int,Event> Always `[]`.
    */
   public function finish (): array
   {
      $this->bomPending = false;
      $this->bomBuffer = '';
      $this->skipLF = false;
      $this->clear();

      // :
      return [];
   }

   /**
    * Reset per-stream framing buffers for a `Last-Event-ID` reconnection while
    * preserving `$lastEventId` and `$retry` across legs (WHATWG HTML §9.2.6).
    *
    * @return void
    */
   public function reconnect (): void
   {
      $this->bomPending = true;
      $this->bomBuffer = '';
      $this->skipLF = false;
      $this->clear();
   }

   /**
    * Reset all decoder state (including `$lastEventId` and `$retry`) for a fresh stream.
    *
    * @return void
    */
   public function reset (): void
   {
      $this->lastEventId = '';
      $this->retry = null;
      $this->bomPending = true;
      $this->bomBuffer = '';
      $this->skipLF = false;
      $this->lastEventIdBuffer = '';
      $this->clear();
   }

   /**
    * Clear only the current in-progress line and event buffers.
    */
   private function clear (): void
   {
      $this->lineBuffer = '';
      $this->dataBuffer = '';
      $this->eventType = '';
      $this->eventRetry = null;
      $this->idChanged = false;
      $this->lastEventIdBuffer = $this->lastEventId;
   }

   /**
    * Process one complete decoded line per WHATWG HTML §9.2.6.
    *
    * @param string $line Line without its CR/LF terminator.
    * @param array<int,Event> $Events Collector for dispatched events.
    *
    * @throws OverflowException When the accumulated event exceeds `$maxEventBytes`.
    */
   private function parse (string $line, array &$Events): void
   {
      // ?: Blank line — dispatch event
      if ($line === '') {
         $Event = $this->dispatch();
         if ($Event !== null) {
            $Events[] = $Event;
         }

         return;
      }

      // ?: Comment line — ignored
      if ($line[0] === ':') {
         return;
      }

      $colon = strpos($line, ':');
      if ($colon === false) {
         $field = $line;
         $value = '';
      }
      else {
         $field = substr($line, 0, $colon);
         $value = substr($line, $colon + 1);
         // @ Strip a single leading U+0020 SPACE only
         if ($value !== '' && $value[0] === ' ') {
            $value = substr($value, 1);
         }
      }

      switch ($field) {
         case 'event':
            $this->eventType = $value;
            break;

         case 'data':
            $this->dataBuffer .= "{$value}\n";
            break;

         case 'id':
            // ? WHATWG: ignore any id containing U+0000 NULL
            if (str_contains($value, "\0") === false) {
               $this->lastEventIdBuffer = $value;
               $this->idChanged = true;
            }
            break;

         case 'retry':
            // ? WHATWG: ASCII digits only
            if ($value !== '' && ctype_digit($value)) {
               $trimmed = ltrim($value, '0');
               if ($trimmed === '') {
                  $ms = 0;
               }
               else {
                  $parsed = (int) $trimmed;
                  $ms = (string) $parsed === $trimmed ? $parsed : PHP_INT_MAX;
               }
               $this->retry = $ms;
               $this->eventRetry = $ms;
            }
            break;

         default:
            // @ Unknown fields are ignored per spec
            return;
      }

      $eventBytes = strlen($this->dataBuffer)
         + strlen($this->eventType)
         + ($this->idChanged ? strlen($this->lastEventIdBuffer) : 0);
      if ($this->maxEventBytes > 0 && $eventBytes > $this->maxEventBytes) {
         $this->clear();
         throw new OverflowException("SSE event exceeded maxEventBytes ({$this->maxEventBytes}).");
      }
   }

   /**
    * Commit `$lastEventId` and dispatch the buffered event if `data:` was present.
    *
    * @return null|Event
    */
   private function dispatch (): null|Event
   {
      // @ WHATWG step 1: commit last event ID buffer before checking data buffer
      $this->lastEventId = $this->lastEventIdBuffer;
      $this->idChanged = false;

      // ? WHATWG step 2: no `data:` line seen → reset event buffers and return nothing
      if ($this->dataBuffer === '') {
         $this->eventType = '';
         $this->eventRetry = null;

         return null;
      }

      // @ WHATWG step 3: strip the single trailing LF appended by the last `data:` line
      $data = substr($this->dataBuffer, 0, -1);
      $event = $this->eventType !== '' ? $this->eventType : 'message';
      $id = $this->lastEventId !== '' ? $this->lastEventId : null;
      $retry = $this->eventRetry;

      // @ WHATWG step 5: reset per-event buffers (lastEventIdBuffer stays sticky)
      $this->dataBuffer = '';
      $this->eventType = '';
      $this->eventRetry = null;

      // :
      return new Event(data: $data, event: $event, id: $id, retry: $retry);
   }
}
