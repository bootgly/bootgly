<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;


use const PHP_MAXPATHLEN;
use const SEEK_END;
use const UPLOAD_ERR_CANT_WRITE;
use const UPLOAD_ERR_FORM_SIZE;
use const UPLOAD_ERR_NO_FILE;
use function array_walk_recursive;
use function basename;
use function bin2hex;
use function chmod;
use function count;
use function disk_free_space;
use function explode;
use function fclose;
use function fopen;
use function fseek;
use function fstat;
use function ftell;
use function fwrite;
use function ini_get;
use function intdiv;
use function is_callable;
use function is_dir;
use function is_file;
use function is_numeric;
use function is_string;
use function ltrim;
use function max;
use function min;
use function mkdir;
use function parse_str;
use function preg_replace;
use function random_bytes;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;
use function substr_compare;
use function substr_count;
use function time;
use function trim;
use function unlink;
use function urlencode;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ABI\Context;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Disconnecting;
use Bootgly\WPI\Endpoints\Servers\Packages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCP_Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


class Decoder_Downloading extends Decoders implements Disconnecting
{
   // * Config
   //   Absolute multipart body decode deadline in seconds (H-HSC-19):
   //   anchored to `$decoded` (set once in `init()`), never refreshed per packet.
   public const int BODY_DEADLINE = 60;

   /**
    * Conservative allowance, in bytes, for ONE node of a map `parse_str()`
    * materializes. Multipart names keep PHP bracket semantics, so a single
    * part named `a[b][c]` becomes a chain of nested arrays — the cost is per
    * NODE, not per part, and it is dominated by the hashtable each node
    * allocates rather than by the characters of the name.
    *
    * Measured at 409-419 bytes per node for the containers alone, but the
    * decode call that produces them carries scratch the map terms cannot see —
    * ~748 bytes per node once that is included. 1 KiB keeps the bound above
    * every measurement and scales with the shape instead of inflating a flat
    * margin, which would put small-budget deployments out of reach.
    */
   private const int NODE_OVERHEAD = 1024;
   /**
    * Conservative allowance, in bytes, for ONE key/value slot inside an
    * existing hashtable — the bucket plus the string headers around it.
    *
    * Measured at up to ~77 bytes per retained field entry on PHP 8.4 once the
    * packed-array growth steps are amortized; 96 stays above that.
    */
   private const int ENTRY_OVERHEAD = 96;
   /**
    * Conservative FIXED margin, in bytes, charged once per non-empty map —
    * whether retained here or produced at completion.
    *
    * Per-byte and per-entry terms alone go negative on small inputs: the root
    * hashtable, the string headers, the parser's own scratch and the
    * allocator's rounding do not scale with the payload. Measured worst-case
    * floors were ~1.4 KiB for a produced map and ~5.0 KiB for retained
    * containers; 16 KiB keeps a wide margin across shapes and PHP builds, and
    * costs at most a fraction of a percent of the worker ceiling.
    */
   private const int MAP_OVERHEAD = 16 * 1024;
   /**
    * Slots in one `$files` record: `name`, `tmp_name`, `size`, `error` and
    * `type`. Fixed by the literal that builds the record; a sixth key belongs
    * here too, or empty parts stop being priced for what they really cost.
    */
   private const int RECORD_SLOTS = 5;
   /**
    * Zend's small allocation size classes. A request that fits none of them
    * is served from whole 4 KiB pages instead. Mirrors `ZEND_MM_BINS` so a
    * retained string can be priced for the block it occupies rather than for
    * the bytes it carries.
    *
    */
   /**
    * Octets `urlencode()` leaves at one byte — the unreserved set plus the
    * space it maps to `+`.
    */
   private const string UNRESERVED =
      'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.- ';
   /** Plain field-name octets `urlencode()` leaves byte-for-byte identical (no space, no `[`). */
   private const string PLAIN_NAME =
      'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_.-';

   // * Data
   private string $boundary;

   //   Owning Request, bound at the decoder install site in Request::decode():
   //   body continuations must never resolve the worker-global Request —
   //   another connection may replace or claim it between transport reads.
   public Request $Request;
   //   Status of the refusal, for an owner that answers it itself: an HTTP/2
   //   stream, whose package takes no HTTP/1.1 bytes. `0` while not refused.
   public protected(set) int $refused = 0;
   private string $tailBuffer = '';
   //   Whether tail byte zero is still a proved multipart line start. It is
   //   true at absolute body offset zero and for a candidate already found
   //   after CRLF; generic preamble truncation revokes that provenance.
   private bool $tailAnchored = true;
   private string $headerBuffer = '';
   private string $fieldBuffer = '';
   // Raw values are retained once; the encoded string carries only each
   // field name and its index so parse_str() can preserve bracket semantics.
   /** @var array<int,string> */
   private array $fields = [];
   private string $fieldsEncoded = '';
   /** @var array<int,array<string,bool|int|string>> */
   private array $files = [];
   /** @var array<int,string> */
   private array $filesKeys = [];
   private string $currentFieldName = '';
   //   A tempfile exists before its metadata record can be committed. Keep
   //   that narrow transaction window decoder-owned so abort()/destruction can
   //   always reclaim the exact path.
   private string $pendingFile = '';
   /** @var resource|null */
   private $fileHandler = null;

   // * Metadata
   //   Whether suspend() closed the file of the current part: decode() opens
   //   it again before it reads anything.
   private bool $suspended = false;
   //   Share of the worker-wide unfinished-body budget held by this decoder.
   //   File parts stream to disk under `Downloads`, but TEXT parts are kept in
   //   memory (`$fieldBuffer` plus the completed values in `$fields`), so they
   //   belong to the same in-memory ceiling the other HTTP/1 body decoders draw
   //   on. `$fieldsSize` is their exact retained total.
   public protected(set) Bodies $Bodies;
   private int $decoded = 0;
   private int $state = self::STATE_BOUNDARY_START;
   private int $downloaded = 0;
   private int $currentFileSize = 0;
   private int $currentFieldSize = 0;
   private int $fieldsSize = 0;
   //   Heap the COMPLETED field values occupy, in allocator blocks rather than
   //   logical bytes. `$fieldsSize` stays logical because it enforces the
   //   per-request `maxBodySize` policy cap; this one prices memory.
   private int $fieldsBlocks = 0;
   //   Heap the keys `parse_str()` will DECODE BACK occupy, in allocator
   //   blocks. The encoded aggregate cannot bound them: decoding never expands
   //   the bytes, but a 4,072-byte key still crosses the 4 KiB size class into
   //   two pages, so the logical length under-prices it by a whole page.
   private int $keysBlocks = 0;
   //   Ceilings `parse_str()` enforces by silently discarding input. Read once
   //   per request so the hot path never touches the INI table.
   private int $variables = 0;
   private int $nesting = 0;
   //   Map nodes `parse_str()` will materialize at completion: one per part
   //   plus one per bracket level in its name. Counted from the RAW names as
   //   they are accepted, so nesting is priced before the expansion exists.
   private int $nodes = 0;
   //   Bytes of retained per-file metadata (upload key plus the client-supplied
   //   strings in each entry). The only array term `measure()` cannot read from
   //   a live string, kept as a counter so pricing stays O(1); it grows at the
   //   single site that appends to `$filesKeys`/`$files`.
   private int $filesSize = 0;
   private int $fieldsCount = 0;
   private int $filesCount = 0;
   private int $bytesSinceDiskCheck = 0;
   private bool $parsed = false;
   private bool $finished = false;
   private bool $aborted = false;

   // # States
   private const int STATE_BOUNDARY_START  = 0;
   private const int STATE_PART_HEADER     = 1;
   private const int STATE_PART_BODY_FILE  = 2;
   private const int STATE_PART_BODY_FIELD = 3;
   // # Multipart delimiter classification
   //   A non-negative result is the first byte after a valid next-part line.
   private const int DELIMITER_INVALID    = -1;
   private const int DELIMITER_INCOMPLETE = -2;
   private const int DELIMITER_CLOSED     = -3;
   private const string DELIMITER_PADDING = " \t";
   // # Part headers (RFC 9110 §5.6, RFC 7578 §4.2)
   /** `tchar` — field names, parameter names and unquoted parameter values. */
   private const string TCHAR =
      '!#$%&\'*+-.^_`|~'
      . '0123456789'
      . 'ABCDEFGHIJKLMNOPQRSTUVWXYZ'
      . 'abcdefghijklmnopqrstuvwxyz';
   /** Control octets a field value never carries (HTAB aside). */
   private const string CTL =
      "\x00\x01\x02\x03\x04\x05\x06\x07\x08\x0A\x0B\x0C\x0D\x0E\x0F"
      . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F"
      . "\x7F";
   /** `OWS` — optional whitespace around field values and parameter delimiters. */
   private const string OWS = " \t";
   /** Prefix and forbidden octets for the single-line `Content-Disposition: form-data; name="..."` fast path. */
   private const string FAST_DISPOSITION_PREFIX = 'Content-Disposition: form-data; name="';
   private const string FAST_NAME_FORBIDDEN = '"\\' . self::CTL;


   public function init (string $boundary): void
   {
      // * Config
      $this->boundary = $boundary;

      // * Metadata
      $this->Bodies = new Bodies;
      // ! What `parse_str()` will ACTUALLY materialize at completion. Beyond
      //   these it silently drops variables — the whole point of shaping the
      //   maps is lost, and the ledger has already paid for them.
      $this->variables = (int) ini_get('max_input_vars');
      $this->nesting = (int) ini_get('max_input_nesting_level');

      // * Data
      $this->tailBuffer = '';
      $this->tailAnchored = true;
      $this->headerBuffer = '';
      $this->fieldBuffer = '';
      $this->fields = [];
      $this->fieldsEncoded = '';
      $this->files = [];
      $this->filesKeys = [];
      $this->currentFieldName = '';
      $this->pendingFile = '';
      $this->fileHandler = null;

      // * Metadata
      $this->decoded = time();
      $this->state = self::STATE_BOUNDARY_START;
      $this->downloaded = 0;
      $this->currentFileSize = 0;
      $this->currentFieldSize = 0;
      $this->fieldsSize = 0;
      $this->fieldsBlocks = 0;
      $this->keysBlocks = 0;
      $this->filesSize = 0;
      $this->nodes = 0;
      $this->fieldsCount = 0;
      $this->filesCount = 0;
      $this->bytesSinceDiskCheck = 0;
      $this->suspended = false;
      $this->parsed = false;
      $this->finished = false;
      $this->aborted = false;
   }

   /**
    * Feed initial body data from the first buffer into the streaming decoder.
    */
   public function feed (string $data): void
   {
      $length = strlen($data);
      $buffer = $this->tailBuffer . $data;
      $boundaryLen = strlen($this->boundary);
      $position = self::locate(
         $buffer,
         $this->boundary,
         $this->tailAnchored
      );

      if ($position === false) {
         // ! The initial transport event follows the same bounded-preamble
         //   rule as continuation reads. Preserve CRLF plus any boundary
         //   prefix that may complete in the next event.
         $tailLength = $boundaryLen + 2;
         if (strlen($buffer) > $tailLength) {
            $this->tailBuffer = substr($buffer, -$tailLength);
            $this->tailAnchored = false;
         }
         else {
            $this->tailBuffer = $buffer;
         }
      }
      else {
         // @ A boundary is already present: discard only its preamble. Bytes
         //   after the match may contain part headers/body and must be parsed
         //   by the normal state machine on the next read.
         $this->tailBuffer = substr($buffer, $position);
         $this->tailAnchored = true;
      }

      $this->downloaded += $length;
   }

   /**
    * Heap a retained string of `$bytes` payload actually occupies.
    *
    * Zend serves any block over 3 KiB from whole 4 KiB pages, and a
    * `zend_string` needs its 24-byte header plus a NUL on top of the payload.
    * So a 4,072-byte value occupies 8,192 bytes — charging its logical length
    * lets a peer pick exactly that cliff and hold ~2x what the ledger admitted
    * (measured 8,491,664 bytes held against 4,317,936 admitted over 1,024
    * fields, cross-checked against VmRSS). Below the page threshold the
    * small-bin rounding is a few dozen bytes and the fixed margins cover it.
    */
   private static function block (int $bytes): int
   {
      // ! zend_string is its 24-byte header plus the payload and a NUL, and
      //   the chunk's own bookkeeping rides along — which is what pushes a
      //   request sitting just under a boundary into the next class.
      $needed = $bytes + 57;

      // ?: O(1) exact match for `ZEND_MM_BINS` (`self::BLOCKS`) without a loop.
      if ($needed <= 64) {
         return 64;
      }
      if ($needed <= 128) {
         return ($needed + 15) & ~15;
      }
      if ($needed <= 256) {
         return ($needed + 31) & ~31;
      }
      if ($needed <= 512) {
         return ($needed + 63) & ~63;
      }
      if ($needed <= 1024) {
         return ($needed + 127) & ~127;
      }
      if ($needed <= 2048) {
         return ($needed + 255) & ~255;
      }
      if ($needed <= 3072) {
         return ($needed + 511) & ~511;
      }

      // ? Above the largest bin the allocator serves whole pages — and a
      //   string needing more than half a 2 MiB chunk takes the whole chunk.
      return max((intdiv($needed, 4096) + 1) * 4096, Buffers::weigh($bytes));
   }

   /**
    * Every byte this decoder still holds in memory for an unfinished request.
    *
    * Derived from live state rather than from a single running counter: an
    * accounting that tracks only the field VALUES silently excludes the wire
    * carried between reads, the part header, and the attacker-controlled names
    * kept beside the values — each of which was, in turn, a real bypass. A new
    * buffer added to this class is priced the moment it is listed here.
    *
    * `$fieldsSize` already covers both the current value and the completed
    * ones, so `$fieldBuffer` must NOT be added again.
    */
   private function measure (): int
   {
      // ! The CONTAINERS holding those strings count too. Pricing only bytes
      //   lets a peer retain hundreds of empty file parts — each record is its
      //   own hashtable — while the ledger sees almost nothing. They live for
      //   as long as the request is unfinished, so they belong here and not
      //   only in the completion projection, which a peer reaches by never
      //   sending the terminal boundary.
      //   Each non-empty container also costs a FIXED amount that scales with
      //   nothing — its root hashtable, the allocator's rounding, the string
      //   headers — so a purely per-entry price goes short on small inputs.
      $containers = ((count($this->fields) + count($this->filesKeys))
            * self::ENTRY_OVERHEAD)
         + (count($this->files)
            * (self::NODE_OVERHEAD + (self::RECORD_SLOTS * self::ENTRY_OVERHEAD)))
         + ($this->fields === [] ? 0 : self::MAP_OVERHEAD)
         + ($this->filesKeys === [] ? 0 : self::MAP_OVERHEAD)
         + ($this->files === [] ? 0 : self::MAP_OVERHEAD);

      return $this->fieldsBlocks
         + self::block(strlen($this->fieldBuffer))
         + $this->filesSize
         + self::block(strlen($this->tailBuffer))
         + self::block(strlen($this->headerBuffer))
         + self::block(strlen($this->fieldsEncoded))
         + self::block(strlen($this->currentFieldName))
         + $containers;
   }

   /**
    * Heap the components of one multipart NAME occupy once `parse_str()` has
    * decoded it back.
    *
    * A structured name is not one string on the other side: `a[b][c]` becomes
    * a separate key string per bracket segment, and each of them crosses the
    * allocator's size classes on its own. Charging one block for the whole
    * name under-prices `4072[4072]` by an entire page per segment.
    */
   /**
    * Length `urlencode()` would produce for `$name`, computed WITHOUT producing
    * it — the reservation has to precede that allocation, and a blanket 3x
    * bound would over-charge every plain name by triple.
    *
    * `urlencode()` keeps `[A-Za-z0-9_.-]`, maps a space to `+` (still one
    * byte) and expands everything else to `%XX`.
    */
   private static function expand (string $name): int
   {
      // !
      $length = strlen($name);
      $kept = 0;
      $offset = 0;

      // @@ Alternate runs of kept and expanded octets; strspn/strcspn scan
      //    in place, so nothing is allocated here.
      while ($offset < $length) {
         $run = strspn($name, self::UNRESERVED, $offset);

         if ($run > 0) {
            $kept += $run;
            $offset += $run;

            continue;
         }

         $offset += strcspn($name, self::UNRESERVED, $offset);
      }

      // :
      return $kept + (($length - $kept) * 3);
   }

   private static function weigh (string $name): int
   {
      // ! Scanned, never split: `substr()`/`explode()` would allocate the very
      //   strings this is supposed to price BEFORE the reservation clears.
      $length = strlen($name);
      $bracket = strpos($name, '[');

      // ?: A flat name is a single key
      if ($bracket === false) {
         return self::block($length);
      }

      // ! The base key, then one per `[...]` segment
      $blocks = self::block($bracket);
      $offset = $bracket + 1;

      // @@
      while ($offset <= $length) {
         $close = strpos($name, ']', $offset);
         $next = strpos($name, '[', $offset);

         if ($close === false) {
            $close = $next === false ? $length : $next;
         }
         else if ($next !== false && $next < $close) {
            $close = $next;
         }

         $blocks += self::block($close - $offset);

         if ($next === false) {
            break;
         }
         $offset = $next + 1;
      }

      // :
      return $blocks;
   }

   /**
    * Locate the first dash-boundary that starts a multipart line.
    *
    * The initial state may contain a preamble, so searching for the bare token
    * is insufficient: an inline occurrence is ordinary preamble text. The
    * body states search for CRLF plus the token and therefore need no second
    * anchor check.
    */
   private static function locate (
      string $data,
      string $boundary,
      bool $anchored,
      int $offset = 0
   ): int|false
   {
      if (
         $anchored
         && (
            $offset === 0
               ? str_starts_with($data, $boundary)
               : substr_compare($data, $boundary, $offset, strlen($boundary)) === 0
         )
      ) {
         return $offset;
      }

      // ? Frame has already excluded CR/LF from the boundary value. Searching
      //   the anchored needle once in C skips every inline preamble occurrence
      //   without an attacker-amplifiable PHP loop.
      $position = strpos($data, "\r\n{$boundary}", $offset);

      return $position === false ? false : $position + 2;
   }

   /**
    * Retain a constant-size canonical prefix for an incomplete delimiter.
    *
    * RFC transport padding is unbounded. Keeping its complete run would copy
    * and rescan an attacker-growing string on every transport fragment. Once
    * classify() has proved every available suffix byte valid but incomplete,
    * one SP preserves the padding phase and one CR preserves a split CRLF.
    */
   private static function retain (
      string $data,
      int $position,
      int $offset,
      int $length
   ): string
   {
      $candidate = substr($data, $position, $offset - $position);
      if ($offset >= $length) {
         return $candidate;
      }

      $first = $data[$offset];
      if ($first === '-') {
         $candidate .= '-';
         $offset++;
         if ($offset >= $length) {
            return $candidate;
         }

         // ? classify() only returns INCOMPLETE here after proving the second
         //   close hyphen. Preserve that phase without retaining its padding.
         $candidate .= '-';
         $offset++;
         if ($offset >= $length) {
            return $candidate;
         }
      }

      // ? An incomplete suffix beginning with padding can contain only more
      //   padding and, optionally, one terminal CR already validated above.
      if ($data[$offset] === ' ' || $data[$offset] === "\t") {
         $candidate .= ' ';
      }

      return $candidate . ($data[$length - 1] === "\r" ? "\r" : '');
   }

   /**
    * Classify the bytes immediately following one complete dash-boundary.
    *
    * A valid next-part delimiter is optional SP/HTAB transport padding plus
    * CRLF. A closing delimiter adds `--` before that padding and may end with
    * the declared body instead of CRLF. The common zero-padding path uses
    * direct byte comparisons; strspn() runs only when padding is present.
    *
    * @return int A non-negative next-part offset or DELIMITER_* state.
    */
   private static function classify (
      string $data,
      int $offset,
      int $length,
      bool $complete
   ): int
   {
      if ($offset >= $length) {
         return $complete
            ? self::DELIMITER_INVALID
            : self::DELIMITER_INCOMPLETE;
      }

      // ? The overwhelmingly common next-part suffix is immediate CRLF.
      //   Return from that two-byte path before initializing close/padding
      //   state or calling a scanning primitive.
      $first = $data[$offset];
      if ($first === "\r") {
         if ($offset + 1 >= $length) {
            return $complete
               ? self::DELIMITER_INVALID
               : self::DELIMITER_INCOMPLETE;
         }

         return $data[$offset + 1] === "\n"
            ? $offset + 2
            : self::DELIMITER_INVALID;
      }

      $closing = false;
      if ($first === '-') {
         // ?: A leading hyphen can only begin the closing `--`. One trailing
         //   hyphen is incomplete until another transport read proves otherwise.
         if ($offset + 1 >= $length) {
            return $complete
               ? self::DELIMITER_INVALID
               : self::DELIMITER_INCOMPLETE;
         }
         if ($data[$offset + 1] !== '-') {
            return self::DELIMITER_INVALID;
         }

         $closing = true;
         $offset += 2;
      }
      else if ($first !== ' ' && $first !== "\t") {
         return self::DELIMITER_INVALID;
      }

      // ? RFC 2046 transport-padding. Keep the zero-padding hot path in PHP
      //   above; scan a present padding run once in C.
      if (
         $offset < $length
         && ($data[$offset] === ' ' || $data[$offset] === "\t")
      ) {
         $offset += strspn($data, self::DELIMITER_PADDING, $offset);
      }

      if ($offset >= $length) {
         if ($closing && $complete) {
            return self::DELIMITER_CLOSED;
         }

         return $complete
            ? self::DELIMITER_INVALID
            : self::DELIMITER_INCOMPLETE;
      }

      if ($data[$offset] !== "\r") {
         return self::DELIMITER_INVALID;
      }
      if ($offset + 1 >= $length) {
         return $complete
            ? self::DELIMITER_INVALID
            : self::DELIMITER_INCOMPLETE;
      }
      if ($data[$offset + 1] !== "\n") {
         return self::DELIMITER_INVALID;
      }

      return $closing
         ? self::DELIMITER_CLOSED
         : $offset + 2;
   }

   /**
    * Parse one multipart part's header block — RFC 7578 §4.2 over the
    * RFC 9110 field-line grammar.
    *
    * Every line must be a field (`token ":" OWS value OWS`, no control octets
    * but HTAB). `Content-Disposition` must be `form-data` with a non-empty
    * `name`; its parameters come in any order, as tokens or quoted strings,
    * and `filename*` or any other parameter is ignored. A repeated
    * `Content-Disposition`, `Content-Type`, `name` or `filename` is refused:
    * parsers disagree on which copy wins.
    *
    * @return null|array{name:string,filename:null|string,type:string}
    *         null when the block does not describe a valid form-data part.
    */
   private static function parse (string $block): null|array
   {
      // ? RFC-exact fast path for the single-line `Content-Disposition: form-data; name="..."`
      //   header block (no escapes, no CTLs/newlines, no extra params, non-empty name).
      $blockLen = strlen($block);
      if (
         $blockLen > 39
         && $block[$blockLen - 1] === '"'
         && str_starts_with($block, self::FAST_DISPOSITION_PREFIX)
      ) {
         $nameLen = $blockLen - 39;
         if (strcspn($block, self::FAST_NAME_FORBIDDEN, 38, $nameLen) === $nameLen) {
            return [
               'name' => substr($block, 38, $nameLen),
               'filename' => null,
               'type' => '',
            ];
         }
      }

      // !
      $disposition = null;
      $type = null;

      // @@ One field line at a time
      foreach (explode("\r\n", $block) as $line) {
         $colon = strpos($line, ':');

         // ? A field name is a non-empty token — a folded, empty or
         //   colon-less line is not a field
         if ($colon === false || $colon === 0 || strspn($line, self::TCHAR) !== $colon) {
            return null;
         }

         $value = trim(substr($line, $colon + 1), self::OWS);
         if (strcspn($value, self::CTL) !== strlen($value)) {
            return null;
         }

         switch (strtolower(substr($line, 0, $colon))) {
            case 'content-disposition':
               if ($disposition !== null) {
                  return null;
               }
               $disposition = $value;
               break;
            case 'content-type':
               if ($type !== null) {
                  return null;
               }
               $type = $value;
               break;
         }
      }

      // ? Every part carries a form-data disposition
      if ($disposition === null) {
         return null;
      }
      $length = strlen($disposition);
      $offset = strspn($disposition, self::TCHAR);
      if (strcasecmp(substr($disposition, 0, $offset), 'form-data') !== 0) {
         return null;
      }

      $name = null;
      $filename = null;

      // @@ One `;`-introduced parameter per iteration
      while (true) {
         $offset += strspn($disposition, self::OWS, $offset);
         if ($offset >= $length) {
            break;
         }
         if ($disposition[$offset] !== ';') {
            return null;
         }
         $offset++;
         $offset += strspn($disposition, self::OWS, $offset);

         // ? An empty parameter — `;;` or a trailing `;`
         if ($offset >= $length || $disposition[$offset] === ';') {
            continue;
         }

         // ! parameter-name = token, then `=` with no whitespace around it
         $size = strspn($disposition, self::TCHAR, $offset);
         if ($size === 0 || ($disposition[$offset + $size] ?? '') !== '=') {
            return null;
         }
         $parameter = strtolower(substr($disposition, $offset, $size));
         $offset += $size + 1;

         // # quoted-string
         if (($disposition[$offset] ?? '') === '"') {
            $offset++;
            $content = '';
            $closed = false;

            while ($offset < $length) {
               $run = strcspn($disposition, '"\\', $offset);
               $content .= substr($disposition, $offset, $run);
               $offset += $run;

               $octet = $disposition[$offset] ?? '';
               if ($octet === '"') {
                  $closed = true;
                  $offset++;
                  break;
               }
               if ($octet === '\\') {
                  // ! Only `\"` and `\\` are unescaped: a Windows path keeps its
                  //   backslashes for the filename sanitizer
                  $next = $disposition[$offset + 1] ?? '';
                  if ($next === '"' || $next === '\\') {
                     $content .= $next;
                     $offset += 2;
                     continue;
                  }
                  $content .= $octet;
                  $offset++;
               }
            }

            // ? An unterminated quoted-string
            if ($closed === false) {
               return null;
            }
         }
         // # token
         else {
            $size = strspn($disposition, self::TCHAR, $offset);
            if ($size === 0) {
               return null;
            }
            $content = substr($disposition, $offset, $size);
            $offset += $size;
         }

         // @ Keep what the part needs — a repeat is ambiguous
         if ($parameter === 'name') {
            if ($name !== null) {
               return null;
            }
            $name = $content;
         }
         else if ($parameter === 'filename') {
            if ($filename !== null) {
               return null;
            }
            $filename = $content;
         }
      }

      // ? ... and a non-empty `name`
      if ($name === null || $name === '') {
         return null;
      }

      // :
      return ['name' => $name, 'filename' => $filename, 'type' => $type ?? ''];
   }

   /**
    * Re-price this decoder against the worker-wide budget. False means the
    * current footprint does not fit and the caller must reject the request.
    */
   public function charge (): bool
   {
      // ! `measure()` already prices every held string at its footprint.
      $footprint = $this->measure();

      // :
      return $this->Bodies->reserve($footprint, $footprint);
   }

   /**
    * Abort an in-flight upload when its transport connection closes.
    */
   public function disconnect (): void
   {
      $this->abort();
   }

   /**
    * Close the file of an unfinished part until the next bytes come, for an
    * owner that keeps many forms open at once (the streams of one HTTP/2
    * connection): none of them holds a descriptor while it waits.
    */
   public function suspend (): void
   {
      if ($this->fileHandler === null) {
         return;
      }

      try {
         fclose($this->fileHandler);
      }
      catch (Throwable) {}

      $this->fileHandler = null;
      $this->suspended = true;
   }

   /**
    * Open the suspended file again, at its end. One that is gone, or that no
    * longer holds the bytes written, marks the part as not written.
    */
   private function resume (): void
   {
      $this->suspended = false;
      $file = &$this->files[count($this->files) - 1];

      try {
         $handler = @fopen((string) $file['tmp_name'], 'r+b');
         if ($handler !== false) {
            $this->fileHandler = $handler;
            if (fseek($handler, 0, SEEK_END) === 0 && ftell($handler) === $this->currentFileSize) {
               return;
            }
         }
      }
      catch (Throwable) {}

      $file['error'] = UPLOAD_ERR_CANT_WRITE;
   }

   /**
    * Has the absolute multipart body decode deadline been reached? (H-HSC-19)
    *
    * Anchored to `$decoded` (`Request::$maxBodyTime ?? BODY_DEADLINE`, default
    * 60 s, set once in `init()`), so slow drips cannot push the deadline back.
    * Polled once a second by `Connection::inspect()` so silent peers release
    * worker `Bodies` memory, `Downloads` disk quota, open file handles, and
    * temporary files while receiving `408 Request Timeout` even when
    * `connectionIdleTimeout === 0`.
    */
   public function expire (null|Packages $Package = null): bool
   {
      $deadline = max(1, Request::$maxBodyTime ?? self::BODY_DEADLINE);
      if ($this->decoded === 0 || (time() - $this->decoded) < $deadline) {
         return false;
      }

      if ($Package !== null) {
         $this->refused = 408;
         $this->abort();

         if (isSet($this->Request)) {
            $this->Request->Body->waiting = false;
         }

         $Package->Decoder = null;
         $Package->consumed = 0;

         if ($Package->rejected === false) {
            if ($Package instanceof TCP_Packages) {
               $Package->reject("HTTP/1.1 408 Request Timeout\r\n\r\n");
            }
            else {
               $reject = [$Package, 'reject'];
               if (is_callable($reject)) {
                  $reject("HTTP/1.1 408 Request Timeout\r\n\r\n");
               }
               else {
                  $Package->rejected = true;
               }
            }
         }
      }

      return true;
   }

   public function __destruct ()
   {
      $this->abort();
   }

   /**
    * Best-effort removal for one decoder-owned tempfile.
    *
    * This is deliberately no-throw: application error handlers still receive
    * warnings hidden with `@` and may promote them to exceptions. Disk
    * accounting is released only after the exact path is proved absent.
    */
   private function remove (string $path): void
   {
      if ($path === '') {
         return;
      }

      $absent = false;
      try {
         $absent = ! is_file($path) || @unlink($path);
      }
      catch (Throwable) {
         try {
            $absent = ! is_file($path);
         }
         catch (Throwable) {}
      }

      if ($absent) {
         try {
            Downloads::discard($path);
         }
         catch (Throwable) {}
      }
   }

   public function decode (Packages $Package, string $buffer, int $size): States
   {
      $WPI = WPI;
      /** @var Server $Server */
      $Server = $WPI->Server;

      $Request = $this->Request;
      $Body = $Request->Body;

      // ! Reject helper: centralize cleanup and rejection logic
      $reject = function (string $raw) use ($Package, $Request): void {
         $this->refused = (int) substr($raw, 9, 3);
         $this->abort();

         if ($Package->rejected) {
            return;
         }

         $Request->Body->waiting = false;

         if ($Package instanceof TCP_Packages) {
            $Package->reject($raw); // sets $Package->rejected = true
         } else {
            $Package->rejected = true;
         }
      };
      // ! Append field data with size checks, centralizing both boundary and
      //   non-boundary accumulation paths.
      $appendField = function (string $chunk) use ($reject): bool {
         if ($chunk === '') {
            return true;
         }

         $length = strlen($chunk);
         if ($this->currentFieldSize + $length > Server\Request::$maxMultipartFieldSize) {
            $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
            return false;
         }
         // ? Text parts must not inherit the 500 MiB file-body allowance.
         //   Bound their raw aggregate to the normal in-memory body policy.
         if ($this->fieldsSize + $length > Server\Request::$maxBodySize) {
            $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
            return false;
         }
         // ? Both caps above bound THIS request. Text parts are held in memory
         //   for as long as the multipart body stays unfinished, so their sum
         //   across connections draws on the same worker ceiling the other
         //   HTTP/1 body decoders use — file parts do not, they go to disk.
         // ! `measure()` already owns the old string. The append may allocate
         //   the complete new destination before releasing that old block, so
         //   reserve the full destination rather than assuming an in-place
         //   realloc. `$chunk` is the already-present, transport-read-bounded
         //   source; the worker ledger prices the additional retained copy.
         $held = strlen($this->fieldBuffer);
         $projected = $this->measure() + self::block($held + $length);

         if ($this->Bodies->reserve($projected, $projected) === false) {
            $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
            return false;
         }

         $this->fieldBuffer .= $chunk;
         $this->currentFieldSize += $length;
         $this->fieldsSize += $length;

         return true;
      };

      // ?: Check if Request Body is waiting data
      if (! $Body->waiting) {
         $Package->Decoder = null;
         return $Server::$Decoder->decode($Package, $buffer, $size); // @phpstan-ignore method.nonObject
      }

      // ?: Valid HTTP Client Body Timeout
      if ($this->expire($Package)) {
         return States::Rejected;
      }

      if ($this->suspended) {
         $this->resume();
      }

      // @ Consume only bytes that belong to this Content-Length body. Initial
      //   bytes accepted with the request head were recorded by feed(); the
      //   transport cursor for this call must include only the remaining body
      //   bytes, leaving any pipelined request untouched.
      $length = $Body->length ?? ($this->downloaded + $size);
      $remaining = $length - $this->downloaded;
      $consumed = $remaining > 0 ? min($size, $remaining) : 0;
      $this->downloaded += $consumed;

      // @ Prepend tail buffer from previous chunk
      $data = $this->tailBuffer;
      if ($consumed > 0) {
         $data .= $consumed === $size
            ? $buffer
            : substr($buffer, 0, $consumed);
      }
      $this->tailBuffer = '';
      $bodyComplete = $Body->length !== null
         && $this->downloaded >= $Body->length;

      // ? A terminal boundary may precede an allowed multipart epilogue.
      //   Once parsed, consume the remaining declared body without feeding
      //   epilogue bytes back into the part state machine.
      if ($this->parsed) {
         $data = '';
      }

      // ! Hoist boundary invariants and caps outside the loop and scan `$data`
      //   in-place via an `$offset` cursor instead of slicing `$data` per part
      //   (eliminates O(n^2) buffer copying and per-part static lookups, H-HSC-35).
      $dashBoundary = $this->boundary;
      $dashBoundaryLen = strlen($dashBoundary);
      $crlfBoundary = "\r\n{$dashBoundary}";
      $crlfBoundaryLen = $dashBoundaryLen + 2;
      $dataLength = strlen($data);
      $offset = 0;
      $maxHead = Server\Request::$maxMultipartHeaderSize;
      $maxFields = Server\Request::$maxMultipartFields;
      $maxFieldSize = Server\Request::$maxMultipartFieldSize;
      $maxBodySize = Server\Request::$maxBodySize;
      $maxVars = $this->variables;
      $maxNesting = $this->nesting;
      $Bodies = $this->Bodies;

      // @@ Process data through state machine
      while ($offset < $dataLength) {
         switch ($this->state) {
            case self::STATE_BOUNDARY_START:
               // @ The first boundary may follow a preamble, but only at the
               //   beginning of a multipart line.
               $pos = self::locate(
                  $data,
                  $dashBoundary,
                  $this->tailAnchored,
                  $offset
               );
               if ($pos === false) {
                  // ! Discard the already-scanned multipart preamble. Only a
                  //   boundary-sized suffix can participate in a boundary
                  //   split across the next transport read.
                  $tailLength = $dashBoundaryLen + 2;
                  if (($dataLength - $offset) > $tailLength) {
                     $this->tailBuffer = substr($data, -$tailLength);
                     $this->tailAnchored = false;
                  }
                  else {
                     $this->tailBuffer = $offset === 0 ? $data : substr($data, $offset);
                  }
                  break 2;
               }

               $afterBoundary = $pos + $dashBoundaryLen;
               $delimiter = self::classify(
                  $data,
                  $afterBoundary,
                  $dataLength,
                  $bodyComplete
               );

               // ! Fail closed on one malformed line-start candidate. The
               //   sender chose this boundary and MUST keep it out of part
               //   lines; rejection is both cheaper and safer than recovery.
               if ($delimiter === self::DELIMITER_INVALID) {
                  $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  break 2;
               }
               if ($delimiter === self::DELIMITER_INCOMPLETE) {
                  // @ Retain a canonical candidate, never the discarded
                  //   preamble or an attacker-growing transport-padding run.
                  $this->tailBuffer = self::retain(
                     $data,
                     $pos,
                     $afterBoundary,
                     $dataLength
                  );
                  $this->tailAnchored = true;
                  break 2;
               }
               if ($delimiter === self::DELIMITER_CLOSED) {
                  // @ Retain ownership until every declared body byte arrives;
                  //   later bytes are the allowed multipart epilogue.
                  $this->parsed = true;
                  break 2;
               }

               $this->state = self::STATE_PART_HEADER;
               $this->headerBuffer = '';
               $offset = $delimiter;
               break;

            case self::STATE_PART_HEADER:
               // @ Search for end of headers (\r\n\r\n) in-place when starting a
               //   fresh part header (avoids copying the remaining buffer tail).
                if ($this->headerBuffer === '') {
                  $headersRaw = '';
                  $fastStatus = $this->collect(
                     $data,
                     $dataLength,
                     $offset,
                     $crlfBoundary,
                     $crlfBoundaryLen,
                     $bodyComplete,
                     $maxHead,
                     $maxFields,
                     $maxFieldSize,
                     $maxBodySize,
                     $maxVars,
                     $maxNesting,
                     $headersRaw
                  );
                  if ($fastStatus === 1) {
                     break;
                  }
                  if ($fastStatus === 2) {
                     break 2;
                  }
                  if ($fastStatus === 400) {
                     $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                     break 2;
                  }
                  if ($fastStatus === 413) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }
                  if ($fastStatus === 503) {
                     $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                     break 2;
                  }
               }
               else {
                  $prevLen = strlen($this->headerBuffer);
                  if ($prevLen > $maxHead + 3) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }

                  // @ Bounded slice: take at most what can finish a legal header.
                  $take = min($dataLength - $offset, $maxHead + 4 - $prevLen);
                  $this->headerBuffer .= ($offset === 0 && $take === $dataLength)
                     ? $data
                     : substr($data, $offset, $take);

                  $headerEnd = strpos($this->headerBuffer, "\r\n\r\n");
                  if ($headerEnd === false) {
                     if (strlen($this->headerBuffer) > $maxHead + 3) {
                        $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                        break 2;
                     }

                     // @ Need more data
                     break 2;
                  }
                  if ($headerEnd > $maxHead) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }

                  $headersRaw = substr($this->headerBuffer, 0, $headerEnd);
                  $this->headerBuffer = '';
                  $offset += ($headerEnd + 4) - $prevLen;
               }

               // @ Parse the part's header block by its grammar (RFC 7578 §4.2)
               $part = self::parse($headersRaw);

               // ? A malformed, unnamed or ambiguous part is refused before
               //   any temp file exists for it
               if ($part === null) {
                  $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  break 2;
               }

               $uploadKey = false;
               $file = [];
               $isFile = false;
               $fieldName = '';

               // @ File
               if ($part['filename'] !== null) {
                  $isFile = true;
                  $uploadKey = $part['name'];

                  // ? An empty RAW filename is a browser's "no file
                  //   chosen" part — commit the no-file record PHP's
                  //   rfc1867 parser produces for the same bytes. The
                  //   pre-set error keeps every filesystem step below
                  //   behind its `error === 0` guard, so no temp
                  //   inode is ever created for it. Only the raw
                  //   value discriminates: a non-empty filename that
                  //   SANITIZES down to empty still takes the
                  //   `'upload'` placeholder path.
                  if ($part['filename'] === '') {
                     $file = [
                        'name' => '',
                        'tmp_name' => '',
                        'size' => 0,
                        'error' => UPLOAD_ERR_NO_FILE,
                        'type' => '',
                     ];
                  }
                  else {
                     // ! Sanitize filename: strip directory traversal and restrict to safe characters
                     $rawFilename = basename($part['filename']);
                     // ! By letter, not by byte: a name that is not UTF-8 falls back to ASCII
                     $safeFilename = preg_replace('/[^\p{L}\p{M}\p{N}_.\- ]/u', '_', $rawFilename)
                        ?? (string) preg_replace('/[^\w.\- ]/', '_', $rawFilename);
                     // ! Hidden-dot hardening: reject leading dots like `.htaccess`
                     $safeFilename = ltrim($safeFilename, ". \t");
                     if ($safeFilename === '') {
                        $safeFilename = 'upload';
                     }
                     $file = [
                        'name' => $safeFilename,
                        'tmp_name' => '',
                        'size' => 0,
                        'error' => 0,
                        // ! The part's own Content-Type, whatever the order
                        //   its header lines came in (DEC-4) — a client hint
                        'type' => $part['type'],
                     ];
                  }
               }
               // @ Text field
               else {
                  $fieldName = $part['name'];
               }

               if ($isFile) {
                  if ($this->filesCount >= Server\Request::$maxMultipartFiles) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }
                  $this->filesCount++;

                  // ? Same ceilings on the file side of the same map.
                  if (
                     $this->fieldsCount + $this->filesCount > $this->variables
                     || substr_count($uploadKey, '[') > $this->nesting
                  ) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }

                  // ? Price the record BEFORE retaining it: the key, the
                  //   client-supplied strings, every name component
                  //   `parse_str()` will decode back, and the nodes it makes.
                  //   `tmp_name` does not exist yet, so reserve its platform
                  //   maximum before exclusive creation can touch the disk.
                  $keys = self::weigh($uploadKey);
                  $nodes = 1 + substr_count($uploadKey, '[');
                  $growth = self::block(strlen($uploadKey)) + $keys
                     + ($nodes * self::NODE_OVERHEAD)
                     + self::NODE_OVERHEAD
                     + (self::RECORD_SLOTS * self::ENTRY_OVERHEAD)
                     // ! Both outer packed arrays may replace their complete
                     //   storage on `[]`. `measure()` owns the old records;
                     //   reserve both full destinations while those remain
                     //   live. This also includes the new filesKeys slot.
                     + ((count($this->filesKeys) + 1) * self::ENTRY_OVERHEAD)
                     + ((count($this->files) + 1) * self::ENTRY_OVERHEAD);
                  foreach ($file as $detailName => $detail) {
                     if (is_string($detail)) {
                        $growth += self::block(
                           $detailName === 'tmp_name'
                              ? PHP_MAXPATHLEN
                              : strlen($detail)
                        );
                     }
                  }
                  if ($this->filesKeys === []) {
                     $growth += self::MAP_OVERHEAD;
                  }
                  if ($this->files === []) {
                     $growth += self::MAP_OVERHEAD;
                  }

                  $projected = $this->measure() + $growth;
                  if ($this->Bodies->reserve($projected, $projected) === false) {
                     $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                     break 2;
                  }

                  // @ Only after the complete record fits may this request
                  //   touch the filesystem. Choose the path ourselves and use
                  //   atomic exclusive creation: unlike tempnam(), the local
                  //   `x` open either returns our descriptor or creates
                  //   nothing, so a fallback warning cannot hide a created
                  //   path from decoder ownership.
                  try {
                     // ? A record that already carries an error — the no-file
                     //   part above — skips every filesystem step: the two
                     //   guards below already read the same condition.
                     $uploadsDir = Context::upload();
                     if (
                        $file['error'] === 0
                        && Context::prepare($uploadsDir) === false
                     ) {
                        $file['error'] = UPLOAD_ERR_CANT_WRITE;
                     }
                     if (
                        $file['error'] === 0
                        && ! is_dir($uploadsDir)
                     ) {
                        if (! mkdir($uploadsDir, 0700, true) && ! is_dir($uploadsDir)) {
                           $file['error'] = UPLOAD_ERR_CANT_WRITE;
                        }
                     }

                     if ($file['error'] === 0) {
                        $freeSpace = disk_free_space($uploadsDir);
                        if ($freeSpace !== false && $freeSpace < 1048576) {
                           $file['error'] = UPLOAD_ERR_CANT_WRITE;
                        }
                     }

                     if ($file['error'] === 0) {
                        $tempFile = $uploadsDir
                           . bin2hex(random_bytes(16));

                        $handle = fopen($tempFile, 'x+b');
                        if ($handle === false) {
                           $file['error'] = UPLOAD_ERR_CANT_WRITE;
                        }
                        else {
                           // ! `x` either returns the descriptor for the file
                           //   this call exclusively created or creates
                           //   nothing. Publish ownership only after that
                           //   atomic result, never for a colliding candidate.
                           $this->pendingFile = $tempFile;
                           $file['tmp_name'] = $tempFile;
                           $this->fileHandler = $handle;

                           // ? Match tempnam()'s private-file guarantee even
                           //   when the worker's process umask is permissive.
                           if (! chmod($tempFile, 0600)) {
                              $file['error'] = UPLOAD_ERR_CANT_WRITE;
                           }
                        }
                     }
                  }
                  catch (Throwable) {
                     $file['error'] = UPLOAD_ERR_CANT_WRITE;
                  }

                  if (
                     $file['error'] !== 0
                     && $this->fileHandler !== null
                  ) {
                     try {
                        fclose($this->fileHandler);
                     }
                     catch (Throwable) {}

                     $this->fileHandler = null;
                  }

                  $this->currentFileSize = 0;
                  $this->bytesSinceDiskCheck = 0;

                  // @ Commit the metadata record before releasing pending
                  //   ownership. abort() can now reach this exact path through
                  //   `$files` on every later refusal.
                  $this->files[] = $file; // @ Index will be updated with size at close
                  $this->filesKeys[] = $uploadKey;
                  $this->pendingFile = '';

                  // ? The entry carries client-supplied strings (upload key,
                  //   filename, content type) that stay in memory for the whole
                  //   request, so they are priced like any other retention.
                  // ? One node for the entry plus one per bracket level the
                  //   name will expand into.
                  $this->nodes += $nodes;
                  $this->keysBlocks += $keys;
                  //   Priced by the block each string occupies, like every
                  //   other retained string — a key just over a page boundary
                  //   costs two pages whatever its length says.
                  $this->filesSize += self::block(strlen($uploadKey));
                  foreach ($file as $detail) {
                     if (is_string($detail)) {
                        $this->filesSize += self::block(strlen($detail));
                     }
                  }
                  if ($this->charge() === false) {
                     $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                     break 2;
                  }

                  $this->state = self::STATE_PART_BODY_FILE;
               }
               // ! `parse()` names every part it returns: a part is a file or a
               //   field — never skipped, which would read its value as the
               //   next part's headers
               else {
                  if ($this->fieldsCount >= Server\Request::$maxMultipartFields) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }
                  $this->fieldsCount++;

                  // ? `parse_str()` DROPS whatever exceeds these, so accepting
                  //   the part would silently lose it while the ledger paid for
                  //   it. Refuse instead of shaping a map that cannot hold it.
                  if (
                     $this->fieldsCount + $this->filesCount > $this->variables
                     || substr_count($fieldName, '[') > $this->nesting
                  ) {
                     $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                     break 2;
                  }

                  $this->currentFieldName = $fieldName;
                  $this->fieldBuffer = '';
                  $this->currentFieldSize = 0;
                  $this->state = self::STATE_PART_BODY_FIELD;
               }

               break;

            case self::STATE_PART_BODY_FILE:
               // @ Search for boundary in data
               $pos = strpos($data, $crlfBoundary, $offset);

               if ($pos !== false) {
                  $afterBoundary = $pos + $crlfBoundaryLen;
                  $delimiter = self::classify(
                     $data,
                     $afterBoundary,
                     $dataLength,
                     $bodyComplete
                  );

                  // ! Do not write or close on a candidate until its complete
                  //   suffix proves that this is a delimiter.
                  if ($delimiter === self::DELIMITER_INVALID) {
                     $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                     break 2;
                  }
                  if ($delimiter === self::DELIMITER_INCOMPLETE) {
                     // @ The prefix is certainly file data. Stream it now,
                     //   retain only the candidate, and keep the handle open.
                     if ($pos > $offset) {
                        $this->write(substr($data, $offset, $pos - $offset));
                     }
                     $this->tailBuffer = self::retain(
                        $data,
                        $pos,
                        $afterBoundary,
                        $dataLength
                     );
                     break 2;
                  }

                  // @ Valid boundary: only now write the final file bytes and
                  //   transfer the current part out of its open state.
                  if ($pos > $offset) {
                     $this->write(substr($data, $offset, $pos - $offset));
                  }
                  $this->close();

                  if ($delimiter === self::DELIMITER_CLOSED) {
                     $this->parsed = true;
                     break 2;
                  }

                  $this->state = self::STATE_PART_HEADER;
                  $this->headerBuffer = '';
                  $offset = $delimiter;
                  break;
               }

               // @ Boundary not found: write data except tail buffer to file
               // @ Keep enough bytes for boundary detection across chunks
               $avail = $dataLength - $offset;
               $safeLen = $avail - $crlfBoundaryLen - 2;

               if ($safeLen > 0) {
                  $this->write(substr($data, $offset, $safeLen));
                  $this->tailBuffer = substr($data, $offset + $safeLen);
               }
               else {
                  // @ Not enough data to write safely, keep all in tail buffer
                  $this->tailBuffer = $offset === 0 ? $data : substr($data, $offset);
               }

               break 2;

            case self::STATE_PART_BODY_FIELD:
               // @ Search for boundary in data
               $pos = strpos($data, $crlfBoundary, $offset);

               if ($pos !== false) {
                  $afterBoundary = $pos + $crlfBoundaryLen;
                  $delimiter = self::classify(
                     $data,
                     $afterBoundary,
                     $dataLength,
                     $bodyComplete
                  );

                  // ! Classify before appending or committing this field. An
                  //   arbitrary suffix must never manufacture the next part.
                  if ($delimiter === self::DELIMITER_INVALID) {
                     $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                     break 2;
                  }
                  if ($delimiter === self::DELIMITER_INCOMPLETE) {
                     // @ The prefix is certainly field data. Retain only the
                     //   candidate and remain in this field-body state.
                     if (
                        $pos > $offset
                        && $appendField(substr($data, $offset, $pos - $offset)) === false
                     ) {
                        break 2;
                     }
                     $this->tailBuffer = self::retain(
                        $data,
                        $pos,
                        $afterBoundary,
                        $dataLength
                     );
                     break 2;
                  }

                  // @ Boundary found: fast-path complete single-slice text fields
                  //   (`$this->fieldBuffer === ''`) to avoid `$appendField` + triple
                  //   `measure()`/`reserve()` and `urlencode()` on plain names (H-HSC-35).
                  $valLen = $pos - $offset;
                  $singleSlice = $this->fieldBuffer === '';
                  if ($singleSlice) {
                     if (
                        $valLen > Server\Request::$maxMultipartFieldSize
                        || $this->fieldsSize + $valLen > Server\Request::$maxBodySize
                     ) {
                        $reject("HTTP/1.1 413 Request Entity Too Large\r\n\r\n");
                        break 2;
                     }
                  }
                  else if (
                     $valLen > 0
                     && $appendField(substr($data, $offset, $valLen)) === false
                  ) {
                     break 2;
                  }

                  // @ Store field value
                  $fieldName = $this->currentFieldName;
                  if ($fieldName !== '') {
                     // @ Preserve parse_str() field-name shaping without
                     //   URL-encoding the potentially large value itself.
                     $index = count($this->fields);
                     $nameLen = strlen($fieldName);
                     $plain = strspn($fieldName, self::PLAIN_NAME) === $nameLen;
                     if ($plain) {
                        $keys = self::block($nameLen);
                        $nodes = 1;
                        $expanded = $nameLen;
                     }
                     else {
                        $keys = self::weigh($fieldName);
                        $nodes = 1 + substr_count($fieldName, '[');
                        $expanded = self::expand($fieldName);
                     }

                     // ? Price this completion BEFORE producing any of it —
                     //   `urlencode()` itself allocates, so its output is
                     //   bounded at 3x for non-plain names. Covers the encoded
                     //   entry, the value's block, every name component
                     //   `parse_str()` will decode back, and the nodes it makes.
                     $held = strlen($this->fieldsEncoded);
                     $digits = $index < 10
                        ? 1
                        : ($index < 100 ? 2 : ($index < 1000 ? 3 : strlen((string) $index)));
                     $entry = $expanded + 2 + $digits;
                     $temporary = ($plain ? $nameLen : (3 * $nameLen)) + 2 + $digits;
                     $finalValLen = $singleSlice ? $valLen : strlen($this->fieldBuffer);
                     $valBlock = self::block($finalValLen);
                     $growth = self::block($temporary)
                        + self::block($held + $entry)
                        + $valBlock
                        + $keys
                        + ($nodes * self::NODE_OVERHEAD)
                        // ! Appending can replace the packed-array storage.
                        //   `measure()` owns the old slots; reserve the whole
                        //   destination while that storage is still live.
                        + (($index + 1) * self::ENTRY_OVERHEAD)
                        + ($index === 0 ? self::MAP_OVERHEAD : 0);

                     $projected = $this->measure() + $growth;
                     if ($this->Bodies->reserve($projected, $projected) === false) {
                        $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
                        break 2;
                     }

                     if ($singleSlice) {
                        $this->fields[] = $valLen > 0 ? substr($data, $offset, $valLen) : '';
                        $this->fieldsSize += $valLen;
                     }
                     else {
                        $this->fields[] = $this->fieldBuffer;
                     }
                     $this->fieldsBlocks += $valBlock;
                     $encodedName = $plain ? $fieldName : urlencode($fieldName);
                     $this->fieldsEncoded .= "{$encodedName}={$index}&";
                     $this->nodes += $nodes;
                     $this->keysBlocks += $keys;
                  }

                  $this->fieldBuffer = '';
                  $this->currentFieldSize = 0;

                  if ($delimiter === self::DELIMITER_CLOSED) {
                     $this->parsed = true;
                     break 2;
                  }

                  $this->state = self::STATE_PART_HEADER;
                  $this->headerBuffer = '';
                  $offset = $delimiter;
                  break;
               }

               // @ Boundary not found: accumulate data except tail buffer
               $avail = $dataLength - $offset;
               $safeLen = $avail - $crlfBoundaryLen - 2;

               if ($safeLen > 0) {
                  if ($appendField(substr($data, $offset, $safeLen)) === false) {
                     break 2;
                  }
                  $this->tailBuffer = substr($data, $offset + $safeLen);
               }
               else {
                  $this->tailBuffer = $offset === 0 ? $data : substr($data, $offset);
               }

               break 2;
         }
      }

      if ($Package->rejected) {
         $Package->Decoder = null;
         $Package->consumed = 0;
         return States::Rejected;
      }

      // @ Update Body metadata
      $Body->downloaded = $this->downloaded;

      // @ Check if all data received
      if ($Body->length !== null && $this->downloaded >= $Body->length) {
         // ! A Content-Length-complete multipart body is malformed until its
         //   terminal boundary has been parsed. Never route a missing or
         //   truncated boundary as an empty successful request.
         if ($this->parsed === false) {
            $reject("HTTP/1.1 400 Bad Request\r\n\r\n");
            $Package->Decoder = null;
            $Package->consumed = 0;
            return States::Rejected;
         }

         // ? Completion itself can exceed the worker budget while shaping the
         //   retained state, and it refuses before allocating when it does.
         if ($this->finish($Package) === false) {
            $Package->Decoder = null;
            $Package->consumed = 0;
            return States::Rejected;
         }

         $Body->waiting = false;
         $Body->streaming = true;
         $Package->Decoder = null;
         $Package->consumed = $consumed;
         // ! Restore the worker-global Request before the response cycle:
         //   `Encoder_::encode()` serializes `Server::$Request` (mirror of
         //   the L1-hit path in `Decoder_::decode()`).
         Server::$Request = $Request;
         return States::Complete;
      }

      // ? Single accounting point for everything this call left retained but
      //   did not append through `$appendField()` — the wire carried in
      //   `$tailBuffer` and the part header in `$headerBuffer`. Both survive
      //   until the next read, so an unfinished request cannot hold them for
      //   free. The transient overshoot is one transport read: the worker is a
      //   single-threaded loop, so only this connection is inside `decode()`.
      if ($this->charge() === false) {
         $reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
         $Package->Decoder = null;
         $Package->consumed = 0;
         return States::Rejected;
      }

      $Package->consumed = $consumed;
      return States::Incomplete;
   }

   /**
    * Fused RFC-exact fast loop for consecutive single-line
    * `Content-Disposition: form-data; name="..."` text fields whose complete
    * value and next delimiter lie in `$data`. Kept as a dedicated small method
    * so PHP 8.5/8.6 tracing JIT compiles it with low register pressure and
    * enforces byte-for-byte identical `Bodies::reserve()` accounting (H-HSC-35).
    *
    * Returns: `0` = non-fast header in `$headersRaw`, `1` = fast handled,
    * `2` = exit outer loop (need more data or `DELIMITER_CLOSED`),
    * `400`/`413`/`503` = HTTP error status for `$reject`.
    */
   private function collect (
      string $data,
      int $dataLength,
      int &$offset,
      string $crlfBoundary,
      int $crlfBoundaryLen,
      bool $bodyComplete,
      int $maxHead,
      int $maxFields,
      int $maxFieldSize,
      int $maxBodySize,
      int $maxVars,
      int $maxNesting,
      string &$headersRaw
   ): int
   {
      $Bodies = $this->Bodies;
      $filesContainers = ($this->files === [] && $this->filesKeys === [])
         ? 0
         : (count($this->filesKeys) * self::ENTRY_OVERHEAD)
            + (count($this->files) * (self::NODE_OVERHEAD + (self::RECORD_SLOTS * self::ENTRY_OVERHEAD)))
            + ($this->filesKeys === [] ? 0 : self::MAP_OVERHEAD)
            + ($this->files === [] ? 0 : self::MAP_OVERHEAD);
      $held = strlen($this->fieldsEncoded);
      $heldBlock = $held <= 7 ? 64 : self::block($held);
      $heldCap = $held <= 3_015
         ? $heldBlock - 57
         : (
            $held <= 3_040
               ? 3_040
               : min(
                  ((intdiv($held + 57, 4_096) + 1) * 4_096) - 58,
                  (intdiv($held + 4_127, 4_096) * 4_096) - 32
               )
         );
      $cursor = $offset;
      $index = count($this->fields);
      $fieldsCount = $this->fieldsCount;
      $fieldsLimit = min($maxFields, max(0, $maxVars - $this->filesCount));
      $fieldsSize = $this->fieldsSize;
      $fieldsBlocks = $this->fieldsBlocks;
      $fixedOverhead = 192 // 3 * self::block(0): empty fieldBuffer, tailBuffer, headerBuffer
         + $this->filesSize
         + self::MAP_OVERHEAD
         + $filesContainers;
      $nodesTotal = $this->nodes;
      $keysBlocks = $this->keysBlocks;
      $reserved = 0;
      $status = 0;
      /** @var list<string> $newFields */
      $newFields = [];
      $encoded = '';
      // ! Single-entry consecutive plain-name cache: only `$fieldName` and
      //   `$prevPlainLen` stay live across the back-edge, keeping PHP 8.5/8.6
      //   Tracing JIT C-stack spills strictly under the 64-byte limit while
      //   skipping `strspn`/`substr` on repeated plain field names.
      $fieldName = '';
      $prevPlainLen = -1;
      $hasField = false;

      while ($cursor < $dataLength) {
         $headerEnd = strpos($data, "\r\n\r\n", $cursor);
         if ($headerEnd === false) {
            if (($dataLength - $cursor) > $maxHead + 3) {
               return 413;
            }

            // @ Need more data
            $this->headerBuffer = $cursor === 0 ? $data : substr($data, $cursor);
            $status = 2;
            break;
         }

         $headerLen = $headerEnd - $cursor;
         if ($headerLen > $maxHead) {
            return 413;
         }

         $nameLen = $headerLen - 39;
         if (
            $nameLen <= 0
            || $data[$headerEnd - 1] !== '"'
            || substr_compare($data, self::FAST_DISPOSITION_PREFIX, $cursor, 38) !== 0
         ) {
            $headersRaw = substr($data, $cursor, $headerLen);
            $cursor = $headerEnd + 4;
            $status = 0;
            break;
         }

         $nameOffset = $cursor + 38;
         if (
            $nameLen === $prevPlainLen
            && substr_compare($data, $fieldName, $nameOffset, $nameLen) === 0
         ) {
            if ($fieldsCount >= $fieldsLimit) {
               return 413;
            }
            $fieldsCount++;

            $nameBlock = $nameLen <= 7
               ? 64
               : ($nameLen <= 71 ? (($nameLen + 72) & ~15) : self::block($nameLen));
            $keys = $nameBlock;
            $nodes = 1;
            $expanded = $nameLen;
            $tempName = $nameLen;
            $encodedName = $fieldName;
         }
         else {
            $plain = strspn($data, self::PLAIN_NAME, $nameOffset, $nameLen) === $nameLen;
            if (
               $plain === false
               && strcspn($data, self::FAST_NAME_FORBIDDEN, $nameOffset, $nameLen) !== $nameLen
            ) {
               $headersRaw = substr($data, $cursor, $headerLen);
               $cursor = $headerEnd + 4;
               $status = 0;
               break;
            }

            if ($fieldsCount >= $fieldsLimit) {
               return 413;
            }
            $fieldsCount++;

            $fieldName = $nameLen === 1
               ? $data[$nameOffset]
               : substr($data, $nameOffset, $nameLen);
            $hasField = true;
            $brackets = $plain ? 0 : substr_count($fieldName, '[');
            if ($brackets > $maxNesting) {
               return 413;
            }

            $nameBlock = $nameLen <= 7
               ? 64
               : ($nameLen <= 71 ? (($nameLen + 72) & ~15) : self::block($nameLen));
            if ($plain) {
               $keys = $nameBlock;
               $nodes = 1;
               $expanded = $nameLen;
               $tempName = $nameLen;
               $encodedName = $fieldName;
               $prevPlainLen = $nameLen;
            }
            else {
               $keys = self::weigh($fieldName);
               $nodes = 1 + $brackets;
               $expanded = self::expand($fieldName);
               $tempName = 3 * $nameLen;
               $encodedName = urlencode($fieldName);
               $prevPlainLen = -1;
            }
         }

         $bodyOffset = $headerEnd + 4;
         $pos = strpos($data, $crlfBoundary, $bodyOffset);
         if ($pos === false) {
            $this->fieldBuffer = '';
            $this->currentFieldSize = 0;
            $this->state = self::STATE_PART_BODY_FIELD;
            $cursor = $bodyOffset;
            $status = 1;
            break;
         }

         $afterBoundary = $pos + $crlfBoundaryLen;
         if (
            $afterBoundary + 1 < $dataLength
            && $data[$afterBoundary] === "\r"
            && $data[$afterBoundary + 1] === "\n"
         ) {
            $delimiter = $afterBoundary + 2;
         }
         else {
            $delimiter = self::classify(
               $data,
               $afterBoundary,
               $dataLength,
               $bodyComplete
            );
            if ($delimiter === self::DELIMITER_INVALID) {
               return 400;
            }
            if ($delimiter === self::DELIMITER_INCOMPLETE) {
               $this->fieldBuffer = '';
               $this->currentFieldSize = 0;
               $this->state = self::STATE_PART_BODY_FIELD;
               $cursor = $bodyOffset;
               $status = 1;
               break;
            }
         }

         $valLen = $pos - $bodyOffset;
         if (
            $valLen > $maxFieldSize
            || $fieldsSize + $valLen > $maxBodySize
         ) {
            return 413;
         }

         $digits = $index < 10
            ? 1
            : ($index < 100 ? 2 : ($index < 1000 ? 3 : strlen((string) $index)));
         $entry = $expanded + 2 + $digits;
         $temporary = $tempName + 2 + $digits;
         $valBlock = $valLen <= 7
            ? 64
            : ($valLen <= 71 ? (($valLen + 72) & ~15) : self::block($valLen));
         $tempBlock = $temporary <= 7
            ? 64
            : ($temporary <= 71 ? (($temporary + 72) & ~15) : self::block($temporary));
         $nextHeld = $held + $entry;
         if ($nextHeld <= $heldCap) {
            $nextHeldBlock = $heldBlock;
         }
         else {
            $nextHeldBlock = $nextHeld <= 71
               ? (($nextHeld + 72) & ~15)
               : self::block($nextHeld);
            $heldCap = $nextHeld <= 3_015
               ? $nextHeldBlock - 57
               : (
                  $nextHeld <= 3_040
                     ? 3_040
                     : min(
                        ((intdiv($nextHeld + 57, 4_096) + 1) * 4_096) - 58,
                        (intdiv($nextHeld + 4_127, 4_096) * 4_096) - 32
                     )
               );
         }

         // ! `measure()` + `$growth` combine `$index === 0 ? 0 : MAP_OVERHEAD`
         //   and `$index === 0 ? MAP_OVERHEAD : 0` to one `MAP_OVERHEAD`.
         $projected = $fieldsBlocks
            + $fixedOverhead
            + $heldBlock
            + $nameBlock
            + (($index + $index + 1) * self::ENTRY_OVERHEAD)
            + $tempBlock
            + $nextHeldBlock
            + $valBlock
            + $keys
            + ($nodes * self::NODE_OVERHEAD);

         if ($projected > $reserved) {
            $batch = $projected + 65_536;
            if ($Bodies->reserve($batch, $batch)) {
               $reserved = $batch;
            }
            else if ($Bodies->reserve($projected, $projected)) {
               $reserved = $projected;
            }
            else {
               return 503;
            }
         }

         $newFields[] = $valLen === 1
            ? $data[$bodyOffset]
            : ($valLen > 0 ? substr($data, $bodyOffset, $valLen) : '');
         $fieldsSize += $valLen;
         $fieldsBlocks += $valBlock;
         $encoded .= "{$encodedName}={$index}&";
         $nodesTotal += $nodes;
         $keysBlocks += $keys;

         $index++;
         $held = $nextHeld;
         $heldBlock = $nextHeldBlock;

         if ($delimiter === self::DELIMITER_CLOSED) {
            $this->parsed = true;
            $status = 2;
            break;
         }

         $cursor = $delimiter;
         $status = 1;
      }

      if ($newFields !== []) {
         if ($this->fields === []) {
            $this->fields = $newFields;
         }
         else {
            foreach ($newFields as $fieldValue) {
               $this->fields[] = $fieldValue;
            }
         }
         $this->fieldsEncoded .= $encoded;
      }

      $offset = $cursor;
      $this->fieldsCount = $fieldsCount;
      $this->fieldsSize = $fieldsSize;
      $this->fieldsBlocks = $fieldsBlocks;
      $this->nodes = $nodesTotal;
      $this->keysBlocks = $keysBlocks;
      if ($hasField) {
         $this->currentFieldName = $fieldName;
      }

      return $status;
   }

   /**
    * Release every temporary file still owned by this decoder.
    */
   private function abort (): void
   {
      if ($this->aborted || $this->finished) {
         return;
      }

      $this->aborted = true;

      if ($this->fileHandler !== null) {
         try {
            fclose($this->fileHandler);
         }
         catch (Throwable) {}

         $this->fileHandler = null;
      }

      try {
         // ! Cleanup is a no-throw boundary. One failed path must not strand
         //   every later tempfile or the unfinished-body reservation.
         $this->remove($this->pendingFile);

         foreach ($this->files as $file) {
            $this->remove((string) ($file['tmp_name'] ?? ''));
         }
      }
      finally {
         $this->files = [];
         $this->filesKeys = [];
         $this->tailBuffer = '';
         $this->headerBuffer = '';
         $this->fieldBuffer = '';
         $this->fields = [];
         $this->fieldsEncoded = '';
         $this->fieldsSize = 0;
         $this->fieldsBlocks = 0;
         $this->keysBlocks = 0;
         $this->filesSize = 0;
         $this->nodes = 0;
         $this->currentFieldName = '';
         $this->pendingFile = '';

         try {
            $this->Bodies->release();
         }
         catch (Throwable) {}
      }
   }

   /**
    * Stream file bytes with runtime safety checks.
    */
   private function write (string $chunk): void
   {
      if ($chunk === '' || $this->fileHandler === null) {
         return;
      }

      $fileIndex = count($this->files) - 1;
      if ($fileIndex < 0) {
         return;
      }

      /** @var array<string,bool|int|string> $file */
      $file = &$this->files[$fileIndex];

      if (($file['error'] ?? 0) !== 0) {
         return;
      }

      $chunkLength = strlen($chunk);

      // ! Enforce per-file cap during streaming.
      if ($this->currentFileSize + $chunkLength > Server\Request::$maxFileSize) {
         $file['error'] = UPLOAD_ERR_FORM_SIZE;
         $this->close();
         return;
      }

      // ! Enforce aggregate cross-worker disk cap. Reserves bytes against
      //   the shared counter; if the reservation would breach the global
      //   ceiling we abort this file with UPLOAD_ERR_CANT_WRITE without
      //   ever issuing the fwrite. Bytes already reserved for this file
      //   stay reserved until the temp file is unlinked.
      if (Downloads::reserve($chunkLength) === false) {
         $file['error'] = UPLOAD_ERR_CANT_WRITE;
         $this->close();
         return;
      }
      $tmpName = (string) ($file['tmp_name'] ?? '');
      Downloads::track($tmpName, $chunkLength);

      // ! Re-check free disk space periodically while streaming.
      $this->bytesSinceDiskCheck += $chunkLength;
      if ($this->bytesSinceDiskCheck >= 1048576) {
         try {
            $freeSpace = disk_free_space(Context::upload());
            if ($freeSpace !== false && $freeSpace < 1048576) {
               $file['error'] = UPLOAD_ERR_CANT_WRITE;
               $this->close();
               return;
            }
         } catch (Throwable) {
            $file['error'] = UPLOAD_ERR_CANT_WRITE;
            $this->close();
            return;
         }

         $this->bytesSinceDiskCheck = 0;
      }

      $written = fwrite($this->fileHandler, $chunk);
      if ($written === false) {
         // @ Reservation made but no bytes hit disk: roll back fully.
         Downloads::release($chunkLength);
         $tmpName = (string) ($file['tmp_name'] ?? '');
         Downloads::untrack($tmpName, $chunkLength);
         $file['error'] = UPLOAD_ERR_CANT_WRITE;
         $this->close();
         return;
      }

      if ($written > 0) {
         $this->currentFileSize += $written;
         $file['size'] = $this->currentFileSize;
      }

      if ($written !== $chunkLength) {
         // @ Partial write: release the unwritten portion so the counter
         //   tracks actual on-disk bytes.
         $unwritten = $chunkLength - $written;
         if ($unwritten > 0) {
            Downloads::release($unwritten);
            $tmpName = (string) ($file['tmp_name'] ?? '');
            Downloads::untrack($tmpName, $unwritten);
         }
         $file['error'] = UPLOAD_ERR_CANT_WRITE;
         $this->close();
      }
   }

   /**
    * Close the current file handler and update file size.
    */
   private function close (): void
   {
      $fileIndex = count($this->files) - 1;
      if ($fileIndex < 0) return;

      // @ Update file size and close handler
      $file = &$this->files[$fileIndex];

      if ($this->fileHandler !== null) {
         $size = $this->currentFileSize;
         $stat = fstat($this->fileHandler);
         if ($stat !== false && $stat['size'] > $size) {
            $size = (int) $stat['size'];
         }
         $file['size'] = $size;

         try {
            fclose($this->fileHandler);
         }
         catch (Throwable) {}

         $this->fileHandler = null;
      }
      else {
         $file['size'] = (int) ($file['size'] ?? 0);
         if (($file['error'] ?? 0) === 0) {
            $file['error'] = UPLOAD_ERR_NO_FILE;
         }
      }

      $this->currentFileSize = 0;
      $this->bytesSinceDiskCheck = 0;
   }

   /**
    * Finalize: populate $Request->fields and $Request->files, reset state.
    */
   /**
    * False means only one thing: the budget refused this completion and the
    * caller must reject. An already rejected/aborted/finished decoder has
    * nothing left to shape and keeps the caller's previous behavior.
    */
   private function finish (Packages $Package): bool
   {
      if ($Package->rejected || $this->aborted || $this->finished) {
         return true;
      }

      // ? Completion SHAPES the retained state into new buffers that COEXIST
      //   with the originals until this method hands everything over: the field
      //   map is re-parsed, and every file key is URL-encoded into an aggregate
      //   which `parse_str()` then decodes back into a third structure. So the
      //   bound has to cover all of them at once, priced BEFORE any is produced
      //   — allocating first and checking afterwards is the bypass this closes.
      //
      //   Per file: `urlencode()` can triple the key, `=` and `&` are two more
      //   bytes, the index is written once, and the decoded key reappears in
      //   the parsed map. The map itself is priced per NODE, never per part:
      //   multipart names keep bracket semantics, so one part named `a[b][c]`
      //   expands into a chain of nested arrays whose cost is dominated by the
      //   hashtables, not by the name. The reservation is deliberately NOT
      //   shrunk to the encoded size afterwards: that would hand back the very
      //   allowance the decoded maps are about to consume. Everything is
      //   released together at the hand-off below.
      //   Three terms per query, and they are NOT three copies of the same
      //   thing: `measure()` already holds the retained encoded query; the
      //   first term below is the MUTABLE COPY `parse_str()` consumes; the
      //   second bounds the DECODED keys and values it emits, using the
      //   encoded length only because decoding never expands. On top of that
      //   sits a fixed margin per produced map — the root hashtable, the
      //   parser's scratch and the allocator's rounding scale with nothing,
      //   so per-byte terms alone go short exactly on small inputs.
      $projected = $this->measure()
         + self::block(strlen($this->fieldsEncoded))
         + $this->keysBlocks
         + ($this->nodes * (self::NODE_OVERHEAD + self::ENTRY_OVERHEAD))
         + ($this->fieldsEncoded === '' ? 0 : self::MAP_OVERHEAD)
         + ($this->files === [] ? 0 : self::MAP_OVERHEAD)
         // ! Ownership validation below creates a second integer-keyed map
         //   with one entry per file. It coexists with the parsed file map and
         //   retained decoder records until the hand-off succeeds.
         + ($this->files === []
            ? 0
            : self::MAP_OVERHEAD + (count($this->files) * self::ENTRY_OVERHEAD));

      // @@ The file map is built here, so its aggregate is projected rather
      //    than measured — two blocks for the encoded string and its working
      //    copy, one per key the parser decodes back. urlencode() first
      //    allocates a 3x raw-name buffer even when its final output is shorter,
      //    so the largest per-entry temporary is separate from the aggregate.
      $aggregate = 0;
      $temporary = 0;
      foreach ($this->files as $index => $ignored) {
         $raw = $this->filesKeys[$index] ?? '';
         $key = strlen($raw);
         $digits = strlen((string) $index);

         // ! The decoded key is already in `$keysBlocks`, charged when the
         //   part was accepted — counting it again here is pure double count.
         $aggregate += self::expand($raw)
            + 2
            + $digits;
         $candidate = (3 * $key) + 2 + $digits;
         if ($candidate > $temporary) {
            $temporary = $candidate;
         }
      }
      if ($this->files === []) {
         // @ Preserve the empty-map projection used by field-only requests.
         $projected += 2 * self::block(0);
      }
      else {
         $projected += (2 * self::block($aggregate))
            + self::block($temporary);
      }

      if ($this->Bodies->reserve($projected, $projected) === false) {
         $this->refused = 503;
         $this->Request->Body->waiting = false;
         $this->abort();

         if ($Package instanceof TCP_Packages) {
            $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
         }
         else {
            $Package->rejected = true;
         }

         return false;
      }

      // @ Close any open file handler
      if ($this->fileHandler !== null) {
         try {
            fclose($this->fileHandler);
         }
         catch (Throwable) {
            // ignore
         }

         $this->fileHandler = null;
      }

      // ! Fields/files must populate the OWNING Request — never the
      //   worker-global cell, which another connection may hold.
      $Request = $this->Request;

      // ! Build both maps in locals while the decoder retains ownership of
      //   every tempfile. Only a completely validated hand-off may clear
      //   `$files`: parse failures and key collisions must abort instead.
      /** @var array<string,array<string>|bool|float|int|string> $fieldsParsed */
      $fieldsParsed = [];
      /** @var array<string,array<string,bool|int|string|array<int|string,bool|int|string>>> $filesParsed */
      $filesParsed = [];

      try {
         if ($this->fieldsEncoded !== '') {
            $fieldsData = $this->fields;

            parse_str($this->fieldsEncoded, $fieldsParsed);
            array_walk_recursive($fieldsParsed, function (&$value) use ($fieldsData) {
               if (is_numeric($value) && isset($fieldsData[(int) $value])) {
                  $value = $fieldsData[(int) $value];
               }
            });

         }

         if (! empty($this->files)) {
            $filesEncoded = '';

            // ! An unselected file part (`filename=""`) owns no tempfile, so
            //   it may lose a repeated name: to a real upload, or — between
            //   unselected parts only — to the last one, as PHP keeps it.
            //   A name with any `[]` segment (`a[]`, `rows[][doc]`) appends:
            //   it never repeats, and its parts keep their positions.
            /** @var array<string,list<int>> $named */
            $named = [];
            // @@
            foreach ($this->files as $index => $file) {
               $uploadKey = $this->filesKeys[$index] ?? '';
               if (str_contains($uploadKey, '[]') === false) {
                  $named[$uploadKey][] = $index;
               }
            }
            /** @var array<int,true> $unselected */
            $unselected = [];
            // @@
            foreach ($named as $indexes) {
               if (count($indexes) < 2) {
                  continue;
               }

               $kept = [];
               foreach ($indexes as $index) {
                  if ($this->files[$index]['error'] !== UPLOAD_ERR_NO_FILE) {
                     $kept[$index] = true;
                  }
               }
               if ($kept === []) {
                  $kept[$indexes[count($indexes) - 1]] = true;
               }

               foreach ($indexes as $index) {
                  if (isSet($kept[$index]) === false && $this->files[$index]['error'] === UPLOAD_ERR_NO_FILE) {
                     $unselected[$index] = true;
                  }
               }
            }

            // @@
            foreach ($this->files as $index => $file) {
               if (isSet($unselected[$index])) {
                  continue;
               }

               $uploadKey = $this->filesKeys[$index] ?? '';
               $filesEncoded .= urlencode($uploadKey) . '=' . $index . '&';
            }

            if ($filesEncoded !== '') { // @phpstan-ignore notIdentical.alwaysTrue
               $filesData = $this->files;
               /** @var array<int,true> $seen */
               $seen = [];
               $valid = true;

               parse_str($filesEncoded, $filesParsed);
               array_walk_recursive(
                  $filesParsed,
                  function (&$value) use ($filesData, &$seen, &$valid): void {
                     if (
                        ! is_string($value)
                        || $value === ''
                        || strspn($value, '0123456789') !== strlen($value)
                     ) {
                        $valid = false;
                        return;
                     }

                     $index = (int) $value;
                     if (
                        (string) $index !== $value
                        || ! isset($filesData[$index])
                        || isset($seen[$index])
                     ) {
                        $valid = false;
                        return;
                     }

                     $seen[$index] = true;
                     $value = $filesData[$index];
                  }
               );

               // ! parse_str() silently overwrites normalized duplicates and
               //   parent/child collisions. Requiring an exact index bijection
               //   prevents any created tempfile from disappearing outside
               //   both decoder and Request cleanup ownership.
               if (! $valid || count($seen) !== count($filesData) - count($unselected)) {
                  $this->refused = 400;
                  $Request->Body->waiting = false;
                  $this->abort();

                  if ($Package instanceof TCP_Packages) {
                     $Package->reject("HTTP/1.1 400 Bad Request\r\n\r\n");
                  }
                  else {
                     $Package->rejected = true;
                  }

                  return false;
               }
            }
         }

         // @ Transfer both maps together. Until the files setter succeeds,
         //   abort() remains the sole owner of every exact temporary path.
         $Request->fields = $fieldsParsed; // @phpstan-ignore assign.propertyType
         $Request->files = $filesParsed; // @phpstan-ignore assign.propertyType

         // @ Transfer ownership to Request. Once these arrays are cleared,
         //   disconnect()/destruction cannot delete completed uploads that the
         //   handler still needs; Request::clean() owns their final reclamation.
      }
      catch (Throwable) {
         $this->refused = 503;
         $Request->Body->waiting = false;
         $this->abort();

         if (! $Package->rejected) {
            if ($Package instanceof TCP_Packages) {
               $Package->reject("HTTP/1.1 503 Service Unavailable\r\n\r\n");
            }
            else {
               $Package->rejected = true;
            }
         }

         return false;
      }

      $this->fields = [];
      $this->fieldsEncoded = '';
      $this->fieldsSize = 0;
      $this->fieldsBlocks = 0;
      $this->keysBlocks = 0;
      $this->filesSize = 0;
      $this->nodes = 0;
      $this->currentFieldName = '';
      $this->pendingFile = '';
      // ! The values now belong to the Request, dispatched and freed with it,
      //   so they leave the unfinished-body budget here — `abort()` returns
      //   early once `$finished` is set and would never release them.
      $this->Bodies->release();
      $this->files = [];
      $this->filesKeys = [];
      $this->finished = true;

      // :
      return true;
   }
}
