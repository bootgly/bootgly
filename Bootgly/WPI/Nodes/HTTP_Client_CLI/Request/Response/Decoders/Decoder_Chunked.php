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


use function ctype_xdigit;
use function explode;
use function intval;
use function is_string;
use function ltrim;
use function min;
use function rtrim;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function substr_count;
use function trim;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response\Decoder;


/**
 * Incremental HTTP/1.1 chunked transfer-encoding decoder (RFC 9112 §7.1).
 *
 * Supports both buffered assembly (default) and incremental streaming (`$streaming = true`,
 * emitting slices via `pull()` as bytes arrive without waiting for an entire chunk to finish).
 * Screens chunk-extension octets and grammar (H-HCLI-2) and parses/validates trailers.
 */
class Decoder_Chunked extends Decoder
{
   use Redactable;


   /**
    * `BWS` (RFC 9110 §5.6.3) around the chunk-extension `;` and `=` delimiters — SP and HTAB.
    */
   private const string BWS = " \t";
   /**
    * Octets never valid inside a chunk extension or trailer field value (all C0 plus DEL,
    * excluding HTAB which RFC 9112 admits as BWS / qdtext / OWS).
    */
   private const string EXTENSION_CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";
   /**
    * `tchar` (RFC 9110 §5.6.2) — the only octets a chunk-ext name, unquoted value,
    * or trailer field-name may contain.
    */
   private const string TCHAR =
      "!#$%&'*+-.^_`|~"
      . '0123456789'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
      . 'abcdefghijklmnopqrstuvwxyz';
   /**
    * Message-framing, routing, authentication and connection-specific fields
    * forbidden in trailers (RFC 9110 §6.5.1 / RFC 9112 §7.1.2).
    *
    * @var array<string,true>
    */
   private const array FORBIDDEN_TRAILERS = [
      'authorization' => true,
      'connection' => true,
      'content-length' => true,
      'host' => true,
      'keep-alive' => true,
      'proxy-authenticate' => true,
      'proxy-authorization' => true,
      'proxy-connection' => true,
      'set-cookie' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
      'www-authenticate' => true,
   ];
   /**
    * Maximum SIGNIFICANT hexadecimal digits accepted in a chunk-size, matching
    * the server decoder. 15 digits cap a chunk just under 2^60, which keeps
    * `hexdec()` on the integer side of its float threshold (HCLI-19).
    */
   private const int CHUNK_SIZE_DIGITS = 15;
   /**
    * Maximum bytes of one chunk-size line (size + extensions), matching the server decoder —
    * bounded whatever `maxSize` allows (H-HCLI-1).
    */
   private const int CHUNK_LINE_LIMIT = 8192;

   // # States
   private const int READ_SIZE = 0;
   private const int READ_DATA = 1;
   private const int READ_CRLF = 2;
   private const int READ_TRAILERS = 3;

   // * Data
   /** @var int Maximum decoded body size (0 = unbounded); driven by HTTP_Client_CLI::$maxResponseBytes. */
   protected int $maxSize = 0;
   /** @var bool Whether decoded chunk slices are emitted incrementally through `pull()` instead of buffered whole. */
   protected bool $streaming = false;
   /** @var int Head bytes already accounted toward `$maxSize` (buffered mode). */
   protected int $headBytes = 0;
   /** @var int Optional cumulative wire-byte cap (0 = disabled); driven by HTTP_Client_CLI::$maxWireBytes. */
   protected int $wireLimit = 0;

   // * Metadata
   /** @var string Accumulated raw body from decoded chunks (buffered mode). */
   protected string $body = '';
   /** @var string Partial leftover buffer between reads (may hold split trailer secrets). */
   #[Secret]
   protected string $leftover = '';
   /** @var string Decoded slices emitted during the latest `decode()` call (streaming mode). */
   private string $emitted = '';
   /** @var int Parser state (`READ_SIZE` | `READ_DATA` | `READ_CRLF` | `READ_TRAILERS`). */
   private int $state = self::READ_SIZE;
   /** @var int Bytes remaining in the current chunk (`READ_DATA`). */
   private int $chunkRemaining = 0;
   /** @var int Total decoded body bytes observed so far. */
   private int $decodedBytes = 0;
   /** @var int Cumulative chunked wire bytes accounted when `$wireLimit > 0`. */
   private int $wireBytes = 0;
   /** Wire bytes occupied by the latest completed trailer section (for `maxResponseBytes` accounting). */
   public private(set) int $trailerBytes = 0;


   public function __construct (int $maxSize = 0, bool $streaming = false, int $headBytes = 0, int $wireLimit = 0)
   {
      $this->maxSize = $maxSize;
      $this->streaming = $streaming;
      $this->headBytes = $headBytes;
      $this->wireLimit = $wireLimit;
   }

   /**
    * Initialize/reset chunked decoder state.
    *
    * @return void
    */
   public function init (): void
   {
      $this->reset();
      $this->emitted = '';
      $this->trailerBytes = 0;
   }

   /**
    * Feed initial body data from the first read buffer (replaces any prior leftover).
    *
    * @param string $data
    *
    * @return void
    */
   public function feed (string $data): void
   {
      $this->state = self::READ_SIZE;
      $this->chunkRemaining = 0;
      $this->emitted = '';
      $this->leftover = $data;
   }

   /**
    * Take and clear decoded body bytes emitted during the latest `decode()` call (streaming mode).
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
    * @return null|array{complete: true, body: string, bodyLength: int, consumed: int, leftover: string, trailers: array<string,string|array<int,string>>}|array{failed: true, status: string, consumed: int}
    */
   public function decode (string $buffer, int $size, null|string $method = null): null|array
   {
      // @ Append new data to leftover
      if ($buffer !== '') {
         $this->leftover = $this->leftover === '' ? $buffer : "{$this->leftover}{$buffer}";
      }

      $data = $this->leftover;
      $bufLen = strlen($data);
      $offset = 0;

      // @@ Incremental state machine — O(n) cursor, never waits for a whole chunk in streaming mode
      while (true) {
         switch ($this->state) {
            case self::READ_SIZE:
               $EOL = strpos($data, "\r\n", $offset);
               $lineLength = $EOL === false ? $bufLen - $offset : $EOL - $offset;

               // ? A size line past the cap never ends — refused, never buffered (H-HCLI-1)
               if ($lineLength > self::CHUNK_LINE_LIMIT) {
                  $this->reset();

                  return [
                     'failed'   => true,
                     'status'   => 'Invalid Chunked Encoding',
                     'consumed' => $size,
                  ];
               }
               if ($EOL === false) {
                  // ? A bare LF inside an incomplete size line can never form a valid CRLF line
                  if ($offset < $bufLen && strpos($data, "\n", $offset) !== false) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }

                  $this->leftover = $offset === 0 ? $data : ($offset >= $bufLen ? '' : substr($data, $offset));

                  return null; // Need more data
               }

               $lineStart = $offset;
               $chunkSizeHex = substr($data, $offset, $EOL - $offset);
               $offset = $EOL + 2;
               $lineWire = $offset - $lineStart;

               // @ Validate and strip chunk-extension (RFC 9112 §7.1.1, H-HCLI-2)
               $semicolon = strpos($chunkSizeHex, ';');
               if ($semicolon !== false) {
                  $extension = substr($chunkSizeHex, $semicolon);
                  $extensionLength = strlen($extension);

                  if (
                     strcspn($extension, self::EXTENSION_CTL) !== $extensionLength
                     || self::check($extension) === false
                  ) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }

                  // ! BWS may precede `;` (`1 ;foo=bar`); only trailing BWS is trimmed
                  $chunkSizeHex = rtrim(substr($chunkSizeHex, 0, $semicolon), self::BWS);
               }

               // ? RFC 9112 §7.1 — chunk-size = 1*HEXDIG (HCLI-19)
               if ($chunkSizeHex === '' || ctype_xdigit($chunkSizeHex) === false) {
                  $this->reset();

                  return [
                     'failed'   => true,
                     'status'   => 'Invalid Chunked Encoding',
                     'consumed' => $size,
                  ];
               }

               // ? Bound significant hex digits before `intval(..., 16)` so float overflow never occurs (HCLI-19)
               if (strlen($chunkSizeHex) > self::CHUNK_SIZE_DIGITS) {
                  $significant = ltrim($chunkSizeHex, '0');
                  if (strlen($significant) > self::CHUNK_SIZE_DIGITS) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Response Too Large',
                        'consumed' => $size,
                     ];
                  }

                  $chunkSize = $significant === '' ? 0 : intval($significant, 16);
               }
               else {
                  $chunkSize = intval($chunkSizeHex, 16);
               }

               // ? Terminal chunk (last-chunk: chunk-size = 0)
               if ($chunkSize === 0) {
                  if ($this->wireLimit > 0) {
                     $this->wireBytes += $lineWire;
                     if ($this->headBytes + $this->wireBytes > $this->wireLimit) {
                        $this->reset();

                        return [
                           'failed'   => true,
                           'status'   => 'Response Too Large',
                           'consumed' => $size,
                        ];
                     }
                  }
                  $this->state = self::READ_TRAILERS;
                  break;
               }

               // ? Loop-progress backstop
               if ($chunkSize <= 0) {
                  $this->reset();

                  return [
                     'failed'   => true,
                     'status'   => 'Invalid Chunked Encoding',
                     'consumed' => $size,
                  ];
               }

               // ? Cumulative wire-byte cap: fail fast as soon as a declared chunk
               //   header alone exceeds `$wireLimit`, before any stalling body bytes
               if ($this->wireLimit > 0) {
                  $this->wireBytes += $lineWire;
                  $remaining = $this->wireLimit - $this->headBytes - $this->wireBytes;
                  if ($remaining < 2 || $chunkSize > $remaining - 2) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Response Too Large',
                        'consumed' => $size,
                     ];
                  }
                  $this->wireBytes += $chunkSize + 2;
               }

               // ? Buffered mode: fail fast when a declared chunk would exceed maxSize (HCLI-11).
               //   Streaming mode delivers chunks incrementally and frees delivered bytes, so a
               //   single chunk larger than maxSize/watermark is allowed.
               if (
                  $this->streaming === false
                  && $this->maxSize > 0
                  && $chunkSize > $this->maxSize - $this->headBytes - $this->decodedBytes
               ) {
                  $this->reset();

                  return [
                     'failed'   => true,
                     'status'   => 'Response Too Large',
                     'consumed' => $size,
                  ];
               }

               // ?: Buffered fast path — complete chunk + trailing CRLF already present
               if ($this->streaming === false && $chunkSize + 2 <= $bufLen - $offset) {
                  if ($data[$offset + $chunkSize] !== "\r" || $data[$offset + $chunkSize + 1] !== "\n") {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }

                  $this->body .= substr($data, $offset, $chunkSize);
                  $offset += $chunkSize + 2;
                  $this->decodedBytes += $chunkSize;
                  break;
               }

               $this->chunkRemaining = $chunkSize;
               $this->state = self::READ_DATA;
               break;

            case self::READ_DATA:
               $available = $bufLen - $offset;
               if ($available === 0) {
                  $this->leftover = '';

                  return null; // Need more data
               }

               $take = min($available, $this->chunkRemaining);
               $slice = ($offset === 0 && $take === $bufLen) ? $data : substr($data, $offset, $take);
               $offset += $take;
               $this->chunkRemaining -= $take;
               $this->decodedBytes += $take;

               if ($this->streaming) {
                  $this->emitted = $this->emitted === '' ? $slice : "{$this->emitted}{$slice}";
               }
               else {
                  $this->body = $this->body === '' ? $slice : "{$this->body}{$slice}";
               }

               if ($this->chunkRemaining > 0) {
                  $this->leftover = '';

                  return null; // Need more bytes of the current chunk
               }

               $this->state = self::READ_CRLF;
               break;

            case self::READ_CRLF:
               $available = $bufLen - $offset;
               if ($available < 2) {
                  // ? A non-CR first octet can never complete the mandatory CRLF terminator
                  if ($available === 1 && $data[$offset] !== "\r") {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }

                  $this->leftover = $available === 0 ? '' : substr($data, $offset);

                  return null; // Need trailing CRLF
               }

               // ? RFC 9112 §7.1 — chunk-data must end with CRLF (HARDENIZE HCLI-1)
               if ($data[$offset] !== "\r" || $data[$offset + 1] !== "\n") {
                  $this->reset();

                  return [
                     'failed'   => true,
                     'status'   => 'Invalid Chunked Encoding',
                     'consumed' => $size,
                  ];
               }

               $offset += 2;
               $this->state = self::READ_SIZE;
               break;

            case self::READ_TRAILERS:
               $available = $bufLen - $offset;
               $trailers = [];
               $trailerBytes = 0;

               // ?: Fast path — empty trailer section (`0\r\n\r\n`)
               if ($available >= 2 && $data[$offset] === "\r" && $data[$offset + 1] === "\n") {
                  if ($this->wireLimit > 0 && $this->headBytes + $this->wireBytes + 2 > $this->wireLimit) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Response Too Large',
                        'consumed' => $size,
                     ];
                  }
                  $offset += 2;
               }
               else {
                  // ? A trailer section cannot open with bare LF or CR followed by non-LF
                  if (
                     ($available >= 1 && $data[$offset] === "\n")
                     || ($available >= 2 && $data[$offset] === "\r")
                  ) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }
                  if ($available < 2) {
                     $this->leftover = $available === 0 ? '' : substr($data, $offset);

                     return null;
                  }

                  $trailerEnd = strpos($data, "\r\n\r\n", $offset);
                  $trailerSpan = $trailerEnd === false ? $bufLen - $offset : $trailerEnd + 4 - $offset;
                  // ? The trailer section is capped like a response head (H-HCLI-1)
                  $sectionSpan = $trailerSpan + 2;
                  if ($sectionSpan > Decoder_::MAX_HEADER_BYTES) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }
                  // ? Enforce per-response byte cap on trailer sections too (HCLI-27 H1/H2 parity)
                  $used = $this->headBytes + ($this->streaming ? 0 : $this->decodedBytes);
                  if (
                     ($this->maxSize > 0 && $used + $trailerSpan > $this->maxSize)
                     || ($this->wireLimit > 0 && $this->headBytes + $this->wireBytes + $trailerSpan > $this->wireLimit)
                  ) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Response Too Large',
                        'consumed' => $size,
                     ];
                  }
                  if ($trailerEnd === false) {
                     // ? Bare LF or bare CR inside an unfinished trailer section can never be valid
                     $CRLFs = substr_count($data, "\r\n", $offset);
                     $CRs = substr_count($data, "\r", $offset);
                     if (
                        substr_count($data, "\n", $offset) !== $CRLFs
                        || $CRs > $CRLFs + ($data[$bufLen - 1] === "\r" ? 1 : 0)
                     ) {
                        $this->reset();

                        return [
                           'failed'   => true,
                           'status'   => 'Invalid Chunked Encoding',
                           'consumed' => $size,
                        ];
                     }

                     $this->leftover = $offset === 0 ? $data : substr($data, $offset);

                     return null; // Trailer section incomplete
                  }

                  $parsedTrailers = self::parse(substr($data, $offset, $trailerEnd - $offset));
                  if ($parsedTrailers === null) {
                     $this->reset();

                     return [
                        'failed'   => true,
                        'status'   => 'Invalid Chunked Encoding',
                        'consumed' => $size,
                     ];
                  }

                  $trailers = $parsedTrailers;
                  $trailerBytes = $trailerSpan;
                  $offset = $trailerEnd + 4;
               }

               $body = $this->body;
               $bodyLength = $this->decodedBytes;
               $leftover = $offset >= $bufLen ? '' : substr($data, $offset);

               // @ Reset parser state (keep `$this->emitted` and `$this->trailerBytes` for caller)
               $this->reset();
               $this->trailerBytes = $trailerBytes;

               return [
                  'complete'   => true,
                  'body'       => $body,
                  'bodyLength' => $bodyLength,
                  'consumed'   => $size,
                  'leftover'   => $leftover,
                  'trailers'   => $trailers,
               ];
         }
      }
   }

   /**
    * Hand over the body decoded so far and release the decoder's bytes — the
    * end of a chunked body that never completed in `decode()` (connection
    * close, timeout, abort, refusal): every complete chunk, plus the part of
    * the current chunk that arrived after a valid size line. Never the chunk
    * framing (HCLI-32).
    *
    * @return array{body: string} The decoded body bytes.
    */
   public function drain (): array
   {
      // !
      $body = $this->body;
      $data = $this->leftover;
      $state = $this->state;
      $this->reset();
      $this->emitted = '';

      // @ Undecoded initial buffer sitting in `READ_SIZE`: extract data after a valid size line
      if ($state === self::READ_SIZE && $data !== '') {
         $EOL = strpos($data, "\r\n");
         if ($EOL !== false) {
            $chunkSizeHex = substr($data, 0, $EOL);
            $validExt = true;
            $semicolon = strpos($chunkSizeHex, ';');
            if ($semicolon !== false) {
               $extension = substr($chunkSizeHex, $semicolon);
               $extensionLength = strlen($extension);
               $validExt = strcspn($extension, self::EXTENSION_CTL) === $extensionLength
                  && self::check($extension);
               $chunkSizeHex = rtrim(substr($chunkSizeHex, 0, $semicolon), self::BWS);
            }
            $significant = ltrim($chunkSizeHex, '0');
            if (
               $validExt
               && $chunkSizeHex !== ''
               && ctype_xdigit($chunkSizeHex)
               && $significant !== ''
               && strlen($significant) <= self::CHUNK_SIZE_DIGITS
            ) {
               $body .= substr($data, $EOL + 2, intval($significant, 16));
            }
         }
      }

      // :
      return [
         'body' => $body,
      ];
   }

   /**
    * Reset buffered body and parser cursor state.
    *
    * @return void
    */
   private function reset (): void
   {
      $this->body = '';
      $this->leftover = '';
      $this->state = self::READ_SIZE;
      $this->chunkRemaining = 0;
      $this->decodedBytes = 0;
      $this->wireBytes = 0;
   }

   /**
    * Check a chunk-extension region against RFC 9112 §7.1.1:
    * `*( BWS ";" BWS chunk-ext-name [ BWS "=" BWS chunk-ext-val ] )`,
    * mirroring `HTTP_Server_CLI\Decoders\Decoder_Chunked::check()` (H-HCLI-2).
    *
    * @param string $extension The region starting at the first `;`.
    */
   private static function check (string $extension): bool
   {
      // !
      $length = strlen($extension);
      $offset = 0;

      // @@ One iteration per `;`-introduced extension
      while ($offset < $length) {
         if ($extension[$offset] !== ';') {
            return false;
         }
         $offset++;
         $offset += strspn($extension, self::BWS, $offset);

         // ! chunk-ext-name = token
         $name = strspn($extension, self::TCHAR, $offset);
         if ($name === 0) {
            return false;
         }
         $offset += $name;

         // ! Peek past BWS — dangling BWS with nothing after it is invalid
         $spacing = strspn($extension, self::BWS, $offset);
         $next = $extension[$offset + $spacing] ?? '';

         if ($next === '') {
            return $spacing === 0;
         }
         if ($next === ';') {
            $offset += $spacing;
            continue;
         }
         if ($next !== '=') {
            return false;
         }

         $offset += $spacing + 1;
         $offset += strspn($extension, self::BWS, $offset);

         // # chunk-ext-val = quoted-string
         if (($extension[$offset] ?? '') === '"') {
            $offset++;
            $closed = false;

            while ($offset < $length) {
               $octet = $extension[$offset];

               if ($octet === '"') {
                  $closed = true;
                  $offset++;
                  break;
               }
               // ! quoted-pair
               if ($octet === '\\') {
                  if ($offset + 1 >= $length) {
                     return false;
                  }
                  $offset += 2;
                  continue;
               }

               $offset++;
            }

            if ($closed === false) {
               return false;
            }
         }
         // # chunk-ext-val = token
         else {
            $value = strspn($extension, self::TCHAR, $offset);
            if ($value === 0) {
               return false;
            }
            $offset += $value;
         }

         $spacing = strspn($extension, self::BWS, $offset);
         $next = $extension[$offset + $spacing] ?? '';

         if ($next === '') {
            return $spacing === 0;
         }
         if ($next !== ';') {
            return false;
         }
         $offset += $spacing;
      }

      // :
      return true;
   }

   /**
    * Parse and validate a chunked trailer section (RFC 9112 §7.1.2 / RFC 9110 §6.5).
    *
    * @param string $raw The trailer lines without the terminating blank line.
    *
    * @return null|array<string,string|array<int,string>> Validated lowercased trailer map, or null on syntax/policy error.
    */
   private static function parse (#[SensitiveParameter] string $raw): null|array
   {
      if ($raw === '') {
         return [];
      }

      // ? No bare CR or bare LF inside the trailer block
      $CRLFs = substr_count($raw, "\r\n");
      if (substr_count($raw, "\n") !== $CRLFs || substr_count($raw, "\r") !== $CRLFs) {
         return null;
      }

      $trailers = [];
      foreach (explode("\r\n", $raw) as $line) {
         $colon = strpos($line, ':');
         // ? Must be `token ":" OWS value OWS` (rejects empty names, whitespace before `:`, obs-fold)
         if ($colon === false || $colon === 0 || strspn($line, self::TCHAR, 0, $colon) !== $colon) {
            return null;
         }

         $name = strtolower(substr($line, 0, $colon));
         // ? Framing, routing and connection-specific fields are forbidden in trailers
         if (isSet(self::FORBIDDEN_TRAILERS[$name])) {
            return null;
         }

         $value = trim(substr($line, $colon + 1), self::BWS);
         // ? No C0/DEL control octets in trailer values (HTAB allowed)
         if (strcspn($value, self::EXTENSION_CTL) !== strlen($value)) {
            return null;
         }

         if (isSet($trailers[$name])) {
            if (is_string($trailers[$name])) {
               $trailers[$name] = [$trailers[$name]];
            }
            $trailers[$name][] = $value;
         }
         else {
            $trailers[$name] = $value;
         }
      }

      // :
      return $trailers;
   }
}
