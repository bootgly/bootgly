<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use function dechex;
use function is_array;
use function is_int;
use function is_string;
use function strlen;
use Closure;
use LogicException;

use Bootgly\ABI\Data\Language;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders\Encoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Body;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Raw\Header;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Writer;


trait Raw
{
   // * Data
   public Header $Header;
   public Body $Body;

   // * Metadata
   // # Encode fast-lane cache: full wire bytes of the previous response,
   //   valid while every input it was derived from is identical. Inputs
   //   are pointer-stable on the hot path (status line untouched at 200,
   //   `Header->raw` reused until the per-second Date rebuild, body set
   //   from an interned string by the handler), so the three `===` guards
   //   cost O(1); any real change (new header block, different body,
   //   status transition) is a content mismatch and rebuilds.
   //   The response object outlives its request (the worker reuses it), so
   //   the two copies of the header block — `Set-Cookie` lines included —
   //   are masked whole in a debug dump.
   #[Secret]
   private string $wire = '';
   private string $wireStatus = '';
   #[Secret]
   private string $wireHeader = '';
   private string $wireBody = '';
   // # Worker-shared MRU wire cache for small, non-sensitive buffered HTTP/1.1
   //   responses: deferred clones start with `$this->wire === ''`, so sharing
   //   the last non-sensitive wire across clones avoids rebuilding identical
   //   bytes and avoids writing per-instance wire slots on short-lived clones.
   private static string $sharedWire = '';
   private static string $sharedWireStatus = '';
   private static string $sharedWireHeader = '';
   private static string $sharedWireBody = '';
   /** @var null|Closure(Packages): bool */
   private static null|Closure $QueueVacant = null;

   /**
    * Measure the exact HTTP/1 representation bytes queued by a streamed file
    * response: buffered prefix plus file ranges and multipart padding.
    */
   private function measure (): int
   {
      $size = strlen($this->Body->raw);

      foreach ($this->files as $queued) {
         $parts = is_array($queued['parts'] ?? null) ? $queued['parts'] : [];
         $pads = is_array($queued['pads'] ?? null) ? $queued['pads'] : [];

         foreach ($parts as $index => $part) {
            if (! is_array($part)) {
               continue;
            }

            $bytes = $part['length'] ?? null;
            if (is_int($bytes) && $bytes > 0) {
               $size += $bytes;
            }

            $pad = $pads[$index] ?? null;
            if (! is_array($pad)) {
               continue;
            }

            $prepend = $pad['prepend'] ?? null;
            if (is_string($prepend)) {
               $size += strlen($prepend);
            }

            $append = $pad['append'] ?? null;
            if (is_string($append)) {
               $size += strlen($append);
            }
         }
      }

      return $size;
   }

   /**
    * Encode the Response raw for sending.
    *
    * @param Packages $Package TCP Package associated with the response
    * @param int &$length Reference to the variable receiving the length of the response
    *
    * @return string The Response Raw to be sent
    */
   /**
    * @param int<0, max>|null $length
    * @param-out int<0, max>|null $length
    */
   public function encode (Packages $Package, null|int &$length): string
   {
      // ! Plain handle reads, never rebindings: nothing in this method assigns
      //   to either local. A `&` binding would convert both hot typed
      //   properties into permanent references — every later access, here and
      //   in every other method, would then pay one indirection.
      $Header = $this->Header;
      $Body = $this->Body;

      $Request = $this->Request ?? Server::$Request;

      // @ Localized responses vary by language for external caches — the
      //   translation API is ambient (any handler may translate while
      //   catalogs are registered); one static read when i18n is off.
      //   encode() is the single funnel: normal, testing, deferred and
      //   HTTP/2 responses all pass here before header serialization.
      if (Language::$roots !== []) {
         $Header->vary('Accept-Language');
      }

      // ? HTTP/2 stream — wire serialization is frame-based (RFC 9113 §8.2).
      //   Single branch point: normal, testing and deferred (Fiber) responses
      //   all funnel through encode(), so they all serialize correctly.
      if ($Request->stream !== 0) {
         // ! HTTP/2 framing is exclusively encoder-owned. Remove every
         //   application-supplied CL/TE variant before HPACK serialization;
         //   Encoder_HTTP2 derives one content-length from DATA bytes and
         //   connection-specific Transfer-Encoding never exists in HTTP/2.
         //   No framing header sourced at all (the ordinary case): both
         //   own() calls would fast-return — skip them, as HTTP/1 does.
         if (($Header->framing & 3) !== 0) {
            $Header->own('Content-Length');
            $Header->own('Transfer-Encoding');
         }

         // @ Upload queue: HTTP/2 materializes file parts into DATA payload —
         //   the raw `uploading[]` file pump would bypass framing.
         $files = [];
         if ($this->stream) {
            $files = $this->files;
            $this->files = [];
            $this->stream = false;
         }

         return Encoder_HTTP2::frame(
            $this,
            $this->code,
            $Request,
            $files,
            $Package,
            $length,
            $this->Cancellation,
         );
      }

      // ? Single-head backstop (HTTP/1.x): a response or exchange whose head
      //   was already committed via `Response::open()` / `SSE::open()` must
      //   never mutate `$Package` (e.g. `closeAfterWrite`) or serialize a
      //   second head (`R7-S1` / `R8-C2`).
      if ($this->committed || ($this->Exchange !== null && $this->Exchange->committed)) {
         $length = 0;

         return '';
      }

      // ? A streamed file that closes the connection once it is sent
      //   (`upload(close: true)`, the default) ends it as `Connection: close`
      //   does (RFC 9112 §9.6): the head says so, and nothing pipelined
      //   behind it is handled — the transport drains, then lingers.
      if ($this->stream && $Request->method !== 'HEAD') {
         foreach ($this->files as $queued) {
            if (($queued['close'] ?? false) === true) {
               if ($Request->protocol === 'HTTP/1.1') {
                  $Header->set('Connection', 'close');
               }
               $Package->closeAfterWrite = true;

               break;
            }
         }
      }

      // HTTP/1.0 backward compatibility (RFC 9110 §2.5)
      if ($Request->protocol === 'HTTP/1.0') {
         // Respond with HTTP/1.0 status-line for 1.0 clients
         $response = "HTTP/1.0 {$this->status}";

         // ? Chunked transfer coding does not exist in HTTP/1.0.
         $this->chunked = false;
      }

      // ! HTTP/1 framing is exclusively encoder-owned. own() removes every
      //   case variant from set/append/prepare/queue/preset sources. Buffered
      //   bodies receive their canonical Content-Length inline below; streamed
      //   files retain one canonical field calculated from the actual queue.
      if ($this->stream && ! $this->chunked) {
         $Header->own('Content-Length', (string) $this->measure());
      }
      else if (($Header->framing & 3) !== 0) {
         $Header->own('Content-Length');
      }
      if ($this->chunked) {
         $Header->own('Transfer-Encoding', 'chunked');
      }
      else if (($Header->framing & 3) !== 0) {
         // ? No framing header was sourced at all — own() would fast-return;
         //   skip its call frame + name classification on the ordinary case.
         $Header->own('Transfer-Encoding', null);
      }

      // @ Fast lane (typical case): plain buffered HTTP/1.1 response, no
      //   stream/chunked/pre-encoded body or trailers, not a HEAD request.
      //   Content-Length is derived from the body, so the cached bytes stay
      //   correct whenever status line + header block + body all match.
      if (
         $this->stream === false && $this->chunked === false && $this->encoded === false
         && $this->trailers === []
         && $Request->method !== 'HEAD' && $Request->protocol !== 'HTTP/1.0'
      ) {
         $Header->build();

         if (
            $this->wire !== ''
            && $this->wireStatus === $this->response
            && $this->wireHeader === $Header->raw
            && $this->wireBody === $Body->raw
         ) {
            return $this->wire;
         }

         $raw = $Body->raw;
         if (
            $Header->sensitive === false
            && self::$sharedWire !== ''
            && self::$sharedWireStatus === $this->response
            && self::$sharedWireHeader === $Header->raw
            && self::$sharedWireBody === $raw
         ) {
            return self::$sharedWire;
         }

         $wire = "{$this->response}\r\n{$Header->raw}\r\nContent-Length: "
            . strlen($raw) . "\r\n\r\n{$raw}";

         if ($Header->sensitive === false && strlen($raw) <= 256 && strlen($Header->raw) <= 2048) {
            self::$sharedWireStatus = $this->response;
            self::$sharedWireHeader = $Header->raw;
            self::$sharedWireBody = $raw;
            self::$sharedWire = $wire;
         }

         if ($this->Cancellation === null) {
            $this->wireStatus = $this->response;
            $this->wireHeader = $Header->raw;
            $this->wireBody = $raw;
            $this->wire = $wire;
         }

         return $wire;
      }

      // ? Buffered trailers over HTTP/1.x (non-HEAD): reject HTTP/1.0, bodyless
      //   statuses (`< 200`, `204`, `304`, RFC 9112 §6.3), and incompatible
      //   transfer modes (`stream`/`chunked`/`encoded`, R2-05) fail-closed;
      //   otherwise validate and emit chunked transfer coding with trailing header section.
      if ($this->trailers !== [] && $Request->method !== 'HEAD') {
         if ($Request->protocol === 'HTTP/1.0') {
            throw new LogicException('HTTP/1.0 responses do not support trailing header fields.');
         }
         if ($this->code < 200 || $this->code === 204 || $this->code === 304) {
            throw new LogicException("Cannot send trailers for status {$this->code}.");
         }
         if ($this->stream || $this->chunked || $this->encoded) {
            throw new LogicException(
               'Buffered Response::$trailers cannot be combined with file uploads, chunked, or pre-encoded HTTP/1.1 responses.'
            );
         }
         $trailerPairs = Writer::validate($this->trailers);
         $Header->own('Content-Length');
         $Header->own('Transfer-Encoding', 'chunked');
         $Header->build();
         $response ??= $this->response;
         $raw = $Body->raw;
         $chunkedBody = $raw === ''
            ? "0\r\n"
            : dechex(strlen($raw)) . "\r\n{$raw}\r\n0\r\n";
         foreach ($trailerPairs as [$name, $value]) {
            $chunkedBody .= "{$name}: {$value}\r\n";
         }

         return "{$response}\r\n{$Header->raw}\r\n\r\n{$chunkedBody}\r\n";
      }

      // @ Prepare
      // ?! Content-Length inline (avoid Header->set to preserve cache)
      // ?! strlen($Body->raw) bypasses the $Body->length property hook dispatch (hot path)
      $contentLength = '';
      if (! $this->stream && ! $this->chunked) {
         $contentLength = "\r\nContent-Length: " . strlen($Body->raw);
      }

      // @ Build
      // Header
      $Header->build();
      // Body
      $response ??= $this->response;
      $wire = "{$response}\r\n{$Header->raw}{$contentLength}\r\n\r\n"
         . ($Request->method === 'HEAD' ? '' : $Body->raw);

      if ($this->stream) {
         // ? The bytes this method returns are NOT the whole response — the
         //   file leaves through the transport's upload queue, not through
         //   this buffer. So this representation can never become shared route
         //   wire: replaying the head alone would answer every warm hit with a
         //   Content-Length and no body, and a keep-alive client would read the
         //   next response as this one's.
         //
         // !! This is the refusal. `stash()` names `$this->stream` in its own
         //   guard list, but that flag is cleared a few lines below and every
         //   stash() call site runs after encode() returns — it can never fire.
         //   Do not replace this with `$this->cache = 0` either: a deferred
         //   clone carries the decision, and only `cacheable` survives it.
         $this->guard();

         // ! The transport length contract covers the entire returned prefix,
         //   including any buffered Body bytes before the streamed file.
         $length = strlen($wire);

         // ? HEAD keeps the representation metadata a GET would carry — the
         //   Content-Length above already came from measure() — and emits no
         //   body at all (RFC 9110 §9.3.2). The suppression on the wire line
         //   only reaches `$Body->raw`; a file's bytes are not there, they are
         //   in this queue. So the queue must not be installed: leaving it
         //   would stream the whole file behind a head that promises a body
         //   the client will attribute to this response and then read the NEXT
         //   response as its continuation. `Encoder_HTTP2::frame()` does the
         //   same thing — it sizes first, then clears body and DATA chunks.
         if ($Request->method !== 'HEAD') {
            // ! Bind streamed bytes to their own response head. The first file
            //   response installs the active queue and marks its returned head
            //   as the owner. A later file response encoded while output is
            //   deferred stages its descriptors; writing() queues that head +
            //   files as one ordered job instead of overwriting the active
            //   disk cursor.
            $QueueVacant = self::$QueueVacant ??= Closure::bind(
               static function (Packages $Package): bool {
                  return ($Package->flags & 8) === 0
                     && (
                        $Package->Transfer === null
                        || (
                           $Package->Transfer->uploading === []
                           && $Package->Transfer->pendingResponses === []
                           && $Package->Transfer->stagedUploading === []
                        )
                     );
               },
               null,
               Packages::class
            );
            if (
               $Package->pendingBuffer === ''
               && ($QueueVacant)($Package)
            ) {
               $Package->uploading = $this->files;
               $Package->uploadAwaiting = true;
            }
            else {
               $Package->stagedUploading = $this->files;
            }
         }

         $this->files = [];
         $this->stream = false;
      }

      // :
      return $wire;
   }
}
