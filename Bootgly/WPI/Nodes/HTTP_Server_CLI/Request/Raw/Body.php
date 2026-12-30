<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw;


use function count;
use function json_validate;
use function preg_match;
use function strlen;
use function trim;
use Fiber;
use LogicException;
use WeakMap;

use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Failure;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;


/**
 * The decoded body of a server Request.
 *
 * Every slot is declared with its default and there is no constructor: a
 * fresh Body costs no property write (the HTTP/2 decoder builds one per
 * stream), and `reset()` restores exactly that state.
 */
class Body
{
   // * Config
   // ...

   // * Data
   public string $raw = '';
   public string|null $input = null;

   // * Metadata
   public int|null $length = null;
   public int|null $position = null;
   public int|null $downloaded = null;
   public bool $waiting = false;
   public bool $streaming = false;

   /**
    * Whether this request body is streamed incrementally from an HTTP/2 stream.
    */
   public bool $streamed {
      get => self::$Readers !== null && isSet(self::$Readers[$this]);
   }
   /**
    * Validated HTTP/2 request trailers received with `END_STREAM` on a
    * streamed request (available once `read()` returns `null`).
    *
    * @var array<string, string|array<int, string>>
    */
   public array $trailers {
      get => self::$Readers !== null && isSet(self::$Readers[$this])
         ? self::$Readers[$this]->trailers
         : [];
   }
   /**
    * Total decoded body bytes received so far.
    */
   public int $received {
      get => self::$Readers !== null && isSet(self::$Readers[$this])
         ? self::$Readers[$this]->received
         : (int) ($this->downloaded ?? strlen($this->raw));
   }
   /**
    * Whether the request body has reached verified EOF.
    */
   public bool $ended {
      get => self::$Readers !== null && isSet(self::$Readers[$this])
         ? self::$Readers[$this]->ended
         : ($this->waiting === false);
   }

   /** @var null|WeakMap<self, Reader> */
   private static null|WeakMap $Readers = null;
   /**
    * Non-streamed (`HTTP/1.1` / buffered `HTTP/2`) pull-reader cursor state:
    * `1` = EOF reached cleanly, `2` = closed before EOF via `close()`.
    *
    * @var null|WeakMap<self, int>
    */
   private static null|WeakMap $Consumed = null;
   /** Monotonic fast gate: true only while at least one streamed Reader or HTTP/1 read cursor is active. */
   private static bool $active = false;
   /** Fast gate: live count of `Raw\Stream` specializations in this worker (`0` when none are active). */
   protected static int $specialized = 0;


   /**
    * Attach an active streamed HTTP/2 request body reader to this Body.
    *
    * @internal
    */
   public function attach (Reader $Reader): void
   {
      self::$Readers ??= new WeakMap;
      self::$Readers[$this] = $Reader;
      self::$active = true;
      $this->streaming = true;
      if (self::$Consumed !== null) {
         unset(self::$Consumed[$this]);
         if (count(self::$Consumed) === 0) {
            self::$Consumed = null;
         }
      }
   }

   /**
    * Share this Body's active reader with a captured deferred snapshot Body.
    *
    * @internal
    */
   public function share (self $Target): void
   {
      if (self::$Readers !== null && isSet(self::$Readers[$this])) {
         self::$Readers[$Target] = self::$Readers[$this];
         self::$active = true;
         $Target->streaming = true;
      }
   }

   /**
    * Detach any streamed reader or HTTP/1.1 read cursor associated with this
    * Body without closing a reader still held by a deferred snapshot.
    *
    * @internal
    */
   public function detach (): void
   {
      if (self::$active === false) {
         return;
      }

      if (self::$Readers !== null) {
         if (isSet(self::$Readers[$this])) {
            unset(self::$Readers[$this]);
            $this->raw = '';
            $this->streaming = false;
         }
         if (count(self::$Readers) === 0) {
            self::$Readers = null;
         }
      }
      if (self::$Consumed !== null) {
         unset(self::$Consumed[$this]);
         if (count(self::$Consumed) === 0) {
            self::$Consumed = null;
         }
      }
      if (self::$Readers === null && self::$Consumed === null) {
         self::$active = false;
      }
   }

   /**
    * Tighten the decoded-body byte cap on a streamed request (e.g. `BodyParser`).
    */
   public function limit (int $bytes): void
   {
      if (self::$Readers !== null && isSet(self::$Readers[$this])) {
         self::$Readers[$this]->limit($bytes);
      }
   }

   /**
    * Tune per-stream request-body wall/idle timeouts and idle progress quantum
    * on an opt-in streamed HTTP/2 request (e.g. long-lived gRPC streams).
    *
    * Pass `0` for `$wallTimeout` or `$idleTimeout` to disable that timeout on
    * this stream; pass `$idleQuantum = 1` to refresh the idle deadline on every
    * non-empty DATA chunk instead of the 16 KiB HTTP default.
    */
   public function tune (
      null|int $wallTimeout = null,
      null|int $idleTimeout = null,
      null|int $idleQuantum = null
   ): void
   {
      if (self::$Readers !== null && isSet(self::$Readers[$this])) {
         self::$Readers[$this]->tune($wallTimeout, $idleTimeout, $idleQuantum);
      }
   }

   /**
    * Pull the next decoded chunk of the request body inside a live
    * `Response::defer()` context.
    *
    * On an opt-in streamed HTTP/2 route, reads incrementally as `DATA` frames
    * arrive and reopens the stream receive window as chunks are consumed. On
    * HTTP/1.1 or non-streamed routes, returns the buffered body as one chunk
    * followed by `null` (EOF) so handlers stay protocol-portable.
    *
    * @return null|string Next non-empty chunk, or `null` at verified EOF.
    *
    * @throws LogicException When called outside a live `Response::defer()` context.
    * @throws Body\Failure When the streamed request fails (length mismatch, size cap, timeout, reset, disconnect).
    */
   public function read (): null|string
   {
      if (self::$Readers !== null && isSet(self::$Readers[$this])) {
         return self::$Readers[$this]->read();
      }

      // ? Enforce identical live-deferral contract on HTTP/1.1 and non-streamed routes
      $Fiber = Fiber::getCurrent();
      $Token = $Fiber === null ? null : Cancellation::fetch($Fiber);
      if ($Fiber === null || $Token === null || $Token->check()) {
         throw new LogicException(
            'Request\Raw\Body::read() must be called inside a live Response::defer() context.'
         );
      }

      if (self::$Consumed !== null && isSet(self::$Consumed[$this])) {
         if (self::$Consumed[$this] === 2) {
            throw new Failure(Causes::Closed, 'Request body reader is closed.');
         }

         return null;
      }

      self::$Consumed ??= new WeakMap;
      self::$Consumed[$this] = 1;
      self::$active = true;

      return $this->raw === '' ? null : $this->raw;
   }

   /**
    * Close any attached request body reader.
    *
    * On streamed HTTP/2, keeps the reader attached so `$Body->streamed` stays
    * `true`, buffered-body traps stay armed, and subsequent `read()` throws
    * `Failure(Causes::Closed)`. On HTTP/1.1 and non-streamed HTTP/2, marks the
    * cursor closed (without erasing EOF state) so `close() -> read()` throws
    * `Failure(Causes::Closed)` and `read() -> close() -> read()` never replays.
    */
   public function close (): void
   {
      if (self::$Readers !== null && isSet(self::$Readers[$this])) {
         self::$Readers[$this]->close();
         return;
      }

      if (self::$Consumed === null || (self::$Consumed[$this] ?? 0) !== 1) {
         self::$Consumed ??= new WeakMap;
         self::$Consumed[$this] = 2;
         self::$active = true;
      }
   }


   /**
    * Assume the decoded body of a cached template Body.
    *
    * Used by `Request::assume()` on the per-connection cache-hit path:
    * unconditional straight-line overwrite of every member, so no body state
    * from the previous request on this connection can survive. String
    * assignments are COW — the template stays untouched by later mutations.
    */
   public function assume (self $Template): void
   {
      if (self::$active) {
         $this->detach();
      }

      // * Data
      $this->raw = $Template->raw;
      $this->input = $Template->input;

      // * Metadata
      $this->length = $Template->length;
      $this->position = $Template->position;
      $this->downloaded = $Template->downloaded;
      $this->waiting = $Template->waiting;
      $this->streaming = $Template->streaming;
   }

   /**
    * Reset every member to its declared default.
    *
    * Used by `Request::reset()` on the per-connection cache-miss path: a
    * body-less `Request::decode()` writes only `position`, so without this
    * scrub a previous request's body would survive on the reused instance —
    * and a stale `length > downloaded` pair would flip `parse()` back into
    * `waiting`, deferring the response forever. Unconditional straight-line
    * writes (same tracing-JIT constraint as `Request::__clone`).
    */
   public function reset (): void
   {
      if (self::$active) {
         $this->detach();
      }

      // * Data
      $this->raw = '';
      $this->input = null;

      // * Metadata
      $this->length = null;
      $this->position = null;
      $this->downloaded = null;
      $this->waiting = false;
      $this->streaming = false;
   }

   /**
    * Drop the decoded payload, keeping the decode metadata intact.
    *
    * Called by `Encoder_::encode()` once the response cycle has ended, so a
    * COMPLETED body does not stay resident on the connection's Request until
    * the next request happens to reuse it. Without this an idle keep-alive
    * peer parks its whole body with no reservation behind it — the decoders
    * release theirs on completion — which is memory the worker ceiling in
    * `Decoders\Bodies` never sees.
    *
    * Only `raw`/`input` are cleared: `length`, `downloaded` and `position`
    * are decode state that the body decoders read, and `reset()` already
    * owns the full-object scrub on the next decode.
    *
    * !! KEEP THIS STRAIGHT-LINE AND UNCONDITIONAL — same tracing-JIT
    *   constraint as `Request::__clone` (see its comment: data-dependent
    *   branches on this path deopt the request pipeline, 717k → 320k req/s).
    */
   public function scrub (): void
   {
      if (self::$active) {
         $this->detach();
      }

      // * Data
      $this->raw = '';
      $this->input = null;
   }

   public function parse (string $content, null|string $type): bool|string
   {
      if ($type === null) {
         return false;
      }

      switch ($content) {
         case 'Form-data':
            // @ Parse Form-data (boundary)
            $matched = preg_match('/boundary="?(\S+)"?/', $type, $match);

            if ($matched === 1) {
               $boundary = trim('--' . $match[1], '"');

               return $boundary;
            }

            return false;
         case 'raw':
            // @ Check if Body downloaded length is minor than Body length
            if ($this->downloaded < $this->length) {
               $this->waiting = true;
               return false;
            }

            $this->waiting = false;

            $this->input = $this->raw;

            switch ($type) {
               // @ Parse raw - JSON
               case 'application/json':
                  if (json_validate($this->raw) === false) {
                     return false;
                  }

                  return true;
               // @ Parse raw - URL Encoded
               case 'application/x-www-form-urlencoded':
                  return true;
            }
      }

      return false;
   }
}
