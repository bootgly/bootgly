<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares;


use const E_WARNING;
use const PHP_INT_MAX;
use const ZLIB_ENCODING_DEFLATE;
use const ZLIB_ENCODING_GZIP;
use const ZLIB_FINISH;
use const ZLIB_NO_FLUSH;
use const ZLIB_STREAM_END;
use function count;
use function explode;
use function function_exists;
use function implode;
use function inflate_add;
use function inflate_get_read_len;
use function inflate_get_status;
use function inflate_init;
use function intdiv;
use function is_array;
use function is_finite;
use function is_int;
use function is_object;
use function is_string;
use function max;
use function method_exists;
use function min;
use function pcntl_async_signals;
use function pcntl_signal_dispatch;
use function property_exists;
use function restore_error_handler;
use function set_error_handler;
use function strlen;
use function strspn;
use function strtolower;
use function substr;
use function trim;
use Closure;
use InflateContext;
use InvalidArgumentException;
use LogicException;
use RuntimeException;

use Bootgly\API\Workables\Server\Middleware;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Bounded HTTP request `Content-Encoding` decompression middleware.
 *
 * Strictly parses RFC 9110 `Content-Encoding` lists, rejects malformed,
 * disallowed, or over-nested encodings (`415`), inflates `gzip`/`x-gzip` and
 * RFC 1950 `deflate` layers incrementally in bounded chunks (`ext-zlib` only),
 * enforces decompressed byte, expansion-ratio, and JSON structure budgets
 * (`413`), and rejects truncated, corrupt, or trailing-garbage streams (`400`).
 */
class Decompression implements Middleware
{
   // * Config
   public private(set) int $maxSize;
   public private(set) null|int|float $maxRatio;
   public private(set) int $maxLayers;
   /** @var array<int,string> */
   public private(set) array $encodings;

   // * Data
   // ...

   // * Metadata
   /** Maximum compressed bytes handed to one `inflate_add()` call. */
   private const int CHUNK_SIZE = 4096;
   /** Minimum compressed slice size to avoid CPU amplification on tiny caps. */
   private const int MIN_CHUNK_SIZE = 32;
   /** Conservative compressed-to-plain sizing divisor (DEFLATE max ~1032:1). */
   private const int EXPANSION_GUARD = 512;
   /** Maximum ignored empty list elements in `Content-Encoding` (RFC 9110 §5.6.1.2). */
   private const int MAX_EMPTY_ELEMENTS = 16;
   /** Maximum concatenated gzip members accepted in one `gzip` layer (RFC 1952). */
   private const int MAX_GZIP_MEMBERS = 16;
   /** Minimum framing slack above `maxSize` admitted as compressed input per layer. */
   private const int MIN_INPUT_OVERHEAD = 4096;
   /** Minimum negative-progress byte budget inside `inflate()` against empty-block/FNAME floods. */
   private const int MAX_OVERHEAD_FLOOR = 4096;
   /** Minimum output cap on an intermediate layer when `maxLayers > 1` is opted into. */
   private const int INTERMEDIATE_FLOOR = 4096;
   /** Maximum wire-relative expansion factor on intermediate layers that still wrap another codec. */
   private const int INTERMEDIATE_RATIO = 4;
   /** @var array<string,true> */
   private const array SUPPORTED_CODINGS = [
      'gzip' => true,
      'x-gzip' => true,
      'deflate' => true,
      'identity' => true,
   ];

   /** @var array<string,true> */
   private array $allowed;
   private string $advertised;
   private int $chunkSize;
   private int $maxInput;
   private int $maxOverhead;
   private int $explodeLimit;

   private static bool $probed = false;
   private static bool $asyncAvailable = false;
   private static bool $dispatchAvailable = false;
   private static null|Closure $Handler = null;


   /**
    * @param int $maxSize Maximum decompressed request body size in bytes (default: 1 MiB).
    * @param null|int|float $maxRatio Optional maximum expansion ratio (`decompressed / compressed`), or `null` to disable (default: `null`).
    * @param int $maxLayers Maximum chained `Content-Encoding` layers allowed (default: 1).
    * @param array<int|string,mixed> $encodings Allowed compression encodings (`gzip`, `deflate`; default: `['gzip', 'deflate']`). `identity` is always accepted as a pass-through (counted toward `$maxLayers`); passing `['identity']` disables all compression codings.
    *
    * @throws InvalidArgumentException When any limit or configured encoding is invalid or unsupported.
    * @throws RuntimeException When `ext-zlib` inflation primitives are unavailable.
    */
   public function __construct (
      int $maxSize = 1_048_576,
      null|int|float $maxRatio = null,
      int $maxLayers = 1,
      array $encodings = ['gzip', 'deflate']
   )
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException('Decompression: `maxSize` must be non-negative.');
      }
      if ($maxRatio !== null && (is_finite((float) $maxRatio) === false || $maxRatio <= 0)) {
         throw new InvalidArgumentException('Decompression: `maxRatio` must be null or a positive finite number.');
      }
      if ($maxLayers < 1) {
         throw new InvalidArgumentException('Decompression: `maxLayers` must be at least 1.');
      }
      if ($encodings === []) {
         throw new InvalidArgumentException('Decompression: `encodings` must contain at least one coding.');
      }

      // ? Validate and normalize allowed codings once at construction
      $allowed = [];
      $normalized = [];
      $needsZlib = false;
      foreach ($encodings as $encoding) {
         if (is_string($encoding) === false || $encoding === '') {
            throw new InvalidArgumentException('Decompression: each encoding must be a non-empty string.');
         }

         $coding = strtolower(trim($encoding, " \t"));
         if (isSet(self::SUPPORTED_CODINGS[$coding]) === false) {
            throw new InvalidArgumentException("Decompression: unsupported content coding '{$encoding}'.");
         }

         if ($coding === 'x-gzip') {
            $coding = 'gzip';
         }
         if ($coding === 'gzip' || $coding === 'deflate') {
            $needsZlib = true;
         }

         if (isSet($allowed[$coding]) === false) {
            $allowed[$coding] = true;
            $normalized[] = $coding;
         }
      }

      // ? Probe ext-zlib once at construction — zero function_exists() calls on the hot path
      if (
         $needsZlib
         && (
            function_exists('inflate_init') === false
            || function_exists('inflate_add') === false
            || function_exists('inflate_get_status') === false
            || function_exists('inflate_get_read_len') === false
         )
      ) {
         throw new RuntimeException('Decompression: ext-zlib incremental inflation functions are required.');
      }

      if (self::$probed === false) {
         self::probe();
      }

      // * Config
      $this->maxSize = $maxSize;
      $this->maxRatio = $maxRatio;
      $this->maxLayers = $maxLayers;
      $this->encodings = $normalized;

      // * Metadata
      $this->allowed = $allowed;
      $this->advertised = implode(', ', $normalized);
      $this->chunkSize = min(
         self::CHUNK_SIZE,
         max(
            self::MIN_CHUNK_SIZE,
            intdiv(max(1, $maxSize), self::EXPANSION_GUARD)
         )
      );
      $inputOverhead = max(self::MIN_INPUT_OVERHEAD, intdiv($maxSize, 64));
      $this->maxInput = $maxSize > PHP_INT_MAX - $inputOverhead
         ? PHP_INT_MAX
         : $maxSize + $inputOverhead;
      $this->maxOverhead = max(self::MAX_OVERHEAD_FLOOR, intdiv($maxSize, 64));
      $explodeMargin = self::MAX_EMPTY_ELEMENTS + 2;
      $this->explodeLimit = $maxLayers > PHP_INT_MAX - $explodeMargin
         ? PHP_INT_MAX
         : $maxLayers + $explodeMargin;
   }

   /**
    * @param Request $Request
    * @param Response $Response
    */
   public function process (object $Request, object $Response, Closure $next): object
   {
      // ? Fast path — zero cost when Content-Encoding is absent (also lets
      //   global Decompression middleware pass through `stream: true` routes
      //   such as gRPC streams carrying no HTTP `Content-Encoding`)
      $contentEncoding = $this->read($Request);
      if ($contentEncoding === null) {
         return $next($Request, $Response);
      }

      // @ Strictly parse RFC 9110 Content-Encoding coding chain BEFORE checking
      //   streamed mode so invalid codings return 415 and `identity`-only chains
      //   pass through cleanly on `stream: true` routes (e.g. gRPC).
      $codings = $this->parse($contentEncoding);
      if ($codings === null) {
         return $this->refuse($Response, 415);
      }

      $hasCompression = false;
      foreach ($codings as $coding) {
         if ($coding !== 'identity') {
            $hasCompression = true;
            break;
         }
      }

      // ? Identity-only chains carry no compression work
      if ($hasCompression === false) {
         $Request->Header->remove('Content-Encoding');

         return $next($Request, $Response);
      }

      if ($Request instanceof Request && $Request->Body->streamed) { // @phpstan-ignore instanceof.alwaysTrue (runtime accepts test doubles)
         throw new LogicException(
            'Decompression middleware cannot buffer a streamed HTTP/2 request; decode compression incrementally while reading $Request->Body->read().'
         );
      }

      $Body = $Request->Body;

      // ? multipart/form-data streams straight to Decoder_Downloading before
      //   middlewares run — fail closed rather than forwarding undecoded bytes
      if ($Body->streaming) {
         return $this->refuse($Response, 415);
      }

      $raw = $Body->raw;
      if ($raw === '') {
         // ?: HEAD without a request payload bypasses stream inflation; any other
         //    method declaring compression with an empty body is invalid (400)
         if ($Request->method === 'HEAD') {
            $Request->Header->remove('Content-Encoding');

            return $next($Request, $Response);
         }

         return $this->refuse($Response, 400);
      }

      // @ Decompress layers in reverse application order
      $result = $this->decompress($raw, $codings);
      if (is_int($result)) {
         return $this->refuse($Response, $result);
      }

      $length = strlen($result);

      // @ Publish decompressed body and synchronize request headers/state
      $Body->raw = $result;
      $Body->input = null;
      $Body->length = $length;
      $Body->downloaded = $length;
      $Request->fields = [];

      // ? Re-run JSON structural memory pricing over the decompressed payload
      //   (Encoder_/Decoder_HTTP2 ran check() on compressed bytes where json_validate() failed)
      if ($length > 0 && $this->verify($Request) === false) {
         $Body->raw = '';
         $Body->length = 0;
         $Body->downloaded = 0;

         return $this->refuse($Response, 413);
      }

      $Request->Header->remove('Content-Encoding');
      if ($Request->Header->get('Content-Length') !== null) {
         $Request->Header->remove('Content-Length');
         $Request->Header->append('Content-Length', (string) $length);
      }

      // :
      return $next($Request, $Response);
   }

   /**
    * Parse and validate a `Content-Encoding` field value per RFC 9110 §8.4.
    *
    * @return null|array<int,string> Ordered list of canonical codings, or `null` when malformed/disallowed/over-depth.
    */
   private function parse (string $header): null|array
   {
      $parts = explode(',', $header, $this->explodeLimit);
      if ($this->explodeLimit < PHP_INT_MAX && count($parts) >= $this->explodeLimit) {
         return null;
      }

      $codings = [];
      $emptyElements = 0;
      // @@
      foreach ($parts as $part) {
         $token = trim($part, " \t");
         if ($token === '') {
            if (++$emptyElements > self::MAX_EMPTY_ELEMENTS) {
               return null;
            }
            continue;
         }

         $coding = strtolower($token);
         // ? RFC 9110 §8.4: content-coding = token (1*tchar, no parameters)
         if (strspn($coding, Frame::TCHAR) !== strlen($coding)) {
            return null;
         }

         if ($coding === 'x-gzip') {
            $coding = 'gzip';
         }

         if ($coding !== 'identity' && isSet($this->allowed[$coding]) === false) {
            return null;
         }

         $codings[] = $coding;
         if (count($codings) > $this->maxLayers) {
            return null;
         }
      }

      // ?:
      return $codings === [] ? null : $codings;
   }

   /**
    * Decompress layered encodings in reverse application order.
    *
    * @param array<int,string> $codings
    *
    * @return string|int Decompressed payload, or HTTP refusal code (`400`/`413`).
    */
   private function decompress (string $payload, array $codings): string|int
   {
      $originalLength = strlen($payload);
      $ratioLimit = null;
      $limit = $this->maxSize;
      if ($this->maxRatio !== null) {
         $scaled = (float) $originalLength * (float) $this->maxRatio;
         $ratioLimit = max(0, $scaled >= (float) PHP_INT_MAX ? PHP_INT_MAX : (int) $scaled);
         $limit = min($limit, $ratioLimit);
      }

      $firstCompressed = 0;
      foreach ($codings as $index => $coding) {
         if ($coding !== 'identity') {
            $firstCompressed = $index;
            break;
         }
      }

      $current = $payload;
      // @@ Peel outer encoding first (RFC 9110 §8.4 reverse order)
      for ($i = count($codings) - 1; $i >= 0; $i--) {
         $coding = $codings[$i];
         if ($coding === 'identity') {
            continue;
         }

         // ? Intermediate empty payload cannot be valid gzip/deflate
         if ($current === '') {
            return 400;
         }

         $currentLength = strlen($current);
         // ? Reject oversized compressed layers in O(1) before invoking zlib
         if ($currentLength > $this->maxInput) {
            return 413;
         }

         // ? When multi-layer decoding is opted into (`maxLayers > 1`), bound intermediate
         //   expansion relative to wire length so chained layers cannot compound exponentially.
         //   Keep intermediate framing slack (`maxInput`) whenever `$ratioLimit` allows it so
         //   valid double-encoded incompressible/empty bodies whose decoded length fits maxSize pass.
         $layerLimit = $limit;
         if ($i > $firstCompressed) {
            $intermediateMax = $originalLength > intdiv(PHP_INT_MAX, self::INTERMEDIATE_RATIO)
               ? PHP_INT_MAX
               : max(self::INTERMEDIATE_FLOOR, $originalLength * self::INTERMEDIATE_RATIO);
            $intermediateCeiling = $ratioLimit === null
               ? $this->maxInput
               : min($this->maxInput, $ratioLimit);
            $layerLimit = min($intermediateCeiling, $intermediateMax);
         }

         $layerChunkSize = $layerLimit !== $this->maxSize
            ? min(
               self::CHUNK_SIZE,
               max(
                  self::MIN_CHUNK_SIZE,
                  intdiv(max(1, $layerLimit), self::EXPANSION_GUARD)
               )
            )
            : $this->chunkSize;

         $encoding = $coding === 'gzip'
            ? ZLIB_ENCODING_GZIP
            : ZLIB_ENCODING_DEFLATE;

         $inflated = $this->inflate($current, $encoding, $layerLimit, $layerChunkSize);
         if (is_int($inflated)) {
            return $inflated;
         }

         $current = $inflated;
      }

      // :
      return $current;
   }

   /**
    * Incrementally inflate one compressed layer in bounded slices.
    *
    * @return string|int Decompressed payload, or HTTP refusal code (`400`/`413`).
    */
   private function inflate (
      string $payload,
      int $encoding,
      int $limit,
      int $chunkSize
   ): string|int
   {
      $length = strlen($payload);
      $output = '';
      $outputSize = 0;
      $overhead = 0;
      $offset = 0;
      $members = 0;
      $maxMembers = $encoding === ZLIB_ENCODING_GZIP ? self::MAX_GZIP_MEMBERS : 1;

      // @@
      while ($offset < $length) {
         if (++$members > $maxMembers) {
            return 400;
         }

         $Context = inflate_init($encoding);
         if ($Context === false) {
            return 400;
         }

         $memberStart = $offset;
         $memberEnded = false;

         // @@ Feed bounded slices so one inflate_add() call never materializes an unbounded bomb
         while ($offset < $length) {
            $remaining = $length - $offset;
            $size = $remaining < $chunkSize ? $remaining : $chunkSize;
            $last = ($size === $remaining);
            $chunk = ($offset === 0 && $last)
               ? $payload
               : substr($payload, $offset, $size);

            $part = $this->feed($Context, $chunk, $last ? ZLIB_FINISH : ZLIB_NO_FLUSH);
            if ($part === false) {
               return 400;
            }

            $partSize = strlen($part);
            // ? Discard oversized part before appending to $output
            if ($partSize > $limit - $outputSize) {
               return 413;
            }
            if ($partSize > 0) {
               $output .= $part;
               $outputSize += $partSize;
            }

            // ! RFC 1951 §3.2.7 caps legal literal Huffman codes at 15 bits (1.875 < 2 B):
            //   crediting 2x emitted bytes eliminates false positives on skewed mixed blocks
            //   while leaving zero-output empty-block/FNAME floods at zero credit.
            $credit = $partSize > intdiv(PHP_INT_MAX, 2) ? PHP_INT_MAX : $partSize * 2;

            if (inflate_get_status($Context) === ZLIB_STREAM_END) {
               $read = inflate_get_read_len($Context);
               if ($read <= 0) {
                  return 400;
               }

               $consumed = ($memberStart + $read) - $offset;
               $overhead = max(0, $overhead + $consumed - $credit);
               if ($overhead > $this->maxOverhead) {
                  return 400;
               }

               $offset = $memberStart + $read;
               $memberEnded = true;
               break;
            }

            $overhead = max(0, $overhead + $size - $credit);
            if ($overhead > $this->maxOverhead) {
               return 400;
            }

            $offset += $size;
         }

         // ? Truncated stream (missing CRC32/ISIZE or Adler-32 trailer)
         if ($memberEnded === false) {
            return 400;
         }
      }

      // :
      return $output;
   }

   /**
    * Invoke `inflate_add()` with E_WARNING suppression and async-PCNTL protection.
    *
    * @throws LogicException When async PCNTL is active without `pcntl_signal_dispatch()`.
    */
   private function feed (InflateContext $Context, string $chunk, int $flush): string|false
   {
      $asyncEnabled = self::$asyncAvailable && pcntl_async_signals();
      if ($asyncEnabled && self::$dispatchAvailable === false) {
         throw new LogicException(
            'Async PCNTL requires pcntl_signal_dispatch'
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
    * Build the refusal Response for a rejected compressed request.
    *
    * @param Response $Response
    */
   private function refuse (object $Response, int $code): object
   {
      if ($code === 415) {
         $Response->Header->set('Accept-Encoding', $this->advertised);

         return $Response(code: 415, body: 'Unsupported Media Type');
      }

      if ($code === 413) {
         return $Response(code: 413, body: 'Content Too Large');
      }

      // :
      return $Response(code: 400, body: 'Bad Request');
   }

   /**
    * Read the raw `Content-Encoding` header without stripping empty values.
    */
   private function read (object $Request): null|string
   {
      if ($Request instanceof Request) {
         $headers = $Request->headers;
         if (isSet($headers['content-encoding']) === false) {
            return null;
         }

         $rawHeader = $headers['content-encoding'];

         return is_array($rawHeader)
            ? implode(',', $rawHeader)
            : (string) $rawHeader;
      }

      if (property_exists($Request, 'Header') && is_object($Request->Header) && method_exists($Request->Header, 'get')) {
         $value = $Request->Header->get('Content-Encoding');

         return is_string($value) ? $value : null;
      }

      return null;
   }

   /**
    * Re-check JSON decode memory budget when operating on a full Request instance.
    */
   private function verify (object $Request): bool
   {
      return $Request instanceof Request === false || $Request->check();
   }

   /**
    * Probe PCNTL capabilities and build the warning-suppression handler once.
    */
   private static function probe (): void
   {
      self::$probed = true;
      self::$asyncAvailable = function_exists('pcntl_async_signals');
      self::$dispatchAvailable = function_exists('pcntl_signal_dispatch');
      self::$Handler = static function (
         int $level,
         string $message,
         string $file,
         int $line
      ): bool {
         return $level === E_WARNING;
      };
   }
}
