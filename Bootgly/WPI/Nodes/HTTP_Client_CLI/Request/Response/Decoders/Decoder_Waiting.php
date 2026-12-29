<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoders;


use function strlen;
use function substr;

use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoder;


/**
 * Collects a Content-Length or close-delimited response body across reads, once
 * the head is parsed. The head is never parsed again and every read appends only
 * its own bytes, so a large body costs linear time instead of one full re-parse
 * per read (H-HCLI-4).
 *
 * In streaming mode (`$streaming = true`), each read's slice is exposed through
 * `pull()` instead of accumulating the full body in memory.
 */
class Decoder_Waiting extends Decoder
{
   // * Data
   /** @var null|int The declared Content-Length; `null` = close-delimited (ends at the connection close). */
   protected null|int $length;
   /** @var string The body bytes collected so far (buffered mode). */
   protected string $body;
   /** @var bool Whether slices are emitted incrementally through `pull()` instead of accumulated. */
   protected bool $streaming = false;

   // * Metadata
   /** @var int Total body bytes received so far (tracks progress in streaming mode without retaining bytes). */
   public private(set) int $received = 0;
   /** @var string Body slice emitted by the latest `decode()` call (streaming mode). */
   private string $emitted = '';


   /**
    * @param null|int $length The declared Content-Length, or `null` for a close-delimited body.
    * @param string $body The body bytes that arrived in the same read as the head.
    * @param bool $streaming Whether body bytes are emitted incrementally through `pull()`.
    */
   public function __construct (null|int $length, string $body = '', bool $streaming = false)
   {
      // * Data
      $this->length = $length;

      if ($streaming) {
         $this->streaming = true;
         $this->body = '';
         $this->received = strlen($body);
         $this->emitted = $body;
      }
      else {
         $this->body = $body;
         $this->received = strlen($body);
      }
   }

   /**
    * Take and clear body bytes emitted by the latest `decode()` call (streaming mode).
    *
    * @return string
    */
   public function pull (): string
   {
      $emitted = $this->emitted;
      $this->emitted = '';

      // :
      return $emitted;
   }

   /**
    * Append the body bytes of one read. A Content-Length body completes once its
    * length is reached — any bytes past it are returned as `leftover` (the next
    * pipelined response). A close-delimited body never completes here: the
    * connection close ends it (see `drain()`).
    *
    * @param string $buffer The bytes of this read.
    * @param int $size The byte length of `$buffer`.
    * @param null|string $method The request method (unused: the head decided the framing).
    *
    * @return null|array{complete: true, body: string, bodyLength: int, consumed: int, leftover: string}
    */
   public function decode (string $buffer, int $size, null|string $method = null): null|array
   {
      // ?: Buffered fast path (default — avoids per-read streaming checks)
      if ($this->streaming === false) {
         if ($this->length === null) {
            $this->body .= $buffer;
            $this->received += $size;

            return null;
         }

         $remaining = $this->length - $this->received;
         if ($size < $remaining) {
            $this->body .= $buffer;
            $this->received += $size;

            return null;
         }

         if ($size === $remaining) {
            $this->body .= $buffer;
            $leftover = '';
         }
         else {
            $this->body .= substr($buffer, 0, $remaining);
            $leftover = substr($buffer, $remaining);
         }

         $this->received = $this->length;
         $body = $this->body;
         $this->body = '';

         // :
         return [
            'complete'   => true,
            'body'       => $body,
            'bodyLength' => $this->length,
            'consumed'   => $remaining,
            'leftover'   => $leftover,
         ];
      }

      // ?: Streaming close-delimited — every byte is body until the connection closes
      if ($this->length === null) {
         $this->received += $size;
         $this->emitted = $this->emitted === '' ? $buffer : "{$this->emitted}{$buffer}";

         return null;
      }

      // ! Only the bytes the declared length still expects belong to the body
      $remaining = $this->length - $this->received;

      // ?: Still short of the declared length
      if ($size < $remaining) {
         $this->received += $size;
         $this->emitted = $this->emitted === '' ? $buffer : "{$this->emitted}{$buffer}";

         return null;
      }

      // @ Complete: slice the tail once, never out of the collected body
      if ($size === $remaining) {
         $slice = $buffer;
         $leftover = '';
      }
      else {
         $slice = substr($buffer, 0, $remaining);
         $leftover = substr($buffer, $remaining);
      }

      $this->received += $remaining;
      $this->emitted = $this->emitted === '' ? $slice : "{$this->emitted}{$slice}";

      // :
      return [
         'complete'   => true,
         'body'       => '',
         'bodyLength' => $this->length,
         'consumed'   => $remaining,
         'leftover'   => $leftover,
      ];
   }

   /**
    * Hand over the bytes collected so far and release them — the end of a body
    * that never completed in `decode()`: a close-delimited body at the
    * connection close, or a Content-Length body cut short (truncation, timeout,
    * abort).
    *
    * @return array{body: string, length: null|int} The collected bytes and declared length (`null` = close-delimited).
    */
   public function drain (): array
   {
      $body = $this->body;
      $this->body = '';
      $this->emitted = '';

      // :
      return [
         'body'   => $body,
         'length' => $this->length,
      ];
   }
}
