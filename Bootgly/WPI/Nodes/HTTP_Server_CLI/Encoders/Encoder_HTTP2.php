<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Encoders;


use const PHP_INT_MAX;
use function explode;
use function fclose;
use function fopen;
use function fstat;
use function is_array;
use function is_int;
use function is_string;
use function ltrim;
use function pack;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;

use Bootgly\WPI\Endpoints\Servers\Ownership;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Errors;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * HTTP/2 response wire serializer (RFC 9113 §8.2).
 *
 * Not a dispatch encoder: routing and middleware stay on the canonical
 * `Encoder_`/`Encoder_Testing` pipeline. `Response\Raw::encode()` branches
 * here when the bound Request carries a stream id, so normal, testing and
 * deferred (Fiber) responses all serialize identically.
 *
 * Emits pending control frames + HEADERS(+CONTINUATION)(+DATA) as one
 * buffer — typically a single `fwrite` per response. Header blocks are
 * context-free (`HPACK::encode()` never touches the dynamic table), so the
 * previous block is replayed byte-identically while status/headers/length
 * are unchanged.
 */
final class Encoder_HTTP2
{
   // * Metadata
   // # Context-free header-block cache (single slot, per worker)
   private static int $cachedCode = 0;
   private static string $cachedHeader = '';
   private static null|int $cachedSize = null;
   private static string $cachedBlock = '';


   /**
    * Serialize a routed Response into HTTP/2 frames for `$Request->stream`.
    *
    * On a stream that is not sustained (SSE), a buffered body that fits the
    * connection and stream send windows, the peer frame size and one
    * `Decoder_HTTP2::DATA_BATCH` leaves with its HEADERS in one pass: one
    * DATA frame with END_STREAM. This one-frame lane
    * is `Decoder_HTTP2::drain()`'s single-frame case — the same octets, the
    * same window debits — without parking the body in the stream's backlog.
    * Its buffer reservation is still taken first, so a response refused
    * under pressure resets only its own stream. Any other body parks in the
    * backlog and drains under flow control.
    *
    * @param array<int, array<string, mixed>> $files Upload queue diverted from `$Package->uploading`.
    * @param int<0, max>|null $length
    * @param-out int<0, max> $length
    */
   public static function frame (
      Response $Response,
      int $code,
      Request $Request,
      array $files,
      Packages $Package,
      null|int &$length,
      null|Cancellation $Cancellation = null,
   ): string
   {
      // !
      $H2 = $Package->decoded;
      if ($H2 instanceof Decoder_HTTP2 === false) {
         $length = 0;
         return '';
      }

      $stream = $Request->stream;
      $Stream = $H2->Streams[$stream] ?? null;

      // @ Pending control frames always ride along (single fwrite)
      $outbox = $H2->outbox;
      $H2->outbox = '';

      // ? Stream already reset — the response has no destination
      if ($Stream === null) {
         $length = strlen($outbox);
         return $outbox;
      }

      // ! Body: buffered raw + queued upload segments. HTTP/2 must frame file
      //   responses itself; the HTTP/1.1 `uploading[]` writer bypasses h2 DATA.
      $body = $Response->Body->raw;
      $chunks = [];
      $queued = 0;
      if ($files !== []) {
         $queue = self::queue($files);
         if ($queue === null) {
            $code = 500;
            $body = '';
         }
         else {
            [$chunks, $queued] = $queue;
         }
      }

      $size = strlen($body) + $queued;

      // ? HEAD: full header block (with content-length), no DATA
      if ($Request->method === 'HEAD') {
         $body = '';
         $chunks = [];
      }

      // @ Header block — cache hit when status/header block/length repeat
      $Header = $Response->Header;
      $Header->build();
      if (
         self::$cachedBlock !== ''
         && self::$cachedCode === $code
         && self::$cachedHeader === $Header->raw
         && self::$cachedSize === $size
      ) {
         $block = self::$cachedBlock;
      }
      else {
         $block = self::compress($code, $Header->raw, $size);

         self::$cachedCode = $code;
         self::$cachedHeader = $Header->raw;
         self::$cachedSize = $size;
         self::$cachedBlock = $block;
      }

      // @ HEADERS (+CONTINUATION when the block exceeds the peer frame size)
      $limit = $H2->Remote->frame;
      $closing = ($body === '' && $chunks === []) ? HTTP2::FLAG_END_STREAM : 0;
      $frames = self::pack($stream, $block, $limit, $closing);

      // @ DATA — bounded by the connection + stream send windows.
      if ($body !== '' || $chunks !== []) {
         // ! Each held string at its allocator footprint
         $bytes = strlen($body);
         $retained = Buffers::weigh($bytes);
         foreach ($chunks as $chunk) {
            if (is_string($chunk['data'] ?? null)) {
               $retained += Buffers::weigh(strlen($chunk['data']));
            }
         }

         // ? Reserve before the Stream adopts the body/pad owners, on the
         //   stream's one token beside its admitted head (`Stream::$head`,
         //   saturated past PHP_INT_MAX). On connection or worker pressure
         //   only this newly-growing stream is reset; existing owners keep
         //   their ordered wire intact.
         $retained = $retained > PHP_INT_MAX - $Stream->head
            ? PHP_INT_MAX
            : $Stream->head + $retained;
         if ($H2->permit($Stream->Buffers, $retained) === false) {
            $Stream->close();
            unset($H2->Streams[$stream]);
            $H2->opened--;

            $frames .= Frame::pack(
               HTTP2::FRAME_RST_STREAM,
               0,
               $stream,
               pack('N', Errors::EnhanceYourCalm->value)
            );

            $raw = "{$outbox}{$frames}";
            $length = strlen($raw);
            return $raw;
         }

         // ? One-frame lane — drain()'s single-frame case: a raw body within
         //   both send windows, the peer frame size and one DATA batch
         //   (header included) is one DATA frame with END_STREAM. The
         //   reservation above stays until Stream::close() below releases it.
         if (
            $chunks === []
            && $Stream->sustained === false
            && $bytes <= $H2->window
            && $bytes <= $Stream->window
            && $bytes <= $limit
            && $bytes <= Decoder_HTTP2::DATA_BATCH - 9
         ) {
            $H2->window -= $bytes;
            $Stream->window -= $bytes;
            $frames .= Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, $body);
         }
         else {
            $Stream->backlog = $body;
            $Stream->chunks = $chunks;
            $Stream->chunk = 0;
            // ! Start the flow-control clock at the moment bytes are parked.
            //   drain() advances it on every real consumption; without this
            //   stamp it would still read 0 here and the stall deadline would
            //   treat a brand-new backlog as infinitely old.
            $Stream->drained = time();

            [$data, $done] = $H2->drain($Stream, $stream);
            $frames .= $data;

            if ($done === false) {
               $Stream->responded = true;

               $raw = "{$outbox}{$frames}";
               $length = strlen($raw);
               return $raw;
            }
         }
      }

      // @ Fully responded — normal stream release must not masquerade as
      //   transport cancellation. Keep the generation active until the caller
      //   completes cache preparation and commits its selected Response;
      //   failure/reset branches above deliberately retain teardown ownership.
      if ($Cancellation !== null) {
         Ownership::detach($Stream, $Cancellation);
      }

      // @ Fully responded — release the stream
      $Stream->close();
      unset($H2->Streams[$stream]);
      $H2->opened--;

      // :
      $raw = "{$outbox}{$frames}";
      $length = strlen($raw);
      return $raw;
   }

   /**
    * Pack one header block into HEADERS (+CONTINUATION when the block
    * exceeds `$limit`, the peer frame size). `$flags` (e.g. END_STREAM)
    * rides on the HEADERS frame; END_HEADERS lands on the last frame of
    * the sequence. Interim (1xx) and sustained-stream heads pass `0`.
    */
   public static function pack (int $stream, string $block, int $limit, int $flags = 0): string
   {
      // ?: Single HEADERS frame
      if (strlen($block) <= $limit) {
         return Frame::pack(
            HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | $flags, $stream, $block
         );
      }

      // @ HEADERS + CONTINUATION tail
      $frames = Frame::pack(
         HTTP2::FRAME_HEADERS, $flags, $stream, substr($block, 0, $limit)
      );
      $offset = $limit;
      $total = strlen($block);
      while ($offset < $total) {
         $chunk = substr($block, $offset, $limit);
         $offset += $limit;
         $frames .= Frame::pack(
            HTTP2::FRAME_CONTINUATION,
            $offset >= $total ? HTTP2::FLAG_END_HEADERS : 0,
            $stream,
            $chunk
         );
      }

      // :
      return $frames;
   }

   /**
    * Build a context-free HPACK block from the built header string.
    *
    * `:status` leads; names are lowercased; connection-specific fields are
    * stripped (RFC 9113 §8.2.2); `content-length` is appended from the body.
    */
   public static function compress (int $code, string $header, null|int $size): string
   {
      // !
      $fields = [
         [':status', (string) $code]
      ];

      // @@ One "Name: value" line per field (Set-Cookie repeats naturally)
      foreach (explode("\r\n", $header) as $line) {
         if ($line === '') {
            continue;
         }

         $mark = strpos($line, ':');
         if ($mark === false || $mark === 0) {
            continue;
         }

         $name = strtolower(substr($line, 0, $mark));
         // ? Connection-specific fields do not exist in HTTP/2
         if (
            $name === 'connection'
            || $name === 'keep-alive'
            || $name === 'proxy-connection'
            || $name === 'transfer-encoding'
            || $name === 'upgrade'
         ) {
            continue;
         }

         $fields[] = [$name, ltrim(substr($line, $mark + 1), " \t")];
      }

      if ($size !== null) {
         $fields[] = ['content-length', (string) $size];
      }

      // :
      return HPACK::encode($fields);
   }

   /**
    * Normalize queued upload file parts into streamable DATA segments.
    *
    * @param array<int, array<string, mixed>> $files
    *
    * @return null|array{0: array<int, array<string, mixed>>, 1: int}
    */
   protected static function queue (array $files): null|array
   {
      $chunks = [];
      $size = 0;

      // @@
      foreach ($files as $queued) {
         $file = $queued['file'] ?? null;
         $identity = $queued['identity'] ?? null;
         if (
            is_string($file) === false
            || $file === ''
            || ! is_array($identity)
            || ! is_int($identity['device'] ?? null)
            || ! is_int($identity['inode'] ?? null)
            || ! is_int($identity['mode'] ?? null)
            || ! is_int($identity['size'] ?? null)
            || ! is_int($identity['modified'] ?? null)
            || ! is_int($identity['changed'] ?? null)
         ) {
            return null;
         }

         $Handler = @fopen($file, 'rb');
         if ($Handler === false) {
            return null;
         }
         try {
            $state = @fstat($Handler);
         }
         finally {
            @fclose($Handler);
         }
         if (
            $state === false
            || $state['dev'] !== $identity['device']
            || $state['ino'] !== $identity['inode']
            || $state['mode'] !== $identity['mode']
            || $state['size'] !== $identity['size']
            || $state['mtime'] !== $identity['modified']
            || $state['ctime'] !== $identity['changed']
         ) {
            return null;
         }
         $fileSize = $identity['size'];

         $parts = is_array($queued['parts'] ?? null) ? $queued['parts'] : [];
         $pads = is_array($queued['pads'] ?? null) ? $queued['pads'] : [];

         foreach ($parts as $index => $part) {
            if (is_array($part) === false) {
               continue;
            }
            $offset = $part['offset'] ?? null;
            $bytes = $part['length'] ?? null;
            if (
               is_int($offset) === false
               || is_int($bytes) === false
               || $offset < 0
               || $bytes < 1
               || $offset > $fileSize
               || $bytes > $fileSize - $offset
            ) {
               continue;
            }

            $pad = $pads[$index] ?? null;
            if (is_array($pad)) {
               $prepend = $pad['prepend'] ?? '';
               if (is_string($prepend) && $prepend !== '') {
                  $chunks[] = ['data' => $prepend, 'position' => 0];
                  $size += strlen($prepend);
               }
            }

            $chunks[] = [
               'file' => $file,
               'offset' => $offset,
               'length' => $bytes,
               'position' => 0,
               // ! Reopen identity: flow-control callbacks never retain the
               //   descriptor, so pathname replacement is rejected before a
               //   later file read continues.
               'identity' => $identity,
            ];
            $size += $bytes;

            if (is_array($pad)) {
               $append = $pad['append'] ?? '';
               if (is_string($append) && $append !== '') {
                  $chunks[] = ['data' => $append, 'position' => 0];
                  $size += strlen($append);
               }
            }
         }
      }

      // :
      return [$chunks, $size];
   }
}
