<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP2;


use const PHP_INT_MAX;
use function chr;
use function count;
use function ord;
use function strlen;
use function strpbrk;
use function strspn;
use function substr;
use function substr_compare;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\WPI\Modules\HTTP2\HPACK\Huffman;


/**
 * HPACK header compression codec (RFC 7541).
 *
 * Decoding is complete: indexed fields, all literal forms, dynamic table
 * with eviction, table-size updates and Huffman-coded string literals.
 *
 * Encoding is deliberately context-free: indexed / literal-without-indexing
 * against the static table only — no dynamic-table insertions and no Huffman.
 * Encoded blocks therefore do not depend on connection state and can be
 * cached and replayed across streams and connections.
 *
 * One instance per connection carries the request-decoding dynamic table.
 * Its entries are decoded header fields — `Authorization`, `Cookie` and
 * `Set-Cookie` values among them — so a debug dump masks the table. It also
 * keeps the last `:path` it decoded from a Huffman literal without indexing
 * (a path may carry a token), masked the same way. A repeat of that literal
 * skips its decode, so a party that shares the connection (an intermediary
 * multiplexing users) can time whether its `:path` equals the previous one —
 * confirm a whole guessed value, never search it. An encoder sends a
 * sensitive path never-indexed (RFC 7541 §7.1.3), which the memo never keeps.
 */
class HPACK
{
   use Redactable;


   // @ Static table (RFC 7541 Appendix A), index 1..61.
   protected const array TABLE = [
      [':authority', ''],
      [':method', 'GET'],
      [':method', 'POST'],
      [':path', '/'],
      [':path', '/index.html'],
      [':scheme', 'http'],
      [':scheme', 'https'],
      [':status', '200'],
      [':status', '204'],
      [':status', '206'],
      [':status', '304'],
      [':status', '400'],
      [':status', '404'],
      [':status', '500'],
      ['accept-charset', ''],
      ['accept-encoding', 'gzip, deflate'],
      ['accept-language', ''],
      ['accept-ranges', ''],
      ['accept', ''],
      ['access-control-allow-origin', ''],
      ['age', ''],
      ['allow', ''],
      ['authorization', ''],
      ['cache-control', ''],
      ['content-disposition', ''],
      ['content-encoding', ''],
      ['content-language', ''],
      ['content-length', ''],
      ['content-location', ''],
      ['content-range', ''],
      ['content-type', ''],
      ['cookie', ''],
      ['date', ''],
      ['etag', ''],
      ['expect', ''],
      ['expires', ''],
      ['from', ''],
      ['host', ''],
      ['if-match', ''],
      ['if-modified-since', ''],
      ['if-none-match', ''],
      ['if-range', ''],
      ['if-unmodified-since', ''],
      ['last-modified', ''],
      ['link', ''],
      ['location', ''],
      ['max-forwards', ''],
      ['proxy-authenticate', ''],
      ['proxy-authorization', ''],
      ['range', ''],
      ['referer', ''],
      ['refresh', ''],
      ['retry-after', ''],
      ['server', ''],
      ['set-cookie', ''],
      ['strict-transport-security', ''],
      ['transfer-encoding', ''],
      ['user-agent', ''],
      ['vary', ''],
      ['via', ''],
      ['www-authenticate', '']
   ];
   // @ Full-match map ("name\x00value" → static index) for encoding.
   //   NUL is written as \x00 — a bare \0 before a digit would parse as an
   //   octal escape (e.g. "\0200" is chr(16) . '0', not NUL . '200').
   protected const array PAIRS = [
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
   // @ Name-match map (name → first static index) for encoding.
   protected const array NAMES = [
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

   // @ Request-head classification codes for `expand()` / `Decoder_HTTP2`
   private const int CLASS_UNMEMOIZABLE = -1;
   private const int CLASS_INVALID = 0;
   private const int CLASS_REGULAR = 1;
   private const int CLASS_CONTENT_LENGTH = 2;
   private const int CLASS_METHOD = 3;
   private const int CLASS_SCHEME = 4;
   private const int CLASS_PATH = 5;
   private const int CLASS_AUTHORITY = 6;
   // @ Bit 62 of `$generation` carries the advisory header-list overflow flag
   //   (keeps `HPACK` at 11 backed slots / 256 B Zend MM bin; bits 0..61 hold
   //   the monotonic dynamic-table mutation counter).
   private const int FLAG_OVERFLOW = 1 << 62;
   private const int GENERATION_MASK = (1 << 62) - 1;
   // @ Hard CPU-amplification ceiling while draining an overflowing header
   //   block: moderate overflows (`$max < $total <= 8 * $max`) decode to the
   //   end so the dynamic table stays synced for `431`; extreme overflows abort
   //   immediately with `FLAG_OVERFLOW` + `null` so the server emits
   //   `GOAWAY(ENHANCE_YOUR_CALM)`.
   private const int OVERFLOW_FACTOR = 8;
   private const int OVERFLOW_CEILING = PHP_INT_MAX >> 3;
   // @ Lowercase HTTP token chars allowed in HTTP/2 regular field names (RFC 9113 §8.2.1)
   private const string FIELD_NAME = "!#$%&'*+-.0123456789^_`abcdefghijklmnopqrstuvwxyz|~";
   // @ RFC field values allow HTAB; every other C0 control and DEL is invalid
   private const string FIELD_VALUE_CTLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0a\x0b\x0c\x0d\x0e\x0f"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";
   // @ Pseudo-header values are typed tokens/URI components; any CTL is invalid
   private const string PSEUDO_VALUE_CTLS = "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f\x7f";
   // @ Connection-specific fields forbidden in HTTP/2 requests (RFC 9113 §8.2.2)
   private const array FORBIDDEN = [
      'connection' => true,
      'keep-alive' => true,
      'proxy-connection' => true,
      'transfer-encoding' => true,
      'upgrade' => true
   ];
   // @ Standard non-credential HTTP/2 regular request headers safe to memoize
   //   (strict allowlist mirroring HTTP/1.1's `Decoder_::MEMOIZABLE` minus
   //   HTTP/2-forbidden hop-by-hop fields; unknown/custom names, `referer`,
   //   `authorization`, `cookie`, and `proxy-authorization` are excluded).
   private const array MEMOIZABLE = [
      'accept' => true,
      'accept-charset' => true,
      'accept-encoding' => true,
      'accept-language' => true,
      'cache-control' => true,
      'content-type' => true,
      'dnt' => true,
      'expect' => true,
      'from' => true,
      'grpc-accept-encoding' => true,
      'grpc-encoding' => true,
      'grpc-timeout' => true,
      'host' => true,
      'if-match' => true,
      'if-modified-since' => true,
      'if-none-match' => true,
      'if-range' => true,
      'if-unmodified-since' => true,
      'max-forwards' => true,
      'origin' => true,
      'pragma' => true,
      'priority' => true,
      'purpose' => true,
      'range' => true,
      'sec-ch-ua' => true,
      'sec-ch-ua-mobile' => true,
      'sec-ch-ua-platform' => true,
      'sec-fetch-dest' => true,
      'sec-fetch-mode' => true,
      'sec-fetch-site' => true,
      'sec-fetch-user' => true,
      'sec-purpose' => true,
      'upgrade-insecure-requests' => true,
      'user-agent' => true,
      'via' => true,
      'x-forwarded-for' => true,
      'x-forwarded-host' => true,
      'x-forwarded-proto' => true,
      'x-real-ip' => true,
      'x-requested-with' => true
   ];
   // @ Pre-classified static table (RFC 7541 Appendix A), index 1..61 → [name, value, class]
   private const array STATIC_ENTRIES = [
      [':authority', '', self::CLASS_AUTHORITY],
      [':method', 'GET', self::CLASS_METHOD],
      [':method', 'POST', self::CLASS_METHOD],
      [':path', '/', self::CLASS_PATH],
      [':path', '/index.html', self::CLASS_PATH],
      [':scheme', 'http', self::CLASS_SCHEME],
      [':scheme', 'https', self::CLASS_SCHEME],
      [':status', '200', self::CLASS_INVALID],
      [':status', '204', self::CLASS_INVALID],
      [':status', '206', self::CLASS_INVALID],
      [':status', '304', self::CLASS_INVALID],
      [':status', '400', self::CLASS_INVALID],
      [':status', '404', self::CLASS_INVALID],
      [':status', '500', self::CLASS_INVALID],
      ['accept-charset', '', self::CLASS_REGULAR],
      ['accept-encoding', 'gzip, deflate', self::CLASS_REGULAR],
      ['accept-language', '', self::CLASS_REGULAR],
      ['accept-ranges', '', self::CLASS_UNMEMOIZABLE],
      ['accept', '', self::CLASS_REGULAR],
      ['access-control-allow-origin', '', self::CLASS_UNMEMOIZABLE],
      ['age', '', self::CLASS_UNMEMOIZABLE],
      ['allow', '', self::CLASS_UNMEMOIZABLE],
      ['authorization', '', self::CLASS_UNMEMOIZABLE],
      ['cache-control', '', self::CLASS_REGULAR],
      ['content-disposition', '', self::CLASS_UNMEMOIZABLE],
      ['content-encoding', '', self::CLASS_UNMEMOIZABLE],
      ['content-language', '', self::CLASS_UNMEMOIZABLE],
      ['content-length', '', self::CLASS_CONTENT_LENGTH],
      ['content-location', '', self::CLASS_UNMEMOIZABLE],
      ['content-range', '', self::CLASS_UNMEMOIZABLE],
      ['content-type', '', self::CLASS_REGULAR],
      ['cookie', '', self::CLASS_UNMEMOIZABLE],
      ['date', '', self::CLASS_UNMEMOIZABLE],
      ['etag', '', self::CLASS_UNMEMOIZABLE],
      ['expect', '', self::CLASS_REGULAR],
      ['expires', '', self::CLASS_UNMEMOIZABLE],
      ['from', '', self::CLASS_REGULAR],
      ['host', '', self::CLASS_REGULAR],
      ['if-match', '', self::CLASS_REGULAR],
      ['if-modified-since', '', self::CLASS_REGULAR],
      ['if-none-match', '', self::CLASS_REGULAR],
      ['if-range', '', self::CLASS_REGULAR],
      ['if-unmodified-since', '', self::CLASS_REGULAR],
      ['last-modified', '', self::CLASS_UNMEMOIZABLE],
      ['link', '', self::CLASS_UNMEMOIZABLE],
      ['location', '', self::CLASS_UNMEMOIZABLE],
      ['max-forwards', '', self::CLASS_REGULAR],
      ['proxy-authenticate', '', self::CLASS_UNMEMOIZABLE],
      ['proxy-authorization', '', self::CLASS_UNMEMOIZABLE],
      ['range', '', self::CLASS_REGULAR],
      ['referer', '', self::CLASS_UNMEMOIZABLE],
      ['refresh', '', self::CLASS_UNMEMOIZABLE],
      ['retry-after', '', self::CLASS_UNMEMOIZABLE],
      ['server', '', self::CLASS_UNMEMOIZABLE],
      ['set-cookie', '', self::CLASS_UNMEMOIZABLE],
      ['strict-transport-security', '', self::CLASS_UNMEMOIZABLE],
      ['transfer-encoding', '', self::CLASS_INVALID],
      ['user-agent', '', self::CLASS_REGULAR],
      ['vary', '', self::CLASS_UNMEMOIZABLE],
      ['via', '', self::CLASS_REGULAR],
      ['www-authenticate', '', self::CLASS_UNMEMOIZABLE]
   ];

   // * Config
   // @ Hard ceiling for the dynamic table (the HEADER_TABLE_SIZE we advertise);
   //   a table-size update above it is a compression error (RFC 7541 §4.2).
   public int $limit;

   // * Data
   // # Dynamic table (decode side) — absolute insertion id → [name, value].
   //   An entry is the very pair `decode()` returns for it; its RFC size
   //   (name + value + 32) is recomputed when it is evicted.
   /** @var array<int, array{0: string, 1: string}> */
   #[Secret]
   protected array $dynamic;
   // # Pre-classified dynamic table for `expand()` — mutually exclusive with
   //   `$dynamic` (at most one is non-empty); absolute insertion id → [name, value, class].
   /** @var array<int, array{0: string, 1: string, 2: int}> */
   #[Secret]
   private array $classified;

   // * Metadata
   /**
    * Header-list octets of the last block `decode()` returned: the sum of
    * name + value + 32 over its fields (RFC 7541 §4.1), the measure its
    * `$max` caps. Meaningful only after a non-`null` return.
    */
   public private(set) int $total;
   /**
    * Whether the last decoded block exceeded the advisory `$max` cap
    * (`SETTINGS_MAX_HEADER_LIST_SIZE`). Reset at the start of every call; when
    * `true`, the block was still decoded to the end so the dynamic table stays
    * synchronized with the peer and `[]` was returned (`null` is reserved for
    * genuine HPACK compression errors, RFC 9113 §7 / §10.5.1).
    */
   public bool $overflow {
      get => ($this->generation & self::FLAG_OVERFLOW) !== 0;
   }
   // # Current effective maximum (≤ $limit; peer can lower it in-block)
   protected int $maximum;
   // # Current table octet size (entry sizes include the 32-octet overhead)
   protected int $size;
   // # Absolute insertion counter (newest entry id)
   protected int $inserted;
   // # One-slot `:path` memo: the Huffman octets of the last `:path` literal
   //   without indexing and their decoded value
   #[Secret]
   protected string $coded;
   #[Secret]
   protected string $plain;
   // # Pre-classified one-slot `:path` memo entry synchronized with `$coded`/`$plain`
   /** @var array{0: string, 1: string, 2: int} */
   #[Secret]
   private array $pathEntry;
   // # Monotonic generation bumped on every dynamic-table mutation or resize
   //   (invalidates per-connection HPACK header-block memos in O(1))
   private int $generation = 0;


   public function __construct (int $limit = 4096)
   {
      // * Config
      $this->limit = $limit;

      // * Data
      $this->dynamic = [];
      $this->classified = [];

      // * Metadata
      $this->total = 0;
      $this->maximum = $limit;
      $this->size = 0;
      $this->inserted = 0;
      $this->coded = '';
      $this->plain = '';
      $this->pathEntry = [':path', '', self::CLASS_PATH];
      $this->generation = 0;
   }

   /**
    * Decode a complete header block into ordered [name, value] pairs.
    *
    * Integers that fit their prefix — every index and length of an
    * ordinary request — are read inline; a table entry is returned as the
    * very pair the table holds, never copied. A `:path` literal without
    * indexing whose Huffman octets repeat the memoized ones is answered
    * from a one-slot memo (`recall()`). The list total is left in `$total`.
    *
    * @param string $block Concatenated HEADERS(+CONTINUATION) fragments.
    * @param int $max Decoded header-list octet cap (name + value + 32 each).
    *
    * @return null|array<int, array{0: string, 1: string}> `null` on compression error.
    */
   public function decode (string $block, int $max): null|array
   {
      if ($this->generation >= self::FLAG_OVERFLOW) {
         $this->generation &= self::GENERATION_MASK;
      }

      // ! Single-table invariant: migrate classified entries back to `$dynamic`
      if ($this->classified !== []) {
         foreach ($this->classified as $id => [$n, $v]) {
            $this->dynamic[$id] = [$n, $v];
         }
         $this->classified = [];
      }

      // !
      $table = self::TABLE;
      $fields = [];
      $offset = 0;
      $length = strlen($block);
      $total = 0;
      $begun = false;

      // @@
      while ($offset < $length) {
         $byte = ord($block[$offset]);

         if ($byte >= 0x80) {
            // # Indexed field (RFC 7541 §6.1)
            $index = $byte & 0x7f;
            if ($index === 0x7f) {
               $index = self::read($block, $length, $offset, 7);
               if ($index === null) {
                  return null;
               }
            }
            else if ($index === 0) {
               return null;
            }
            else {
               $offset++;
            }

            // @ Static 1..61, or dynamic 62.. (relative 1 = the newest insertion)
            $entry = $index <= 61
               ? $table[$index - 1]
               : ($this->dynamic[$this->inserted - $index + 62] ?? null);
            if ($entry === null) {
               return null;
            }
         }
         else if ($byte >= 0x40 || $byte < 0x20) {
            // # Literal with incremental indexing (RFC 7541 §6.2.1, 6-bit name
            //   index), without indexing or never indexed (§6.2.2/§6.2.3, 4-bit)
            $indexing = $byte >= 0x40;
            $mask = $indexing ? 0x3f : 0x0f;
            $index = $byte & $mask;
            if ($index === $mask) {
               $index = self::read($block, $length, $offset, $indexing ? 6 : 4);
               if ($index === null) {
                  return null;
               }
            }
            else {
               $offset++;
            }

            if ($index === 0) {
               $name = self::extract($block, $length, $offset);
            }
            else if ($index <= 61) {
               $name = $table[$index - 1][0] ?? null;
            }
            else {
               $name = $this->dynamic[$this->inserted - $index + 62][0] ?? null;
            }
            if ($name === null) {
               return null;
            }
            // @ A `:path` without indexing goes through the memo; never a
            //   never-indexed field (0x10-0x1f) nor one the table keeps
            $value = $byte < 0x10 && $name === ':path'
               ? $this->recall($block, $length, $offset)
               : self::extract($block, $length, $offset);
            if ($value === null) {
               return null;
            }

            $entry = [$name, $value];
            if ($indexing) {
               $this->insert($entry);
            }
         }
         else {
            // # Dynamic table size update (RFC 7541 §6.3)
            // ? Only allowed before the first field of a block (RFC 7541 §4.2)
            if ($begun) {
               return null;
            }
            $maximum = self::read($block, $length, $offset, 5);
            if ($maximum === null || $maximum > $this->limit) {
               return null;
            }
            $this->resize($maximum);
            continue;
         }

         // ? Enforce the advisory decoded header-list cap (SETTINGS_MAX_HEADER_LIST_SIZE):
         //   once crossed, stop retaining fields (preventing HPACK bomb allocation)
         //   while continuing to decode to the end so incremental indexing keeps the
         //   dynamic table synchronized with the peer (RFC 9113 §10.5.1) — preserving
         //   per-stream reset and sibling survival in HTTP/2 client sessions.
         //   (Server-side `expand()` additionally enforces the 8× CPU-amplification abort.)
         $total += strlen($entry[0]) + strlen($entry[1]) + 32;
         if ($total > $max) {
            $begun = true;
            $fields = [];
            if ($total > PHP_INT_MAX - 1_073_741_824 && $max < PHP_INT_MAX) {
               $total = $max + 1;
            }
            continue;
         }

         $begun = true;
         $fields[] = $entry;
      }

      $this->total = $total;
      if ($begun && $total > $max) {
         $this->generation |= self::FLAG_OVERFLOW;
      }

      // :
      return $fields;
   }

   /**
    * Apply a dynamic table size update: set the effective maximum and evict.
    */
   public function resize (int $maximum): void
   {
      $this->maximum = $maximum;
      $this->generation++;

      if ($this->classified !== []) {
         $oldest = $this->inserted - count($this->classified) + 1;
         while ($this->size > $maximum) {
            [$name, $value] = $this->classified[$oldest];
            $this->size -= strlen($name) + strlen($value) + 32;
            unset($this->classified[$oldest]);
            $oldest++;
         }
         return;
      }

      // @ Evict oldest entries until the table fits
      $oldest = $this->inserted - count($this->dynamic) + 1;
      while ($this->size > $maximum) {
         [$name, $value] = $this->dynamic[$oldest];
         $this->size -= strlen($name) + strlen($value) + 32;
         unset($this->dynamic[$oldest]);
         $oldest++;
      }
   }

   /**
    * Encode ordered [name, value] pairs as a context-free header block.
    *
    * Names must already be lowercase. Indexed representation for full static
    * matches; literal-without-indexing otherwise. No dynamic-table state is
    * created or referenced, so the output is cacheable and replayable.
    *
    * @param array<int, array{0: string, 1: string}> $fields
    */
   public static function encode (array $fields): string
   {
      // !
      $block = '';

      // @@
      foreach ($fields as [$name, $value]) {
         // ? Full static match → indexed field (single byte)
         $index = self::PAIRS["$name\x00$value"] ?? null;
         if ($index !== null) {
            $block .= chr(0x80 | $index);
            continue;
         }

         // ?: Name-only static match → literal without indexing, indexed name
         $index = self::NAMES[$name] ?? null;
         if ($index !== null) {
            $block .= self::write($index, 4, 0x00);
         }
         else {
            $block .= "\x00" . self::write(strlen($name), 7, 0x00) . $name;
         }

         $block .= self::write(strlen($value), 7, 0x00) . $value;
      }

      // :
      return $block;
   }

   /**
    * Insert a [name, value] entry into the dynamic table, evicting to fit
    * (RFC 7541 §4.4).
    *
    * @param array{0: string, 1: string} $entry
    */
   protected function insert (array $entry): void
   {
      if ($this->classified !== []) {
         foreach ($this->classified as $id => [$n, $v]) {
            $this->dynamic[$id] = [$n, $v];
         }
         $this->classified = [];
      }

      $size = strlen($entry[0]) + strlen($entry[1]) + 32;

      // ? An entry larger than the table maximum empties the table
      if ($size > $this->maximum) {
         $this->dynamic = [];
         $this->size = 0;
         $this->generation++;
         return;
      }

      // @ Evict oldest entries until the new entry fits
      $oldest = $this->inserted - count($this->dynamic) + 1;
      while ($this->size + $size > $this->maximum) {
         [$name, $value] = $this->dynamic[$oldest];
         $this->size -= strlen($name) + strlen($value) + 32;
         unset($this->dynamic[$oldest]);
         $oldest++;
      }

      $this->dynamic[++$this->inserted] = $entry;
      $this->size += $size;
      $this->generation++;
   }

   /**
    * Decode a prefixed integer (RFC 7541 §5.1), advancing `$offset`.
    *
    * @return null|int<0, max> `null` on truncation or overflow.
    */
   protected static function read (string $block, int $length, int &$offset, int $prefix): null|int
   {
      $mask = (1 << $prefix) - 1;
      $value = ord($block[$offset++]) & $mask;

      // ?: Fits in the prefix
      if ($value < $mask) {
         return $value;
      }

      // @@ Continuation octets (7 bits each, little-endian groups)
      $shift = 0;
      do {
         // ? Truncated block
         if ($offset >= $length) {
            return null;
         }
         // ? Overflow guard: at most 5 continuation octets (shifts 0, 7, 14, 21, 28),
         //   bounding the decoded integer to 2^35 - 1 above the prefix (RFC 7541 §5.1)
         if ($shift > 28) {
            return null;
         }

         $byte = ord($block[$offset++]);
         $value += ($byte & 0x7f) << $shift;
         $shift += 7;
      }
      while (($byte & 0x80) !== 0);

      if ($value < 0) {
         return null;
      }

      // :
      return $value;
   }

   /**
    * Decode a `:path` literal without indexing like `extract()`, through the
    * one-slot memo: Huffman octets that repeat the memoized ones return the
    * memoized value without decoding; any other Huffman literal under 127
    * octets is decoded and replaces the memo. Raw and longer literals go to
    * `extract()` and leave the memo as it is.
    *
    * A hit skips the Huffman decode, so its cost tells whether the octets
    * equal the previous `:path`'s: whole-value equality only, and only for
    * the last path decoded without indexing on this connection. A
    * never-indexed `:path` (0x10-0x1f) never reaches this method.
    *
    * @return null|string `null` on truncation or invalid Huffman coding.
    */
   protected function recall (string $block, int $length, int &$offset): null|string
   {
      // ? Truncated length octet
      if ($offset >= $length) {
         return null;
      }

      // ?: Raw, or a length past the 7-bit prefix: no memo
      $first = ord($block[$offset]);
      if ($first < 0x80 || $first === 0xff) {
         return self::extract($block, $length, $offset);
      }

      // ? Truncated payload
      $size = $first & 0x7f;
      $start = $offset + 1;
      if ($start + $size > $length) {
         return null;
      }

      // ?: The memoized octets again
      if ($size === strlen($this->coded) && substr_compare($block, $this->coded, $start, $size) === 0) {
         $offset = $start + $size;
         return $this->plain;
      }

      // @ Decode and memoize
      $coded = substr($block, $start, $size);
      $plain = Huffman::decode($coded);
      if ($plain === null) {
         return null;
      }
      $offset = $start + $size;
      $this->coded = $coded;
      $this->plain = $plain;
      $this->pathEntry = [
         ':path',
         $plain,
         strpbrk($plain, self::PSEUDO_VALUE_CTLS) === false
            ? self::CLASS_PATH
            : self::CLASS_INVALID
      ];

      // :
      return $plain;
   }

   /**
    * Decode a string literal (RFC 7541 §5.2), advancing `$offset`.
    *
    * @return null|string `null` on truncation or invalid Huffman coding.
    */
   protected static function extract (string $block, int $length, int &$offset): null|string
   {
      // ? Truncated length octet
      if ($offset >= $length) {
         return null;
      }

      // ! H flag and a 7-bit length, read inline when it fits the prefix
      $first = ord($block[$offset]);
      $size = $first & 0x7f;
      if ($size === 0x7f) {
         $size = self::read($block, $length, $offset, 7);
         if ($size === null) {
            return null;
         }
      }
      else {
         $offset++;
      }

      // ? Truncated payload
      if ($offset + $size > $length) {
         return null;
      }

      $string = substr($block, $offset, $size);
      $offset += $size;

      // ?:
      if ($first >= 0x80) {
         return Huffman::decode($string);
      }

      // :
      return $string;
   }

   /**
    * Encode a prefixed integer (RFC 7541 §5.1).
    */
   protected static function write (int $value, int $prefix, int $first): string
   {
      // ! An N-bit prefix (N <= 8) under the pattern bits of `$first`: every
      //   octet is a byte, so each `& 0xFF` below is a no-op
      $mask = (1 << $prefix) - 1;

      // ?: Fits in the prefix
      if ($value < $mask) {
         return chr(($first | $value) & 0xFF);
      }

      // @ Continuation octets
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

   /**
    * Classify a decoded request header field into an integer dispatch code
    * for `Decoder_HTTP2::resolve()` (RFC 9113 §8.2 / §8.3).
    */
   private static function classify (string $name, string $value): int
   {
      if ($name === '') {
         return self::CLASS_INVALID;
      }

      if ($name[0] === ':') {
         if (strpbrk($value, self::PSEUDO_VALUE_CTLS) !== false) {
            return self::CLASS_INVALID;
         }

         return match ($name) {
            ':method' => self::CLASS_METHOD,
            ':scheme' => self::CLASS_SCHEME,
            ':path' => self::CLASS_PATH,
            ':authority' => self::CLASS_AUTHORITY,
            default => self::CLASS_INVALID,
         };
      }

      if (
         strspn($name, self::FIELD_NAME) !== strlen($name)
         || strpbrk($value, self::FIELD_VALUE_CTLS) !== false
         || isSet(self::FORBIDDEN[$name])
      ) {
         return self::CLASS_INVALID;
      }

      if ($name === 'te') {
         return $value === 'trailers' ? self::CLASS_REGULAR : self::CLASS_INVALID;
      }

      if ($name === 'content-length') {
         return self::CLASS_CONTENT_LENGTH;
      }

      // :
      return isSet(self::MEMOIZABLE[$name])
         ? self::CLASS_REGULAR
         : self::CLASS_UNMEMOIZABLE;
   }

   /**
    * Insert a pre-classified `[name, value, class]` entry into the classified
    * dynamic table (`$classified` only — `$dynamic` stays empty under the
    * single-table invariant), evicting to fit (RFC 7541 §4.4).
    *
    * @param array{0: string, 1: string, 2: int} $entry
    */
   private function store (array $entry): void
   {
      $size = strlen($entry[0]) + strlen($entry[1]) + 32;

      // ? An entry larger than the table maximum empties the table
      if ($size > $this->maximum) {
         $this->classified = [];
         $this->size = 0;
         $this->generation++;
         return;
      }

      // @ Evict oldest entries until the new entry fits
      $oldest = $this->inserted - count($this->classified) + 1;
      while ($this->size + $size > $this->maximum) {
         [$name, $value] = $this->classified[$oldest];
         $this->size -= strlen($name) + strlen($value) + 32;
         unset($this->classified[$oldest]);
         $oldest++;
      }

      $this->classified[++$this->inserted] = $entry;
      $this->size += $size;
      $this->generation++;
   }

   /**
    * Pre-classified counterpart of `recall()` for `expand()`: returns the
    * `[name, value, class]` tuple directly from `$pathEntry` on memo hit
    * with zero allocations and zero `strpbrk()` scans.
    *
    * @return null|array{0: string, 1: string, 2: int} `null` on truncation or invalid Huffman coding.
    */
   private function remember (string $block, int $length, int &$offset): null|array
   {
      // ? Truncated length octet
      if ($offset >= $length) {
         return null;
      }

      // ?: Raw, or a length past the 7-bit prefix: no memo
      $first = ord($block[$offset]);
      if ($first < 0x80 || $first === 0xff) {
         $value = self::extract($block, $length, $offset);
         if ($value === null) {
            return null;
         }

         return [
            ':path',
            $value,
            strpbrk($value, self::PSEUDO_VALUE_CTLS) === false
               ? self::CLASS_PATH
               : self::CLASS_INVALID
         ];
      }

      // ? Truncated payload
      $size = $first & 0x7f;
      $start = $offset + 1;
      if ($start + $size > $length) {
         return null;
      }

      // ?: The memoized octets again
      if ($size === strlen($this->coded) && substr_compare($block, $this->coded, $start, $size) === 0) {
         $offset = $start + $size;
         return $this->pathEntry;
      }

      // @ Decode, classify, and memoize
      $coded = substr($block, $start, $size);
      $plain = Huffman::decode($coded);
      if ($plain === null) {
         return null;
      }
      $offset = $start + $size;
      $this->coded = $coded;
      $this->plain = $plain;
      $this->pathEntry = [
         ':path',
         $plain,
         strpbrk($plain, self::PSEUDO_VALUE_CTLS) === false
            ? self::CLASS_PATH
            : self::CLASS_INVALID
      ];

      // :
      return $this->pathEntry;
   }

   /**
    * Decode a complete header block into ordered `[name, value, class]`
    * tuples for `Decoder_HTTP2::resolve()` (exact RFC 7541 parity with
    * `decode()`, pre-classifying static, dynamic, and `:path`-memoized fields
    * once at decode/insert time).
    *
    * Sets `$generation` to the live dynamic-table generation when the block is
    * safe to memoize — carrying only pseudo-headers and allowlisted regular
    * headers (`MEMOIZABLE`, plus `content-length` and `te: trailers`) with no
    * never-indexed literals (`0x10..0x1f`), incremental indexing (`0x40..0x7f`),
    * or dynamic table-size updates (`0x20..0x3f`) — or `-1` otherwise.
    *
    * @param string $block Concatenated HEADERS(+CONTINUATION) fragments.
    * @param int $max Decoded header-list octet cap (name + value + 32 each).
    * @param int &$generation Output cacheability generation (`-1` when uncacheable or on error).
    *
    * @return null|array<int, array{0: string, 1: string, 2: int}> `null` on compression error.
    */
   private static function expand (self $HPACK, string $block, int $max, int &$generation = -1): null|array // @phpstan-ignore method.unused (invoked via Closure::bind from Decoder_HTTP2)
   {
      if ($HPACK->generation >= self::FLAG_OVERFLOW) {
         $HPACK->generation &= self::GENERATION_MASK;
      }
      $generation = -1;
      $cacheable = true;

      // ! Single-table invariant: migrate any `$dynamic` entries into `$classified`
      if ($HPACK->dynamic !== []) {
         foreach ($HPACK->dynamic as $id => [$n, $v]) {
            $HPACK->classified[$id] = [$n, $v, self::classify($n, $v)];
         }
         $HPACK->dynamic = [];
      }

      // !
      $table = self::STATIC_ENTRIES;
      $fields = [];
      $offset = 0;
      $length = strlen($block);
      $total = 0;
      $begun = false;

      // @@
      while ($offset < $length) {
         $byte = ord($block[$offset]);

         if ($byte >= 0x80) {
            // # Indexed field (RFC 7541 §6.1)
            $index = $byte & 0x7f;
            if ($index === 0x7f) {
               $index = self::read($block, $length, $offset, 7);
               if ($index === null) {
                  return null;
               }
            }
            else if ($index === 0) {
               return null;
            }
            else {
               $offset++;
            }

            // @ Static 1..61, or dynamic 62.. (relative 1 = the newest insertion)
            $entry = $index <= 61
               ? $table[$index - 1]
               : ($HPACK->classified[$HPACK->inserted - $index + 62] ?? null);
            if ($entry === null) {
               return null;
            }
         }
         else if ($byte >= 0x40 || $byte < 0x20) {
            // # Literal with incremental indexing (RFC 7541 §6.2.1, 6-bit name
            //   index), without indexing or never indexed (§6.2.2/§6.2.3, 4-bit)
            $indexing = $byte >= 0x40;
            // ? Incremental indexing (0x40..0x7f) mutates table; never-indexed (0x10..0x1f) is sensitive
            if ($byte >= 0x10) {
               $cacheable = false;
            }
            $mask = $indexing ? 0x3f : 0x0f;
            $index = $indexing ? ($byte & 0x3f) : ($byte & 0x0f);
            if ($index === $mask) {
               $index = self::read($block, $length, $offset, $indexing ? 6 : 4);
               if ($index === null) {
                  return null;
               }
            }
            else {
               $offset++;
            }

            if ($index === 0) {
               $name = self::extract($block, $length, $offset);
               if ($name === null) {
                  return null;
               }
               if ($byte < 0x10 && $name === ':path') {
                  $entry = $HPACK->remember($block, $length, $offset);
                  if ($entry === null) {
                     return null;
                  }
               }
               else {
                  $value = self::extract($block, $length, $offset);
                  if ($value === null) {
                     return null;
                  }
                  $entry = [$name, $value, self::classify($name, $value)];
               }
            }
            else if ($index <= 61) {
               $static = $table[$index - 1];
               $name = $static[0];
               $nameClass = $static[2];
               if ($byte < 0x10 && $nameClass === self::CLASS_PATH) {
                  $entry = $HPACK->remember($block, $length, $offset);
                  if ($entry === null) {
                     return null;
                  }
               }
               else {
                  $value = self::extract($block, $length, $offset);
                  if ($value === null) {
                     return null;
                  }
                  if ($nameClass === self::CLASS_INVALID) {
                     $class = self::CLASS_INVALID;
                  }
                  else if ($nameClass >= self::CLASS_METHOD) {
                     $class = strpbrk($value, self::PSEUDO_VALUE_CTLS) === false
                        ? $nameClass
                        : self::CLASS_INVALID;
                  }
                  else {
                     $class = strpbrk($value, self::FIELD_VALUE_CTLS) === false
                        ? $nameClass
                        : self::CLASS_INVALID;
                  }
                  $entry = [$name, $value, $class];
               }
            }
            else {
               $dyn = $HPACK->classified[$HPACK->inserted - $index + 62] ?? null;
               if ($dyn === null) {
                  return null;
               }
               $name = $dyn[0];
               if ($byte < 0x10 && $name === ':path') {
                  $entry = $HPACK->remember($block, $length, $offset);
                  if ($entry === null) {
                     return null;
                  }
               }
               else {
                  $value = self::extract($block, $length, $offset);
                  if ($value === null) {
                     return null;
                  }
                  $entry = [$name, $value, self::classify($name, $value)];
               }
            }

            if ($indexing) {
               $HPACK->store($entry);
            }
         }
         else {
            // # Dynamic table size update (RFC 7541 §6.3)
            $cacheable = false;
            // ? Only allowed before the first field of a block (RFC 7541 §4.2)
            if ($begun) {
               return null;
            }
            $maximum = self::read($block, $length, $offset, 5);
            if ($maximum === null || $maximum > $HPACK->limit) {
               return null;
            }
            $HPACK->resize($maximum);
            continue;
         }

         // ? Enforce the advisory decoded header-list cap (SETTINGS_MAX_HEADER_LIST_SIZE):
         //   stop retaining fields on moderate overflow while decoding to the end so
         //   incremental indexing stays synchronized (RFC 9113 §10.5.1), and abort
         //   extreme CPU-amplification overflows (`> 8 × $max`) fail-closed.
         $total += strlen($entry[0]) + strlen($entry[1]) + 32;
         if ($total > $max) {
            $begun = true;
            $cacheable = false;
            $fields = [];
            if ($max > 0 && $max <= self::OVERFLOW_CEILING && $total > $max * self::OVERFLOW_FACTOR) {
               $HPACK->total = $total;
               $HPACK->generation |= self::FLAG_OVERFLOW;
               $generation = -1;

               return null;
            }
            if ($total > PHP_INT_MAX - 1_073_741_824 && $max < PHP_INT_MAX) {
               $total = $max + 1;
            }
            continue;
         }

         // ? Never memoize blocks carrying non-allowlisted or invalid fields
         if ($entry[2] <= 0) {
            $cacheable = false;
         }

         $begun = true;
         $fields[] = $entry;
      }

      $HPACK->total = $total;
      if ($begun && $total > $max) {
         $HPACK->generation |= self::FLAG_OVERFLOW;
      }
      $generation = ($cacheable && $HPACK->generation >= 0) ? $HPACK->generation : -1;

      // :
      return $fields;
   }
}
