<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


use const E_WARNING;
use const PHP_INT_MAX;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_FINISH;
use const ZLIB_NO_FLUSH;
use const ZLIB_STREAM_END;
use function function_exists;
use function gzencode;
use function inflate_add;
use function inflate_get_read_len;
use function inflate_get_status;
use function inflate_init;
use function intdiv;
use function max;
use function min;
use function ord;
use function pack;
use function pcntl_async_signals;
use function pcntl_signal_dispatch;
use function restore_error_handler;
use function set_error_handler;
use function str_starts_with;
use function strlen;
use function strpbrk;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function trim;
use Closure;
use InflateContext;
use InvalidArgumentException;
use LogicException;
use SensitiveParameter;


/**
 * gRPC 5-byte Length-Prefixed-Message (LPM) wire framing codec, streaming
 * incremental frame extractor, content-type matcher and bounded gzip codec.
 *
 * Uncompressed framing (`flag === 0`) requires zero PHP extensions and works
 * identically under `php -n`. Optional `gzip` compression (`flag === 1`) uses
 * incremental `inflate_init()` / `inflate_add()` over bounded slices with hard
 * output-byte, multi-member and overhead budgets to defeat decompression bombs
 * without allocating unbounded memory.
 */
final class Wire
{
   /** Default maximum message payload size in bytes (4 MiB). */
   public const int DEFAULT_MAX_SIZE = 4_194_304;
   /** Fixed LPM frame prefix length in bytes (1 flag byte + 4-byte uint32 length). */
   public const int HEADER_SIZE = 5;
   /** Base gRPC media type. */
   public const string CONTENT_TYPE = 'application/grpc';
   /** Identity (uncompressed) `grpc-encoding` token. */
   public const string ENCODING_IDENTITY = 'identity';
   /** Gzip `grpc-encoding` token. */
   public const string ENCODING_GZIP = 'gzip';

   /** Maximum 32-bit unsigned payload length representable in a 4-byte LPM header. */
   private const int MAX_FRAME_LENGTH = 0xFFFFFFFF;
   /** Minimum consumed bytes before cursor-mode `extract()` compacts `$buffer`. */
   private const int COMPACT_THRESHOLD = 65_536;
   /** Maximum compressed slice handed to one `inflate_add()` call. */
   private const int CHUNK_SIZE = 4096;
   /** Minimum compressed slice size to avoid CPU amplification on tiny caps. */
   private const int MIN_CHUNK_SIZE = 32;
   /** Conservative DEFLATE expansion guard divisor (theoretical max ~1032:1). */
   private const int EXPANSION_GUARD = 512;
   /** Maximum concatenated RFC 1952 gzip members accepted in one frame. */
   private const int MAX_GZIP_MEMBERS = 16;
   /** Minimum negative-progress overhead budget against empty-block / FNAME floods. */
   private const int MAX_OVERHEAD_FLOOR = 4096;
   /** Lowercase RFC 9110 `tchar` alphabet for `application/grpc+<subtype>` suffix validation. */
   private const string TCHAR_LOWER = '!#$%&\'*+-.^_`|~0123456789abcdefghijklmnopqrstuvwxyz';

   // * Metadata
   private static bool $probed = false;
   private static bool $hasGzencode = false;
   private static bool $hasInflate = false;
   private static bool $asyncAvailable = false;
   private static bool $dispatchAvailable = false;
   private static null|Closure $Handler = null;


   /**
    * Pack one serialized Protobuf payload into a 5-byte LPM wire frame.
    *
    * Enforces `$maxSize` on both the uncompressed payload and (when
    * compressed) the compressed wire payload.
    *
    * @param string $payload Serialized message bytes.
    * @param bool $compressed Whether to compress the message (`flag = 1`).
    * @param int $maxSize Maximum permitted payload size in bytes (`>= 0`).
    * @param null|string $encoding Wire `grpc-encoding` when `$compressed` is `true` (`'gzip'`).
    *
    * @return string Complete LPM wire frame (`flag || uint32be(len) || body`).
    *
    * @throws InvalidArgumentException When `$maxSize` is negative.
    * @throws Status With `ResourceExhausted`, `Unimplemented` or `Internal` on limit/encoding failures.
    */
   public static function pack (
      #[SensitiveParameter] string $payload,
      bool $compressed = false,
      int $maxSize = self::DEFAULT_MAX_SIZE,
      null|string $encoding = null,
   ): string
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException("gRPC maxSize cannot be negative ({$maxSize}).");
      }

      $length = strlen($payload);
      if ($length > $maxSize || $length > self::MAX_FRAME_LENGTH) {
         throw new Status(
            Codes::ResourceExhausted,
            "gRPC outbound message size {$length} exceeds limit {$maxSize}."
         );
      }

      // ? Fast path — uncompressed LPM frame (zero extra allocations)
      if ($compressed === false) {
         $prefix = pack('N', $length);

         return "\x00{$prefix}{$payload}";
      }

      // ? Compressed path requires an explicit supported encoding
      if ($encoding !== self::ENCODING_GZIP) {
         $label = $encoding ?? 'none';

         throw new Status(
            Codes::Unimplemented,
            "Unsupported gRPC compression encoding '{$label}'."
         );
      }

      if (self::$probed === false) {
         self::probe();
      }
      if (self::$hasGzencode === false) {
         throw new Status(
            Codes::Unimplemented,
            'gRPC gzip compression requires ext-zlib.'
         );
      }

      $body = gzencode($payload);
      if ($body === false) {
         throw new Status(
            Codes::Internal,
            'Failed to gzip-compress gRPC message payload.'
         );
      }

      $compressedLength = strlen($body);
      if ($compressedLength > $maxSize || $compressedLength > self::MAX_FRAME_LENGTH) {
         throw new Status(
            Codes::ResourceExhausted,
            "gRPC compressed outbound message size {$compressedLength} exceeds limit {$maxSize}."
         );
      }

      $prefix = pack('N', $compressedLength);

      // :
      return "\x01{$prefix}{$body}";
   }

   /**
    * Unpack exactly one complete 5-byte LPM wire frame (buffered unary path).
    *
    * @param string $frame Complete single LPM wire frame.
    * @param int $maxSize Maximum permitted wire and decompressed message size in bytes (`>= 0`).
    * @param null|string $encoding Negotiated `grpc-encoding` header value (required when `flag === 1`).
    *
    * @return string Decoded (and decompressed if flagged) message payload.
    *
    * @throws InvalidArgumentException When `$maxSize` is negative.
    * @throws Status With `Internal`, `ResourceExhausted` or `Unimplemented` on framing/codec errors.
    */
   public static function unpack (
      #[SensitiveParameter] string $frame,
      int $maxSize = self::DEFAULT_MAX_SIZE,
      null|string $encoding = null,
   ): string
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException("gRPC maxSize cannot be negative ({$maxSize}).");
      }

      $frameLength = strlen($frame);
      if ($frameLength < self::HEADER_SIZE) {
         throw new Status(
            Codes::Internal,
            'Incomplete gRPC length-prefixed frame header.'
         );
      }

      $flag = ord($frame[0]);
      if ($flag !== 0 && $flag !== 1) {
         throw new Status(
            Codes::Internal,
            "Invalid gRPC compression flag {$flag}."
         );
      }

      $length = (ord($frame[1]) << 24)
         | (ord($frame[2]) << 16)
         | (ord($frame[3]) << 8)
         | ord($frame[4]);

      if ($length > $maxSize) {
         throw new Status(
            Codes::ResourceExhausted,
            "gRPC inbound message size {$length} exceeds limit {$maxSize}."
         );
      }

      if ($frameLength - self::HEADER_SIZE !== $length) {
         throw new Status(
            Codes::Internal,
            'gRPC frame length does not match declared LPM payload size.'
         );
      }

      // ? Fast path — uncompressed message payload
      if ($flag === 0) {
         return $length === 0 ? '' : substr($frame, self::HEADER_SIZE);
      }

      // @ Compressed message payload
      if ($encoding === null || $encoding === self::ENCODING_IDENTITY) {
         throw new Status(
            Codes::Internal,
            'Received compressed gRPC message without a negotiated compression encoding.'
         );
      }
      if ($encoding !== self::ENCODING_GZIP) {
         throw new Status(
            Codes::Unimplemented,
            "Unsupported gRPC compression encoding '{$encoding}'."
         );
      }

      if ($length === 0) {
         throw new Status(
            Codes::Internal,
            'Compressed gRPC message payload is empty.'
         );
      }

      // :
      return self::inflate(substr($frame, self::HEADER_SIZE), $maxSize);
   }

   /**
    * Incrementally extract one complete LPM frame from a streaming byte buffer.
    *
    * Fails fast as soon as the 5-byte header declares an invalid flag (`> 1`)
    * or a length exceeding `$maxSize`, even before the payload bytes arrive.
    * Leaves `$buffer` (and `$offset`, when used) untouched and returns `null`
    * when more bytes are needed.
    *
    * Pass an initialized cursor (`$offset = 0`) for amortized O(N) draining of
    * coalesced multi-frame buffers: `$offset` advances in place without slicing
    * per frame and compacts `$buffer` once consumed bytes reach 64 KiB and at
    * least half the buffer (or resets both to `''`/`0` when fully drained).
    *
    * @param string $buffer Mutable inbound stream buffer (consumed in place on extraction).
    * @param int $maxSize Maximum permitted wire and decompressed message size in bytes (`>= 0`).
    * @param null|string $encoding Negotiated `grpc-encoding` header value (required when `flag === 1`).
    * @param null|int $offset Optional read cursor for amortized O(N) extraction (`null` = legacy slice mode).
    *
    * @return null|string Decoded payload when a complete frame is available, or `null` when incomplete.
    *
    * @throws InvalidArgumentException When `$maxSize` is negative or `$offset` is out of bounds.
    * @throws Status With `Internal`, `ResourceExhausted` or `Unimplemented` on framing/codec errors.
    */
   public static function extract (
      #[SensitiveParameter] string &$buffer,
      int $maxSize = self::DEFAULT_MAX_SIZE,
      null|string $encoding = null,
      null|int &$offset = null,
   ): null|string
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException("gRPC maxSize cannot be negative ({$maxSize}).");
      }

      $available = strlen($buffer);
      $cursor = $offset !== null;
      $pos = $offset ?? 0;
      if ($pos < 0 || $pos > $available) {
         throw new InvalidArgumentException("gRPC extract offset {$pos} is out of bounds for buffer length {$available}.");
      }

      $remaining = $available - $pos;
      if ($remaining < self::HEADER_SIZE) {
         return null;
      }

      $flag = ord($buffer[$pos]);
      if ($flag !== 0 && $flag !== 1) {
         throw new Status(
            Codes::Internal,
            "Invalid gRPC compression flag {$flag}."
         );
      }

      $length = (ord($buffer[$pos + 1]) << 24)
         | (ord($buffer[$pos + 2]) << 16)
         | (ord($buffer[$pos + 3]) << 8)
         | ord($buffer[$pos + 4]);

      // ? Fail fast on declared oversize before waiting for payload bytes
      if ($length > $maxSize) {
         throw new Status(
            Codes::ResourceExhausted,
            "gRPC inbound message size {$length} exceeds limit {$maxSize}."
         );
      }

      $total = self::HEADER_SIZE + $length;
      if ($remaining < $total) {
         return null;
      }

      $payload = $length === 0 ? '' : substr($buffer, $pos + self::HEADER_SIZE, $length);
      $next = $pos + $total;

      if ($cursor) {
         if ($next === $available) {
            $buffer = '';
            $offset = 0;
         }
         else if ($next >= self::COMPACT_THRESHOLD && $next >= ($available >> 1)) {
            $buffer = substr($buffer, $next);
            $offset = 0;
         }
         else {
            $offset = $next;
         }
      }
      else {
         // ! Fast empty reset when the frame consumed the entire buffer
         $buffer = $next === $available ? '' : substr($buffer, $next);
      }

      if ($flag === 0) {
         return $payload;
      }

      if ($encoding === null || $encoding === self::ENCODING_IDENTITY) {
         throw new Status(
            Codes::Internal,
            'Received compressed gRPC message without a negotiated compression encoding.'
         );
      }
      if ($encoding !== self::ENCODING_GZIP) {
         throw new Status(
            Codes::Unimplemented,
            "Unsupported gRPC compression encoding '{$encoding}'."
         );
      }
      if ($payload === '') {
         throw new Status(
            Codes::Internal,
            'Compressed gRPC message payload is empty.'
         );
      }

      // :
      return self::inflate($payload, $maxSize);
   }

   /**
    * Test whether an HTTP `Content-Type` header identifies a gRPC request or
    * response (`application/grpc`, `application/grpc+proto`, `application/grpc+*`,
    * case-insensitive media type, optional `; ...` parameters).
    *
    * @param string $contentType Raw `Content-Type` header value.
    *
    * @return bool
    */
   public static function accept (string $contentType): bool
   {
      if ($contentType === '' || strpbrk($contentType, "\r\n\0") !== false) {
         return false;
      }

      $semicolon = strpos($contentType, ';');
      $media = $semicolon === false ? $contentType : substr($contentType, 0, $semicolon);
      $media = strtolower(trim($media, " \t"));

      if ($media === self::CONTENT_TYPE) {
         return true;
      }

      if (str_starts_with($media, 'application/grpc+') === false) {
         return false;
      }

      $suffix = substr($media, 17);

      // :
      return $suffix !== '' && strspn($suffix, self::TCHAR_LOWER) === strlen($suffix);
   }

   /**
    * Incrementally inflate a gzip-compressed gRPC frame payload in bounded
    * slices with strict output-byte, member-count and overhead budgets.
    *
    * @throws Status With `Unimplemented`, `ResourceExhausted` or `Internal`.
    */
   private static function inflate (#[SensitiveParameter] string $payload, int $maxSize): string
   {
      if (self::$probed === false) {
         self::probe();
      }
      if (self::$hasInflate === false) {
         throw new Status(
            Codes::Unimplemented,
            'gRPC gzip decompression requires ext-zlib.'
         );
      }

      $length = strlen($payload);
      $chunkSize = min(
         self::CHUNK_SIZE,
         max(
            self::MIN_CHUNK_SIZE,
            intdiv(max(1, $maxSize), self::EXPANSION_GUARD)
         )
      );
      $maxOverhead = max(self::MAX_OVERHEAD_FLOOR, intdiv($maxSize, 64));

      $output = '';
      $outputSize = 0;
      $overhead = 0;
      $offset = 0;
      $members = 0;

      // @@ Support RFC 1952 concatenated gzip members up to MAX_GZIP_MEMBERS
      while ($offset < $length) {
         if (++$members > self::MAX_GZIP_MEMBERS) {
            throw new Status(
               Codes::Internal,
               'Compressed gRPC payload exceeded maximum gzip member count.'
            );
         }

         $Context = inflate_init(ZLIB_ENCODING_GZIP);
         if ($Context === false) {
            throw new Status(
               Codes::Internal,
               'Failed to initialize gzip inflation context.'
            );
         }

         $memberStart = $offset;
         $memberEnded = false;

         // @@ Feed bounded slices so a single inflate_add() call never materializes an unbounded bomb
         while ($offset < $length) {
            $remaining = $length - $offset;
            $size = $remaining < $chunkSize ? $remaining : $chunkSize;
            $last = ($size === $remaining);
            $chunk = ($offset === 0 && $last)
               ? $payload
               : substr($payload, $offset, $size);

            $part = self::feed($Context, $chunk, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            if ($part === false) {
               throw new Status(
                  Codes::Internal,
                  'Corrupt gzip payload in gRPC message frame.'
               );
            }

            $partSize = strlen($part);
            // ? Abort before appending if decompressed bytes would breach $maxSize
            if ($partSize > $maxSize - $outputSize) {
               throw new Status(
                  Codes::ResourceExhausted,
                  "Decompressed gRPC message exceeds limit {$maxSize}."
               );
            }
            if ($partSize > 0) {
               $output .= $part;
               $outputSize += $partSize;
            }

            // ! Credit 2x emitted bytes (RFC 1951 max Huffman code 15 bits < 2 B)
            //   while bounding zero-output empty-block / FNAME overhead floods
            $credit = $partSize > intdiv(PHP_INT_MAX, 2) ? PHP_INT_MAX : $partSize * 2;

            if (inflate_get_status($Context) === ZLIB_STREAM_END) {
               $read = inflate_get_read_len($Context);
               if ($read <= 0) {
                  throw new Status(
                     Codes::Internal,
                     'Corrupt gzip member length in gRPC message frame.'
                  );
               }

               $consumed = ($memberStart + $read) - $offset;
               $overhead = max(0, $overhead + $consumed - $credit);
               if ($overhead > $maxOverhead) {
                  throw new Status(
                     Codes::Internal,
                     'Compressed gRPC payload exceeded inflation overhead budget.'
                  );
               }

               $offset = $memberStart + $read;
               $memberEnded = true;
               break;
            }

            $overhead = max(0, $overhead + $size - $credit);
            if ($overhead > $maxOverhead) {
               throw new Status(
                  Codes::Internal,
                  'Compressed gRPC payload exceeded inflation overhead budget.'
               );
            }

            $offset += $size;
         }

         // ? Truncated gzip stream (missing CRC32/ISIZE trailer)
         if ($memberEnded === false) {
            throw new Status(
               Codes::Internal,
               'Truncated gzip payload in gRPC message frame.'
            );
         }
      }

      // :
      return $output;
   }

   /**
    * Invoke `inflate_add()` with `E_WARNING` suppression and async-PCNTL
    * protection.
    *
    * @throws LogicException When async PCNTL is active without `pcntl_signal_dispatch()`.
    */
   private static function feed (InflateContext $Context, #[SensitiveParameter] string $chunk, int $flush): string|false
   {
      $asyncEnabled = self::$asyncAvailable && pcntl_async_signals();
      if ($asyncEnabled && self::$dispatchAvailable === false) {
         throw new LogicException(
            'Async PCNTL requires pcntl_signal_dispatch.'
         );
      }

      $asyncSignals = $asyncEnabled
         ? pcntl_async_signals(false)
         : false;
      try {
         set_error_handler(self::$Handler, E_WARNING);
         try {
            $part = inflate_add($Context, $chunk, $flush);
         }
         finally {
            restore_error_handler();
         }
      }
      finally {
         if ($asyncSignals) {
            pcntl_async_signals(true);
            pcntl_signal_dispatch();
         }
      }

      // :
      return $part;
   }

   /**
    * Probe optional `ext-zlib` and `ext-pcntl` capabilities once.
    */
   private static function probe (): void
   {
      self::$probed = true;
      self::$hasGzencode = function_exists('gzencode');
      self::$hasInflate = function_exists('inflate_init')
         && function_exists('inflate_add')
         && function_exists('inflate_get_status')
         && function_exists('inflate_get_read_len');
      self::$asyncAvailable = function_exists('pcntl_async_signals');
      self::$dispatchAvailable = function_exists('pcntl_signal_dispatch');
      self::$Handler = static function (
         int $level,
         string $message,
         string $file,
         int $line,
      ): bool {
         return $level === E_WARNING;
      };
   }
}
