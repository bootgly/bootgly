<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP2\HPACK;


use function array_key_first;
use function chr;
use function count;
use function explode;
use function ltrim;
use function min;
use function pack;
use function str_contains;
use function str_ends_with;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function time;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Per-connection outbound HPACK dynamic table encoder (RFC 7541).
 *
 * Lazily allocated on active HTTP/2 connections whose peer permits a non-zero
 * `SETTINGS_HEADER_TABLE_SIZE`. Enforces:
 * - strict safe low-cardinality allowlist for incremental indexing (immune to
 *   CRIME/BREACH secret compression and high-cardinality table thrashing);
 * - Never-Indexed literals (`0x10..0x1f`, RFC 7541 §6.2.3 / §7.1.3) for
 *   credential/sensitive fields and `*-bin` metadata;
 * - hard local ceiling (`MAX_SIZE = 2048`) independent of oversized peer
 *   `SETTINGS_HEADER_TABLE_SIZE` advertisements (comfortably retains security
 *   headers plus multi-asset responses without eviction thrash while bounding
 *   `Date`-rollover heap to a single insertion-ordered `$index` map);
 * - exact RFC 7541 §4.2 / §6.3 Dynamic Table Size Update sequencing (including
 *   interval minimum + final target when multiple SETTINGS arrive between
 *   header blocks);
 * - lazy-armed 1-slot primary + byte-bounded freeze-when-full secondary output
 *   memos for O(1) single-route and multi-route steady-state response framing.
 *
 * @internal
 */
final class Table
{
   use Redactable;


   /**
    * Hard upper ceiling (in RFC 7541 §4.1 octets) of our encoder's dynamic
    * table. Peer advertisements above this value are clamped so a peer cannot
    * force unbounded per-connection heap retention while leaving ample headroom
    * for `SecureHeaders` + multi-asset responses (~1.1 KiB) without eviction.
    */
   public const int MAX_SIZE = 2048;

   /**
    * Full-match static table pairs (RFC 7541 Appendix A),
    * `"name\x00value"` => static index.
    *
    * @var array<string, int>
    */
   public const array PAIRS = [
      ":method\x00GET" => 2,
      ":method\x00POST" => 3,
      ":path\x00/" => 4,
      ":path\x00/index.html" => 5,
      ":scheme\x00http" => 6,
      ":scheme\x00https" => 7,
      ":status\x00200" => 8,
      ":status\x00204" => 9,
      ":status\x00206" => 10,
      ":status\x00304" => 11,
      ":status\x00400" => 12,
      ":status\x00404" => 13,
      ":status\x00500" => 14,
      "accept-encoding\x00gzip, deflate" => 16
   ];
   /**
    * Name-match static table map (RFC 7541 Appendix A),
    * lowercase name => first static index (1..61).
    *
    * @var array<string, int>
    */
   public const array NAMES = [
      ':authority' => 1,
      ':method' => 2,
      ':path' => 4,
      ':scheme' => 6,
      ':status' => 8,
      'accept-charset' => 15,
      'accept-encoding' => 16,
      'accept-language' => 17,
      'accept-ranges' => 18,
      'accept' => 19,
      'access-control-allow-origin' => 20,
      'age' => 21,
      'allow' => 22,
      'authorization' => 23,
      'cache-control' => 24,
      'content-disposition' => 25,
      'content-encoding' => 26,
      'content-language' => 27,
      'content-length' => 28,
      'content-location' => 29,
      'content-range' => 30,
      'content-type' => 31,
      'cookie' => 32,
      'date' => 33,
      'etag' => 34,
      'expect' => 35,
      'expires' => 36,
      'from' => 37,
      'host' => 38,
      'if-match' => 39,
      'if-modified-since' => 40,
      'if-none-match' => 41,
      'if-range' => 42,
      'if-unmodified-since' => 43,
      'last-modified' => 44,
      'link' => 45,
      'location' => 46,
      'max-forwards' => 47,
      'proxy-authenticate' => 48,
      'proxy-authorization' => 49,
      'range' => 50,
      'referer' => 51,
      'refresh' => 52,
      'retry-after' => 53,
      'server' => 54,
      'set-cookie' => 55,
      'strict-transport-security' => 56,
      'transfer-encoding' => 57,
      'user-agent' => 58,
      'vary' => 59,
      'via' => 60,
      'www-authenticate' => 61
   ];
   /**
    * Credential/sensitive response fields emitted as Never-Indexed literals
    * (`0x10..0x1f`, RFC 7541 §6.2.3 / §7.1.3). Superset of `HTTP::SECRET_HEADERS`.
    *
    * @var array<string, true>
    */
   public const array SENSITIVE = [
      'authorization' => true,
      'cookie' => true,
      'mcp-session-id' => true,
      'proxy-authenticate' => true,
      'proxy-authorization' => true,
      'set-cookie' => true,
      'www-authenticate' => true,
      'x-amz-security-token' => true,
      'x-api-key' => true,
      'x-auth-token' => true,
      'x-csrf-token' => true,
      'x-xsrf-token' => true
   ];

   // @ Maximum field value length eligible for dynamic indexing (anti-thrash)
   private const int MAX_VALUE_LENGTH = 128;
   // @ Canonical unary gRPC OK trailer RFC size: strlen('grpc-status') + strlen('0') + 32 = 44
   private const int GRPC_OK_SIZE = 44;
   private const string GRPC_OK_KEY = "grpc-status\x000";
   private const string GRPC_OK_LITERAL = "\x00\x0bgrpc-status\x010";
   private const string GRPC_OK_INDEXED = "\x40\x0bgrpc-status\x010";
   private const int FRAME_HEADERS = 0x01;
   private const int FLAG_END_HEADERS = 0x04;
   private const int COMPILED_CACHE_LIMIT = 128;
   // @ Strict per-connection memo bounds: the primary 1-slot memo accepts any
   //   cacheable response header up to 2,048 B (matching `Encoder_HTTP2`'s gate),
   //   reuses refcounted `$header`/`$cacheKey` strings from `$compiledMap`, and
   //   omits the duplicate `$memoBlock` buffer when `strlen($base) > 512`.
   //   Demotion into `$memoExtra` is unconditionally bounded by `<= 16` entries
   //   and `<= 2,560 B` of combined `strlen($key) + strlen($base)` bytes (never
   //   treating `$compiledMap` membership as a zero-cost sharing oracle), and
   //   any primary whose `strlen($header) + strlen($base) > 2,560 B` clears
   //   `$memoExtra` so worst-case per-connection heap stays strictly bounded
   //   while `~700 B` multi-route CSP, 6-asset `SecureHeaders`, and 16+ short
   //   ETag workloads achieve 100% O(1) memo hit rates.
   private const int MAX_PRIMARY_HEADER = 2048;
   private const int MEMO_BLOCK_LIMIT = 512;
   private const int MEMO_EXTRA_LIMIT = 16;
   private const int MEMO_EXTRA_BYTES = 2560;

   // @ Strict safe low-cardinality allowlist for dynamic table insertion.
   //   Excludes all credential/secret headers, high-cardinality fields
   //   (`content-length`, `etag`, `location`, `grpc-message`, `last-modified`,
   //   `expires`, `age`, `retry-after`, `link`), reflected CORS origins, and
   //   all custom/unknown or `*-bin` fields.
   private const array ALLOWLIST = [
      'accept-ranges' => true,
      'cache-control' => true,
      'content-encoding' => true,
      'content-type' => true,
      'cross-origin-embedder-policy' => true,
      'cross-origin-opener-policy' => true,
      'cross-origin-resource-policy' => true,
      'date' => true,
      'grpc-accept-encoding' => true,
      'grpc-encoding' => true,
      'grpc-status' => true,
      'referrer-policy' => true,
      'server' => true,
      'strict-transport-security' => true,
      'vary' => true,
      'x-content-type-options' => true,
      'x-frame-options' => true
   ];

   // * Data
   // # Live dynamic table entries in FIFO insertion order: "name\x00value" => insertion id
   //   (RFC 7541 §4.1 entry size = strlen($key) + 31; PHP preserves insertion order
   //   so `array_key_first()` evicts the exact oldest entry without a second map).
   /** @var array<string, int> */
   #[Secret]
   private array $index = [];

   // * Metadata
   /**
    * Active synchronized dynamic table ceiling (`0..MAX_SIZE`; stays at
    * `MAX_SIZE` while an initial `pending = 0` constructor update awaits its
    * first `flush()`).
    */
   public private(set) int $maximum;
   /** Latest capped peer `SETTINGS_HEADER_TABLE_SIZE` (`0..MAX_SIZE`). */
   public private(set) int $target;
   /** Minimum `$target` observed since the last emitted table-size update (`-1` = none). */
   public private(set) int $pending = -1;
   /** Current RFC 7541 §4.1 octet footprint of live dynamic entries. */
   public private(set) int $size = 0;
   // # Insertion cursor (relative HPACK index = 62 + $inserted - $id)
   private int $inserted = 0;
   /** Status code of the primary 1-slot steady-state response-header memo. */
   public private(set) int $memoCode = 0;
   /** Body byte size of the primary 1-slot memo (`-1` = trailer/base-only, `-2` = empty). */
   public private(set) int $memoSize = -2;
   /** Raw non-sensitive header string of the primary 1-slot memo (`"\0"` = invalid/empty). */
   #[Secret]
   public private(set) string $memoHeader = "\0";
   /** Content-Length-free encoded HPACK block for the primary 1-slot memo. */
   #[Secret]
   public private(set) string $memoBase = '';
   /** Complete encoded HPACK block (including `content-length`) for the primary 1-slot memo. */
   #[Secret]
   public private(set) string $memoBlock = '';
   /** Pre-packed 5-byte `HEADERS(END_HEADERS)` frame prefix for the primary 1-slot memo. */
   public private(set) string $memoHeadersPrefix = '';
   /**
    * Raw non-sensitive header string armed for the canonical `grpc-status: 0`
    * steady-state fast lane (`"\0"` = invalid/unarmed).
    */
   #[Secret]
   public private(set) string $grpcStamp = "\0";
   /** Pre-encoded 1-byte dynamic-indexed `grpc-status: 0` trailer block (`''` = unarmed). */
   public private(set) string $grpcOkBlock = '';
   // # Byte-bounded secondary per-connection memo for multi-route / mixed-shape
   //   traffic (`"{$code}\x00{$rawHeader}" => $base`, max 16 entries / 2,560 B
   //   of combined `key + base` bytes, freezes when full until next
   //   insert()/resize()/flush() to avoid FIFO thrashing on rotating shapes).
   //   Keeps `Table` at 16 backed slots (+1 `Redactable` `__debugInfo()` guard
   //   = 312 B → 320 B Zend MM bin).
   /** @var array<string, string> */
   #[Secret]
   private array $memoExtra = [];
   private int $memoBytes = 0;
   // # Process-shared frame header prefixes (lengths <= 64) so all connections
   //   share the same L1-hot 5-byte strings with zero per-connection heap copies.
   /** @var array<int, string> */
   private static array $headersPrefixes = [];
   // # Worker-wide bounded compiled-header cache (flushed on wall-clock second
   //   rollover, cap 128). Stores `[compiledTuples, sharedKey, sharedHeader]` so
   //   connections share refcounted keys/headers and never cache `SENSITIVE` or `*-bin`.
   private static int $compiledSecond = 0;
   /** @var array<string, array{0: list<array{0: null|string, 1: string, 2: int, 3: int}>, 1: string, 2: string}> */
   private static array $compiledMap = [];


   /**
    * Construct an outbound HPACK dynamic table clamped to `0..MAX_SIZE`.
    *
    * When `$pending >= 0`, queues an initial Dynamic Table Size Update (e.g.
    * signaling our `MAX_SIZE = 2048` ceiling down from the RFC 9113 default
    * of `4096`, or an interval minimum observed before allocation). While an
    * initial size update to `0` has not yet been flushed, `$maximum` stays at
    * `MAX_SIZE` so `flush()` never mistakes it for a peer already at `0`.
    */
   public function __construct (int $maximum = self::MAX_SIZE, int $pending = -1)
   {
      // * Metadata
      $capped = $maximum < 0 ? 0 : ($maximum > self::MAX_SIZE ? self::MAX_SIZE : $maximum);
      $this->target = $capped;
      if ($pending >= 0) {
         $this->pending = $pending > $capped ? $capped : $pending;
         $this->maximum = $capped === 0 ? self::MAX_SIZE : $capped;
      }
      else {
         $this->maximum = $capped;
      }
   }

   /**
    * Encode one or two RFC 7541 §6.3 Dynamic Table Size Updates (`$min`, and
    * `$target` if greater) without allocating a `Table` instance.
    */
   public static function announce (int $min, int $target): string
   {
      $prefix = self::write($min, 5, 0x20);
      if ($target > $min) {
         $prefix .= self::write($target, 5, 0x20);
      }

      // :
      return $prefix;
   }

   /**
    * Record a peer `SETTINGS_HEADER_TABLE_SIZE` update (RFC 7541 §4.2).
    *
    * Tracks the minimum size observed across multiple SETTINGS frames before
    * the next header block so `flush()` emits at most two size updates
    * (interval minimum, then final target if larger).
    */
   public function resize (int $size): void
   {
      $capped = $size < 0 ? 0 : ($size > self::MAX_SIZE ? self::MAX_SIZE : $size);

      // ?: Unchanged and no pending resize interval
      if ($capped === $this->target && $this->pending < 0) {
         return;
      }

      $this->target = $capped;
      $this->pending = $this->pending < 0
         ? $capped
         : min($this->pending, $capped);
      $this->memoSize = -2;
      $this->memoHeader = "\0";
      $this->memoBase = '';
      $this->memoBlock = '';
      $this->memoHeadersPrefix = '';
      $this->grpcStamp = "\0";
      $this->grpcOkBlock = '';
      $this->memoExtra = [];
      $this->memoBytes = 0;
   }

   /**
    * Emit and apply any pending Dynamic Table Size Update(s) (RFC 7541 §6.3).
    *
    * Must be prepended to the very first header block transmitted after the
    * peer's `SETTINGS` frame is acknowledged.
    */
   public function flush (): string
   {
      if ($this->pending < 0) {
         return '';
      }

      $min = $this->pending;
      $target = $this->target;
      $this->pending = -1;

      // @ If the active table is already 0, nothing can be evicted at 0; only
      //   signal the final target when growing above 0 (matches lazy path).
      if ($min === 0 && $this->maximum === 0 && $target > 0) {
         $prefix = self::write($target, 5, 0x20);
      }
      else {
         // @ Evict down to the interval minimum first (RFC 7541 §4.2)
         $prefix = self::write($min, 5, 0x20);
         if ($this->size > $min) {
            $this->evict($min);
         }

         // @ Signal the final maximum if it grew above the interval minimum
         if ($target > $min) {
            $prefix .= self::write($target, 5, 0x20);
         }
      }

      $this->maximum = $target;
      $this->memoSize = -2;
      $this->memoHeader = "\0";
      $this->memoBase = '';
      $this->memoBlock = '';
      $this->memoHeadersPrefix = '';
      $this->grpcStamp = "\0";
      $this->grpcOkBlock = '';
      $this->memoExtra = [];
      $this->memoBytes = 0;

      // :
      return $prefix;
   }

   /**
    * Encode ordered `[name, value]` header fields using the static and
    * connection-scoped dynamic tables.
    *
    * Names must already be lowercase. Sets `$mutated = true` when a pending
    * table-size update was flushed or any entry was inserted into the dynamic
    * table (preventing callers from memoizing mutating blocks).
    *
    * @param array<int, array{0: string, 1: string}> $fields
    * @param-out bool $mutated
    */
   public function encode (#[SensitiveParameter] array $fields, bool &$mutated = false): string
   {
      // !
      $block = '';
      $mutated = false;

      if ($this->pending >= 0) {
         $block = $this->flush();
         $mutated = true;
      }

      $maximum = $this->maximum;

      // @@
      foreach ($fields as [$name, $value]) {
         $hasNul = str_contains($name, "\0");
         $key = "{$name}\x00{$value}";

         // ? 1. Full static match → single-byte indexed field
         if ($hasNul === false) {
            $staticIndex = self::PAIRS[$key] ?? null;
            if ($staticIndex !== null) {
               $block .= chr(0x80 | $staticIndex);
               continue;
            }

            // ? 2. Full dynamic match → indexed field (1 byte for indices 62..126)
            $dynamicId = $this->index[$key] ?? null;
            if ($dynamicId !== null) {
               $idx = 62 + $this->inserted - $dynamicId;
               $block .= $idx < 127
                  ? chr((0x80 | $idx) & 0xff)
                  : self::write($idx, 7, 0x80);
               continue;
            }
         }

         // ? 3. Strict allowlisted low-cardinality header → Literal with Incremental Indexing
         $valueLen = strlen($value);
         if (
            $hasNul === false
            && $maximum > 0
            && isSet(self::ALLOWLIST[$name])
            && $valueLen <= self::MAX_VALUE_LENGTH
         ) {
            $nameLen = strlen($name);
            $entrySize = $nameLen + $valueLen + 32;
            if ($entrySize <= $maximum) {
               $nameIndex = self::NAMES[$name] ?? null;
               if ($nameIndex !== null) {
                  // ! All static table indices (1..61) fit in the 6-bit prefix (< 63)
                  $block .= chr(0x40 | $nameIndex);
               }
               else {
                  // ! Every ALLOWLIST name is strictly shorter than 127 octets
                  $block .= "\x40" . chr($nameLen) . $name;
               }
               $block .= ($valueLen < 127 ? chr($valueLen) : self::write($valueLen, 7, 0x00))
                  . $value;

               $this->insert($key, $entrySize);
               $mutated = true;
               continue;
            }
         }

         // ? 4. Sensitive field (or `*-bin`) → Never Indexed (`0x10..0x1f`, RFC 7541 §6.2.3);
         //      otherwise Literal Without Indexing (`0x00..0x0f`, RFC 7541 §6.2.2)
         $first = (
            isSet(self::SENSITIVE[$name])
            || (strlen($name) >= 4 && str_ends_with($name, '-bin'))
         ) ? 0x10 : 0x00;

         $nameIndex = self::NAMES[$name] ?? null;
         if ($nameIndex !== null) {
            $block .= $nameIndex < 15
               ? chr($first | $nameIndex)
               : self::write($nameIndex, 4, $first);
         }
         else {
            $nameLen = strlen($name);
            $block .= chr($first)
               . ($nameLen < 127 ? chr($nameLen) : self::write($nameLen, 7, 0x00))
               . $name;
         }

         $block .= ($valueLen < 127 ? chr($valueLen) : self::write($valueLen, 7, 0x00))
            . $value;
      }

      // :
      return $block;
   }

   /**
    * Fast path for the canonical unary gRPC OK trailer (`grpc-status: 0`).
    *
    * Returns a 1-byte indexed representation once inserted (or inserts on first
    * use when `$maximum >= 44`, falling back to literal-without-indexing when
    * the peer's dynamic table is too small or disabled).
    *
    * @param-out bool $mutated
    */
   public function index (bool &$mutated = false): string
   {
      $prefix = '';
      $mutated = false;

      if ($this->pending >= 0) {
         $prefix = $this->flush();
         $mutated = true;
      }

      $dynamicId = $this->index[self::GRPC_OK_KEY] ?? null;
      if ($dynamicId !== null) {
         $idx = 62 + $this->inserted - $dynamicId;
         $entry = $idx < 127
            ? chr((0x80 | $idx) & 0xff)
            : self::write($idx, 7, 0x80);

         return $prefix === '' ? $entry : "{$prefix}{$entry}";
      }

      if ($this->maximum >= self::GRPC_OK_SIZE) {
         $this->insert(self::GRPC_OK_KEY, self::GRPC_OK_SIZE);
         $mutated = true;

         return $prefix === ''
            ? self::GRPC_OK_INDEXED
            : "{$prefix}" . self::GRPC_OK_INDEXED;
      }

      // :
      return $prefix === ''
         ? self::GRPC_OK_LITERAL
         : "{$prefix}" . self::GRPC_OK_LITERAL;
   }

   /**
    * Single-shot outbound header encoder for `Encoder_HTTP2::frame()`.
    *
    * Serves secondary multi-route memo hits in O(1), compiles `$rawHeader`
    * through the worker-wide bounded cache for non-sensitive headers, encodes
    * against the connection's dynamic table, appends `content-length: $size`,
    * and lazily arms the byte-bounded steady-state memo on the first
    * non-mutating response.
    */
   public function build (
      int $code,
      #[SensitiveParameter] string $rawHeader,
      int $size,
      bool $cacheable,
      int $limit
   ): string
   {
      if ($cacheable === false) {
         $baseBlock = $this->encode(self::parse($code, $rawHeader, stripLength: true));
         $sizeStr = (string) $size;

         return "{$baseBlock}\x0f\x0d" . chr(strlen($sizeStr) & 0x7f) . $sizeStr;
      }

      if ($this->pending < 0 && $this->memoExtra !== []) {
         $base = $this->memoExtra["{$code}\x00{$rawHeader}"] ?? null;
         if ($base !== null) {
            $sizeStr = (string) $size;

            return "{$base}\x0f\x0d" . chr(strlen($sizeStr) & 0x7f) . $sizeStr;
         }
      }

      $sensitive = false;
      $compiled = self::compile($code, $rawHeader, sensitive: $sensitive);
      $mutated = false;
      $baseBlock = $this->emit($compiled, $mutated);
      $sizeStr = (string) $size;
      $clSuffix = "\x0f\x0d" . chr(strlen($sizeStr) & 0x7f) . $sizeStr;
      $block = "{$baseBlock}{$clSuffix}";

      if ($sensitive === false && $mutated === false && $this->pending < 0) {
         $this->cache($code, $rawHeader, $size, $baseBlock, $block, strlen($block) <= $limit);
      }

      // :
      return $block;
   }

   /**
    * Single-shot outbound head+trailer encoder for `Encoder_HTTP2::trail()`.
    *
    * Serves secondary multi-route gRPC memo hits in O(1), encodes opening
    * headers (with `content-length` stripped) and trailing headers
    * (`grpc-status: 0` or `$trailerPairs`) in one call, and lazily arms
    * `memo*` + `grpcStamp` on the first non-mutating response.
    *
    * @param array<int, array{0: string, 1: string}> $trailerPairs
    *
    * @return array{0: string, 1: string}
    */
   public function compose (
      int $code,
      #[SensitiveParameter] string $rawHeader,
      bool $cacheable,
      int $limit,
      bool $grpcOk,
      #[SensitiveParameter] array $trailerPairs = []
   ): array
   {
      if ($cacheable === false) {
         $openBlock = $this->encode(self::parse($code, $rawHeader, stripLength: true));
         $trailerBlock = $grpcOk ? $this->index() : $this->encode($trailerPairs);

         return [$openBlock, $trailerBlock];
      }

      if ($grpcOk && $this->pending < 0 && $this->grpcOkBlock !== '' && $this->memoExtra !== []) {
         $base = $this->memoExtra["{$code}\x00{$rawHeader}"] ?? null;
         if ($base !== null) {
            return [$base, $this->grpcOkBlock];
         }
      }

      $sensitive = false;
      $compiled = self::compile($code, $rawHeader, sensitive: $sensitive);
      $headMutated = false;
      $openBlock = $this->emit($compiled, $headMutated);

      $trailMutated = false;
      if ($grpcOk) {
         $trailerBlock = $this->index($trailMutated);
      }
      else {
         $trailerBlock = $this->encode($trailerPairs, $trailMutated);
      }

      if ($sensitive === false && $headMutated === false && $trailMutated === false && $this->pending < 0) {
         $this->cache($code, $rawHeader, -1, $openBlock, $openBlock, strlen($openBlock) <= $limit);
         if ($grpcOk && strlen($trailerBlock) === 1 && $this->memoHeader === $rawHeader) {
            $this->stamp($trailerBlock);
         }
      }

      // :
      return [$openBlock, $trailerBlock];
   }

   /**
    * Parse a built response header string into normalized `[name, value]` pairs
    * (pure, retains no state).
    *
    * @return list<array{0: string, 1: string}>
    */
   public static function parse (
      int $code,
      #[SensitiveParameter] string $header,
      bool $stripLength = false
   ): array
   {
      $fields = [
         [':status', (string) $code]
      ];

      foreach (explode("\r\n", $header) as $line) {
         if ($line === '') {
            continue;
         }

         $mark = strpos($line, ':');
         if ($mark === false || $mark === 0) {
            continue;
         }

         $name = strtolower(substr($line, 0, $mark));
         if (
            $name === 'connection'
            || $name === 'keep-alive'
            || $name === 'proxy-connection'
            || $name === 'te'
            || $name === 'transfer-encoding'
            || $name === 'upgrade'
            || ($stripLength && $name === 'content-length')
         ) {
            continue;
         }

         $fields[] = [$name, ltrim(substr($line, $mark + 1), " \t")];
      }

      // :
      return $fields;
   }

   /**
    * Record a read-only encoded response header block into the primary 1-slot
    * memo for the current table state (non-sensitive, NUL-free headers
    * <= 2,048 B), demoting distinct previous primary entries into `$memoExtra`
    * while aggregate `strlen($key) + strlen($base)` stays `<= 2,560 B` and
    * count `<= 16`. Reuses refcounted `$header`/`$key` strings from
    * `$compiledMap` when present (pure deduplication, never bypassing byte
    * accounting), clears `$memoExtra` when a large primary (`strlen($header) +
    * strlen($base) > 2,560 B`) arrives, omits duplicate `$memoBlock` storage
    * when `strlen($base) > 512`, and freezes `$memoExtra` without evicting
    * when full.
    */
   public function cache (
      int $code,
      #[SensitiveParameter] string $header,
      int $size,
      #[SensitiveParameter] string $base,
      #[SensitiveParameter] string $block,
      bool $singleFrame
   ): void
   {
      if (
         strlen($header) > self::MAX_PRIMARY_HEADER
         || strlen($base) > self::MAX_PRIMARY_HEADER + 64
         || strlen($block) > self::MAX_PRIMARY_HEADER + 96
      ) {
         return;
      }

      if (strlen($header) + strlen($base) > self::MEMO_EXTRA_BYTES) {
         if ($this->memoExtra !== []) {
            $this->memoExtra = [];
            $this->memoBytes = 0;
         }
         $newKey = "{$code}\x00{$header}";
         if (isSet(self::$compiledMap[$newKey])) {
            $header = self::$compiledMap[$newKey][2];
         }
      }
      else {
         if (
            $this->memoHeader !== "\0"
            && ($this->memoCode !== $code || $this->memoHeader !== $header)
            && strlen($this->memoHeader) + strlen($this->memoBase) <= self::MEMO_EXTRA_BYTES
         ) {
            $prevKey = "{$this->memoCode}\x00{$this->memoHeader}";
            if (isSet(self::$compiledMap[$prevKey])) {
               $prevKey = self::$compiledMap[$prevKey][1];
            }
            $cost = strlen($prevKey) + strlen($this->memoBase);
            if ($cost <= self::MEMO_EXTRA_BYTES && isSet($this->memoExtra[$prevKey]) === false) {
               if (
                  count($this->memoExtra) >= self::MEMO_EXTRA_LIMIT
                  || $this->memoBytes + $cost > self::MEMO_EXTRA_BYTES
               ) {
                  return;
               }
               $this->memoExtra[$prevKey] = $this->memoBase;
               $this->memoBytes += $cost;
            }
         }

         $newKey = "{$code}\x00{$header}";
         if (isSet(self::$compiledMap[$newKey])) {
            $header = self::$compiledMap[$newKey][2];
         }
         if ($this->memoExtra !== [] && isSet($this->memoExtra[$newKey])) {
            $this->memoBytes -= strlen($newKey) + strlen($this->memoExtra[$newKey]);
            unset($this->memoExtra[$newKey]);
         }
      }

      $this->memoCode = $code;
      $this->memoHeader = $header;
      $this->memoBase = $base;
      $this->grpcStamp = "\0";
      if ($size >= 0 && strlen($base) > self::MEMO_BLOCK_LIMIT) {
         $this->memoSize = -1;
         $this->memoBlock = '';
         $this->memoHeadersPrefix = '';
      }
      else {
         $this->memoSize = $size;
         $this->memoBlock = $block;
         if ($singleFrame) {
            $blockLen = strlen($block);
            if ($blockLen <= 64) {
               $this->memoHeadersPrefix = self::$headersPrefixes[$blockLen]
                  ??= pack('NC', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS);
            }
            else {
               $this->memoHeadersPrefix = pack('NC', ($blockLen << 8) | self::FRAME_HEADERS, self::FLAG_END_HEADERS);
            }
         }
         else {
            $this->memoHeadersPrefix = '';
         }
      }
   }

   /**
    * Arm the 1-slot canonical `grpc-status: 0` steady-state stamp for the
    * current table state.
    *
    * Only armed when the opening header memo is cached for `:status 200` with
    * `$memoSize === -1`, a pre-packed single-frame prefix, and a 1-byte
    * dynamic-indexed trailer (`strlen($block) === 1`), so `Encoder_HTTP2::trail()`
    * validates the entire pair with a single string equality check.
    */
   public function stamp (string $block): void
   {
      if (
         $this->memoCode !== 200
         || $this->memoSize !== -1
         || $this->memoHeader === "\0"
         || $this->memoHeadersPrefix === ''
         || strlen($block) !== 1
      ) {
         return;
      }

      $this->grpcStamp = $this->memoHeader;
      $this->grpcOkBlock = $block;
   }

   /**
    * Compile response header lines (with `content-length` and hop-by-hop fields
    * stripped) into pre-encoded per-field tuples (worker-wide bounded cache for
    * non-sensitive headers). Sets `$sensitive = true` if any field is in
    * `SENSITIVE` or ends with `-bin`.
    *
    * @param-out bool $sensitive
    *
    * @return list<array{0: null|string, 1: string, 2: int, 3: int}>
    */
   private static function compile (
      int $code,
      #[SensitiveParameter] string $header,
      bool &$sensitive = false
   ): array
   {
      $sensitive = false;
      $now = time();
      if (self::$compiledSecond !== $now) {
         self::$compiledSecond = $now;
         self::$compiledMap = [];
      }
      $cacheKey = "{$code}\x00{$header}";
      if (isSet(self::$compiledMap[$cacheKey])) {
         return self::$compiledMap[$cacheKey][0];
      }

      $statusStr = (string) $code;
      $statusStatic = self::PAIRS[":status\x00{$statusStr}"] ?? null;
      $statusLen = strlen($statusStr);
      $compiled = [
         [
            null,
            $statusStatic !== null
               ? chr(0x80 | $statusStatic)
               : "\x08" . ($statusLen < 127 ? chr($statusLen) : self::write($statusLen, 7, 0x00)) . $statusStr,
            0,
            0,
         ],
      ];

      foreach (explode("\r\n", $header) as $line) {
         if ($line === '') {
            continue;
         }

         $mark = strpos($line, ':');
         if ($mark === false || $mark === 0) {
            continue;
         }

         $name = strtolower(substr($line, 0, $mark));
         if (
            $name === 'connection'
            || $name === 'keep-alive'
            || $name === 'proxy-connection'
            || $name === 'te'
            || $name === 'transfer-encoding'
            || $name === 'upgrade'
            || $name === 'content-length'
         ) {
            continue;
         }

         $value = ltrim(substr($line, $mark + 1), " \t");
         $valueLen = strlen($value);
         $hasNul = str_contains($name, "\0");
         $key = "{$name}\x00{$value}";

         // ? 1. Full static match → single-byte indexed field
         if ($hasNul === false) {
            $staticIndex = self::PAIRS[$key] ?? null;
            if ($staticIndex !== null) {
               $compiled[] = [null, chr(0x80 | $staticIndex), 0, 0];
               continue;
            }
         }

         $nameIndex = self::NAMES[$name] ?? null;
         $valWire = ($valueLen < 127 ? chr($valueLen) : self::write($valueLen, 7, 0x00)) . $value;

         // ? 2. Strict safe allowlist → dynamic candidate (precomputed insert wire + static name index)
         if (
            $hasNul === false
            && isSet(self::ALLOWLIST[$name])
            && $valueLen <= self::MAX_VALUE_LENGTH
         ) {
            $nameLen = strlen($name);
            $entrySize = $nameLen + $valueLen + 32;
            $insertWire = $nameIndex !== null
               ? chr(0x40 | $nameIndex) . $valWire
               : "\x40" . chr($nameLen) . $name . $valWire;

            $compiled[] = [$key, $insertWire, $entrySize, $nameIndex ?? 0];
            continue;
         }

         // ? 3. Sensitive / `*-bin` → Never-Indexed (`0x10..0x1f`) and suppress all caching
         $isSecret = isSet(self::SENSITIVE[$name])
            || (strlen($name) >= 4 && str_ends_with($name, '-bin'));
         if ($isSecret) {
            $sensitive = true;
            $first = 0x10;
         }
         else {
            $first = 0x00;
         }

         if ($nameIndex !== null) {
            $nameWire = $nameIndex < 15
               ? chr($first | $nameIndex)
               : self::write($nameIndex, 4, $first);
         }
         else {
            $nameLen = strlen($name);
            $nameWire = chr($first)
               . ($nameLen < 127 ? chr($nameLen) : self::write($nameLen, 7, 0x00))
               . $name;
         }

         $compiled[] = [null, "{$nameWire}{$valWire}", 0, 0];
      }

      if ($sensitive === false) {
         if (count(self::$compiledMap) >= self::COMPILED_CACHE_LIMIT) {
            unset(self::$compiledMap[array_key_first(self::$compiledMap)]);
         }
         self::$compiledMap[$cacheKey] = [$compiled, $cacheKey, $header];
      }

      // :
      return $compiled;
   }

   /**
    * Encode pre-compiled header tuples against this connection's dynamic table.
    *
    * @param list<array{0: null|string, 1: string, 2: int, 3: int}> $compiled
    * @param-out bool $mutated
    */
   private function emit (#[SensitiveParameter] array $compiled, bool &$mutated = false): string
   {
      $block = '';
      $mutated = false;

      if ($this->pending >= 0) {
         $block = $this->flush();
         $mutated = true;
      }

      $maximum = $this->maximum;

      // @@
      foreach ($compiled as [$key, $wire, $entrySize, $nameIndex]) {
         if ($key === null) {
            $block .= $wire;
            continue;
         }

         $dynamicId = $this->index[$key] ?? null;
         if ($dynamicId !== null) {
            $idx = 62 + $this->inserted - $dynamicId;
            $block .= $idx < 127
               ? chr((0x80 | $idx) & 0xff)
               : self::write($idx, 7, 0x80);
            continue;
         }

         if ($entrySize <= $maximum) {
            $block .= $wire;
            $this->insert($key, $entrySize);
            $mutated = true;
            continue;
         }

         // @ Tiny-table / zero-table fallback: convert precomputed 0x40..0x7f insert wire to 0x00..0x0f literal
         if ($nameIndex > 0) {
            $block .= ($nameIndex < 15 ? chr($nameIndex) : self::write($nameIndex, 4, 0x00))
               . substr($wire, 1);
         }
         else {
            $block .= "\x00" . substr($wire, 1);
         }
      }

      // :
      return $block;
   }

   /**
    * Insert an entry into the dynamic table, evicting oldest entries first
    * until the new entry fits `$this->maximum` (RFC 7541 §4.4).
    */
   private function insert (#[SensitiveParameter] string $key, int $entrySize): void
   {
      $budget = $this->maximum - $entrySize;
      if ($this->size > $budget) {
         $this->evict($budget);
      }

      $this->index[$key] = ++$this->inserted;
      $this->size += $entrySize;
      $this->memoSize = -2;
      $this->memoHeader = "\0";
      $this->memoBase = '';
      $this->memoBlock = '';
      $this->memoHeadersPrefix = '';
      $this->grpcStamp = "\0";
      $this->grpcOkBlock = '';
      $this->memoExtra = [];
      $this->memoBytes = 0;
   }

   /**
    * Evict oldest dynamic table entries until `$this->size <= $limit`.
    */
   private function evict (int $limit): void
   {
      while ($this->size > $limit && $this->index !== []) {
         $key = array_key_first($this->index);
         $this->size -= strlen($key) + 31;
         unset($this->index[$key]);
      }
   }

   /**
    * Encode a prefixed integer (RFC 7541 §5.1).
    */
   private static function write (int $value, int $prefix, int $first): string
   {
      $mask = (1 << $prefix) - 1;
      if ($value < $mask) {
         return chr(($first | $value) & 0xFF);
      }

      $output = chr(($first | $mask) & 0xFF);
      $value -= $mask;
      while ($value >= 0x80) {
         $output .= chr(($value & 0x7f) | 0x80);
         $value >>= 7;
      }
      $output .= chr($value & 0xFF);

      // :
      return $output;
   }
}
