<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources;


use const JSON_PARTIAL_OUTPUT_ON_ERROR;
use const JSON_PRETTY_PRINT;
use const JSON_THROW_ON_ERROR;
use function is_array;
use function json_encode;
use function preg_match;
use function strcasecmp;
use function trim;
use InvalidArgumentException;
use JsonException;
use LogicException;
use SensitiveParameter;

use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Evictions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resource\Releasable;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;


/**
 * Built-in streaming response writer (`$Response->Stream`).
 *
 * Streams raw chunked payloads (`open()`, `write()`, `close()`) or
 * newline-delimited JSON records (`emit()`, `application/x-ndjson`) inside a
 * live `Response::defer()` Fiber on both HTTP/1.1 (`Transfer-Encoding:
 * chunked`, with `$Response->chunked = true`) and HTTP/2 (`HEADERS` without
 * `END_STREAM`, incremental `DATA` frames, optional trailing `HEADERS`).
 *
 * Keeps the deferred generation's `Cancellation` live so the handler may await
 * `$Response->HTTP`, `$Response->Database`, `$Response->wait()`, or
 * `$Response->sleep()` while streaming frames to the client, with automatic
 * Fiber backpressure at `$watermark` and automatic clean closure if the
 * deferred callback returns without calling `close()`.
 */
class Stream extends Resource
{
   use Releasable;


   /** Canonical media type for newline-delimited JSON streams. */
   public const string NDJSON = 'application/x-ndjson';

   // * Config
   // ...

   // * Data
   protected Response $Response;

   // * Metadata
   /** Whether the response stream head has been opened. */
   public private(set) bool $opened = false;
   /** Whether the response stream has closed or aborted. */
   public private(set) bool $closed = false {
      get => $this->closed || ($this->Writer !== null && $this->Writer->closed);
   }
   /** Total response body bytes written through this stream. */
   public private(set) int $written = 0;
   private null|Writer $Writer = null;


   public function __construct (Response $Response)
   {
      parent::__construct();

      // * Data
      $this->Response = $Response;
   }

   /**
    * Let the response and writer go when the deferred job it served ends (Releasable).
    */
   public function clean (): void
   {
      if ($this->opened) {
         $this->closed = true;
      }
      $this->Writer = null;

      $this->release();
   }

   /**
    * Commit the streaming response head without settling the deferred generation.
    *
    * Sets `$Response->chunked = true` and `Transfer-Encoding: chunked` on
    * HTTP/1.1 (honoring `Connection: close` under worker connection pressure,
    * `H-HSC-34`), or emits HTTP/2 `HEADERS` without `END_STREAM`. Stops the
    * pre-head `deferredTimeout` budget and hands lifecycle limits to
    * `maxWriteWallTime` plus the optional `$idleTimeout`.
    *
    * @param null|string $type Response `Content-Type` (`null` preserves any pre-set `Content-Type` or falls back to `application/octet-stream`).
    * @param null|int $code Final HTTP status (`null` preserves `$Response->code`; must be `>= 200`, excluding `204` and `304`).
    * @param array<string, string|array<int, string>> $headers Extra response headers merged before committing the head.
    * @param null|int|float $idleTimeout Optional producer-idle limit in seconds (`null` or `0` = disabled).
    * @param int $watermark Per-stream pending-output byte threshold before `write()` parks the Fiber.
    *
    * @return static
    *
    * @throws InvalidArgumentException When `$type`, `Content-Type`, `$code`, `$watermark`, or `$idleTimeout` is invalid.
    * @throws LogicException When called outside a live `Response::defer()` Fiber, twice, after head commitment/upgrade/send/upload, or with `204`/`304`.
    * @throws Refusal When the worker active-stream ceiling (`Response::$maxStreams`) or memory headroom is reached before committing the head.
    */
   public function open (
      null|string $type = null,
      null|int $code = null,
      #[SensitiveParameter]
      array $headers = [],
      null|int|float $idleTimeout = null,
      int $watermark = 65_536
   ): static
   {
      if ($this->opened || $this->closed) {
         throw new LogicException('Stream::open() was already called on this response stream.');
      }

      if ($type !== null && (trim($type, " \t") === '' || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $type) === 1)) {
         throw new InvalidArgumentException(
            'Stream::open() requires a valid non-empty Content-Type without control characters.'
         );
      }

      $Response = $this->Response ?? $this->resolve(); // @phpstan-ignore nullCoalesce.initializedProperty

      // ! Validate EVERY Content-Type entry in `$headers` (all case variants)
      //   and apply explicit `$type` (taking precedence over `$headers`) or
      //   fallback to `application/octet-stream` when neither `$headers` nor
      //   `$Response->Header` already has a non-blank Content-Type.
      $openHeaders = $headers;
      $hasType = false;
      foreach ($openHeaders as $name => $value) {
         $key = (string) $name;
         if ($key === '' || preg_match('/[^!#$%&\'*+\-.^_`|~0-9A-Za-z]/', $key) === 1) {
            throw new InvalidArgumentException(
               'Stream::open() requires valid RFC 9110 header field names without CR/LF or control characters.'
            );
         }
         if (strcasecmp($key, 'Content-Type') === 0) {
            $values = is_array($value) ? $value : [$value];
            if ($values === []) {
               throw new InvalidArgumentException(
                  'Stream::open() requires a valid non-empty Content-Type without control characters.'
               );
            }
            foreach ($values as $item) {
               $val = (string) $item;
               if (trim($val, " \t") === '' || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $val) === 1) {
                  throw new InvalidArgumentException(
                     'Stream::open() requires a valid non-empty Content-Type without control characters.'
                  );
               }
            }
            if ($type !== null) {
               unset($openHeaders[$name]);
            }
            else {
               $hasType = true;
            }
         }
      }
      if ($type !== null) {
         $openHeaders = ['Content-Type' => $type] + $openHeaders;
      }
      else if ($hasType === false && trim($Response->Header->get('Content-Type'), " \t") === '') {
         $openHeaders = ['Content-Type' => 'application/octet-stream'] + $openHeaders;
      }

      $Writer = $Response->open(
         code: $code,
         headers: $openHeaders,
         watermark: $watermark,
         idleTimeout: $idleTimeout,
      );

      $this->Writer = $Writer;
      $this->opened = true;
      $this->closed = $Writer->closed;

      // :
      return $this;
   }

   /**
    * Commit a bodyless Trailers-Only response inside a live `Response::defer()`
    * Fiber before `open()` has been called.
    *
    * On HTTP/2, folds `:status`, response headers (never `content-length`), and
    * validated `$trailers` into a single `HEADERS(END_HEADERS | END_STREAM)`
    * frame (RFC 9113 §8.1 / gRPC Trailers-Only) without incrementing
    * `Response::$streams`. On HTTP/1.1, emits a chunked head plus
    * `0\r\n<trailers>\r\n` (throws `LogicException` on HTTP/1.0).
    *
    * @param array<string, string|array<int, string>> $trailers Non-empty RFC-validated trailer fields.
    * @param null|string $type Optional response `Content-Type` (`null` preserves any pre-set `Content-Type`).
    * @param null|int $code Final HTTP status (`null` preserves `$Response->code`; must be `>= 200`, excluding `204` and `304`).
    * @param array<string, string|array<int, string>> $headers Extra response headers merged before committing.
    *
    * @throws InvalidArgumentException When `$trailers` is empty/malformed/forbidden, or `$type`/`$headers`/`$code` is invalid.
    * @throws LogicException When called outside a live `Response::defer()` Fiber, after `open()`/`end()`/head commitment, with `204`/`304`, or on HTTP/1.0.
    */
   public function end (
      #[SensitiveParameter]
      array $trailers,
      null|string $type = null,
      null|int $code = null,
      #[SensitiveParameter]
      array $headers = []
   ): void
   {
      if ($this->opened || $this->closed) {
         throw new LogicException('Stream::end() cannot be called after Stream::open() or Stream::end().');
      }

      if ($trailers === []) {
         throw new InvalidArgumentException('Stream::end() requires at least one trailer field.');
      }
      Writer::validate($trailers);

      if ($type !== null && (trim($type, " \t") === '' || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $type) === 1)) {
         throw new InvalidArgumentException(
            'Stream::end() requires a valid non-empty Content-Type without control characters.'
         );
      }

      $endHeaders = $headers;
      foreach ($endHeaders as $name => $value) {
         $key = (string) $name;
         if ($key === '' || preg_match('/[^!#$%&\'*+\-.^_`|~0-9A-Za-z]/', $key) === 1) {
            throw new InvalidArgumentException(
               'Stream::end() requires valid RFC 9110 header field names without CR/LF or control characters.'
            );
         }
         if (strcasecmp($key, 'Content-Type') === 0) {
            $values = is_array($value) ? $value : [$value];
            if ($values === []) {
               throw new InvalidArgumentException(
                  'Stream::end() requires a valid non-empty Content-Type without control characters.'
               );
            }
            foreach ($values as $item) {
               $val = (string) $item;
               if (trim($val, " \t") === '' || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $val) === 1) {
                  throw new InvalidArgumentException(
                     'Stream::end() requires a valid non-empty Content-Type without control characters.'
                  );
               }
            }
            if ($type !== null) {
               unset($endHeaders[$name]);
            }
         }
      }
      if ($type !== null) {
         $endHeaders = ['Content-Type' => $type] + $endHeaders;
      }

      $Response = $this->Response ?? $this->resolve(); // @phpstan-ignore nullCoalesce.initializedProperty
      $Writer = $Response->finish(
         trailers: $trailers,
         code: $code,
         headers: $endHeaders,
      );

      $this->Writer = $Writer;
      $this->opened = true;
      $this->closed = true;
   }

   /**
    * Write one raw chunk to the open response stream, parking the deferred
    * Fiber when pending output reaches `$watermark`.
    *
    * @return bool `true` when accepted, `false` when the stream or connection closed/stalled.
    *
    * @throws LogicException When called before `open()` or outside the owning `Response::defer()` Fiber.
    */
   public function write (string $chunk): bool
   {
      if ($this->opened === false) {
         throw new LogicException('Stream::write() requires Stream::open() to be called first.');
      }
      if ($this->Writer !== null && Evictions::$pending > 0) {
         Evictions::check();
      }
      if ($this->closed || $this->Writer === null) {
         return false;
      }

      $accepted = $this->Writer->write($chunk);
      $this->written = $this->Writer->written;
      if ($this->Writer->closed) {
         $this->closed = true;
      }

      // :
      return $accepted;
   }

   /**
    * Encode one value as a single-line JSON record followed by `\n` (NDJSON)
    * and write it to the stream.
    *
    * Encodes before opening so a `JsonException` on the first record throws
    * before committing an HTTP `200` head. If `open()` has not been called yet,
    * automatically opens the stream with `Stream::NDJSON` (`application/x-ndjson`).
    * `JSON_PRETTY_PRINT` is masked off to guarantee single-line NDJSON framing.
    *
    * @param mixed $record Value to JSON-encode as one NDJSON line.
    * @param int $flags Additional `json_encode()` flags (`JSON_THROW_ON_ERROR` is always applied; `JSON_PRETTY_PRINT` is cleared).
    *
    * @return bool `true` when accepted, `false` when the stream or connection closed/stalled.
    *
    * @throws JsonException When `$record` cannot be encoded as JSON.
    * @throws LogicException When called outside a live `Response::defer()` Fiber or after another head was committed.
    * @throws Refusal When auto-opening hits the worker active-stream ceiling.
    */
   public function emit (mixed $record, int $flags = 0): bool
   {
      $encoded = json_encode(
         $record,
         ($flags & ~(JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR)) | JSON_THROW_ON_ERROR
      );

      if ($this->opened === false) {
         if ($this->closed) {
            return false;
         }
         $Response = $this->Response ?? $this->resolve(); // @phpstan-ignore nullCoalesce.initializedProperty
         $this->open(trim($Response->Header->get('Content-Type'), " \t") !== '' ? null : self::NDJSON);
      }

      // :
      return $this->write("{$encoded}\n");
   }

   /**
    * Finish the stream cleanly, emitting optional RFC-validated trailers with
    * `END_STREAM` (HTTP/2) or the chunked trailer section (HTTP/1.1).
    *
    * Idempotent after close; safe as a no-op in `finally` when never opened
    * (unless non-empty `$trailers` are supplied before `open()`).
    *
    * @param array<string, string|array<int, string>> $trailers
    *
    * @throws InvalidArgumentException When any trailer field is malformed or forbidden.
    * @throws LogicException When trailers are supplied before `open()` or on an HTTP/1.0 response.
    */
   public function close (
      #[SensitiveParameter]
      array $trailers = []
   ): void
   {
      if ($this->Writer === null) {
         if ($trailers !== []) {
            Writer::validate($trailers);
            if ($this->opened === false) {
               throw new LogicException('Stream::close() cannot send trailers before Stream::open().');
            }
         }

         return;
      }

      // @ Validate trailers before flipping `$this->closed` (Writer validates first)
      $this->Writer->close($trailers);
      $this->written = $this->Writer->written;
      $this->closed = true;
   }

   /**
    * Abort an open stream after its head was committed: emits `RST_STREAM` on
    * HTTP/2 or closes the HTTP/1.1 connection without the terminating
    * `0\r\n\r\n` chunk so peers detect premature truncation.
    */
   public function abort (Errors $Error = Errors::Cancel): void
   {
      if ($this->Writer === null || $this->closed) {
         $this->closed = true;

         return;
      }

      $this->Writer->abort($Error);
      $this->closed = true;
   }
}
