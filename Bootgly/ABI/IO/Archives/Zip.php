<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO\Archives;


use const E_WARNING;
use const PATHINFO_EXTENSION;
use const PHP_INT_MAX;
use const ZLIB_ENCODING_RAW;
use const ZLIB_FINISH;
use const ZLIB_STREAM_END;
use const ZLIB_SYNC_FLUSH;
use function array_key_exists;
use function clearstatcache;
use function count;
use function explode;
use function fclose;
use function fopen;
use function fread;
use function fseek;
use function fstat;
use function function_exists;
use function hash_final;
use function hash_init;
use function hash_update;
use function implode;
use function in_array;
use function inflate_add;
use function inflate_get_read_len;
use function inflate_get_status;
use function inflate_init;
use function intdiv;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function ltrim;
use function max;
use function min;
use function pathinfo;
use function preg_match;
use function restore_error_handler;
use function set_error_handler;
use function sprintf;
use function stat;
use function str_contains;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function unpack;
use function usort;
use Closure;
use InflateContext;
use InvalidArgumentException;

use Bootgly\ABI\IO\Archives;
use Bootgly\ABI\IO\Archives\Zip\Refusal;


/**
 * Safe streaming PKZIP archive reader (central-directory truth, zero disk writes).
 *
 * Lists the entries of an archive on disk and streams each one out over core PHP
 * (plus `ext-zlib` when reading deflated entries), refusing the vectors an
 * untrusted upload can use against the server:
 *
 * - Methods `0` (stored) and `8` (deflate, via incremental `inflate_add`) only.
 * - Refuses stream-wrapper URIs and non-regular files (FIFOs/devices/sockets/dirs),
 *   ZIP64, multi-disk, encrypted entries (flags or AE-x method `99`), symlinks
 *   and special Unix file types (regardless of creator OS) plus Windows NTFS
 *   reparse points, path traversal (`..`), absolute paths (`/x`, `//host/x`,
 *   `C:x`, including after `./` collapse), invalid names (empty, C0/DEL/C1/BiDi
 *   controls, non-UTF-8, trailing `/.`, over `PATH` bytes or `DEPTH` segments),
 *   duplicate paths (including directory/file collisions), overlapping physical
 *   entry spans, ambiguous/spoofed EOCD records, non-contiguous CD/EOCD offsets,
 *   Info-ZIP `0x7075` Unicode path differentials, local/central header mismatches,
 *   and corrupt/truncated/trailing deflate streams.
 * - Enforces caps on entry count (`$entries`), total uncompressed bytes (`$bytes`),
 *   per-entry and aggregate expansion ratio above `SMALL` (`$ratio`), central
 *   directory size (`DIRECTORY`), and bounded inflate steps (`STEP = 4096`
 *   compressed bytes per `inflate_add` call) with live size/bytes and CRC-32 checks.
 * - Directories are omitted from `list()`; files whose extension is not in
 *   `$extensions` (when non-null) are listed with `'skipped' => 'extension'` and
 *   refused if passed to `stream()`/`read()`.
 *
 * Every archive refusal throws `Zip\Refusal` with a typed `$reason` and never
 * quotes untrusted entry names in its message.
 */
final class Zip implements Archives
{
   /** Default maximum number of central-directory entries accepted. */
   public const int ENTRIES = 20_000;
   /** Default maximum total uncompressed bytes accepted across the archive (2 GiB). */
   public const int BYTES = 2_147_483_648;
   /** Default maximum expansion ratio enforced above `SMALL`. */
   public const int RATIO = 200;
   /** Size threshold (64 KiB) at or below which ratio checks are skipped. */
   public const int SMALL = 65_536;
   /**
    * Default allowed lowercase file extensions (no leading dot).
    * @var array<int,string>
    */
   public const array EXTENSIONS = [
      'html', 'json', 'css', 'js', 'woff2', 'ttf', 'otf', 'jpg', 'png', 'webp', 'svg', 'mp4', 'webm', 'wav', 'mp3', 'md', 'txt'
   ];
   /** Maximum central directory size read into memory (32 MiB). */
   public const int DIRECTORY = 33_554_432;
   /** Maximum entry path byte length accepted. */
   public const int PATH = 4_096;
   /** Maximum normalized path segment depth accepted. */
   public const int DEPTH = 128;
   private const int CHUNK = 1_048_576;
   /** Compressed bytes fed to one `inflate_add` call (deflate caps near 1032:1, so <= ~4 MiB out). */
   private const int STEP = 4_096;

   // * Config
   /** Archive path on disk (opened read-only). */
   public private(set) string $file;
   /** Maximum number of central-directory entries accepted. */
   public private(set) int $entries;
   /** Maximum total uncompressed bytes accepted across the archive. */
   public private(set) int $bytes;
   /** Maximum expansion ratio accepted above `SMALL`. */
   public private(set) int $ratio;
   /**
    * Normalized allowed lowercase extensions, or `null` when all extensions are permitted.
    * @var null|array<int,string>
    */
   public private(set) null|array $extensions;

   // * Data
   // ...

   // * Metadata
   /** @var null|array<int,array{path:string,method:int,crc:int,compressed:int,size:int,offset:int,skipped:null|string}> */
   private null|array $listed = null;


   /**
    * @param string $file Path to the ZIP archive on disk (opened read-only).
    * @param int $entries Maximum number of central-directory entries accepted (`>= 0`).
    * @param int $bytes Maximum total uncompressed bytes accepted (`>= 0`).
    * @param int $ratio Maximum uncompressed-to-compressed ratio above `SMALL` (`>= 1`).
    * @param null|array<int|string,mixed> $extensions Lowercase extensions without dot; `null` allows all extensions.
    *
    * @throws InvalidArgumentException When limits or extensions are invalid.
    */
   public function __construct (
      string $file,
      int $entries = self::ENTRIES,
      int $bytes = self::BYTES,
      int $ratio = self::RATIO,
      null|array $extensions = self::EXTENSIONS
   )
   {
      // ? Validate bounds
      if ($entries < 0) {
         throw new InvalidArgumentException('Zip entries cap must be greater than or equal to 0.');
      }
      if ($bytes < 0) {
         throw new InvalidArgumentException('Zip bytes cap must be greater than or equal to 0.');
      }
      if ($ratio < 1) {
         throw new InvalidArgumentException('Zip ratio cap must be greater than or equal to 1.');
      }

      // ! Normalize allowed extensions when an allowlist is provided
      $normalized = null;
      if ($extensions !== null) {
         $normalized = [];
         foreach ($extensions as $extension) {
            if (is_string($extension) === false) {
               throw new InvalidArgumentException('Zip extensions must be non-empty strings.');
            }
            if (preg_match('/[\x00-\x20\x7F]/', $extension) === 1) {
               throw new InvalidArgumentException('Zip extensions must not contain whitespace or control characters.');
            }
            $clean = ltrim(strtolower($extension), '.');
            if ($clean === '') {
               throw new InvalidArgumentException('Zip extensions must be non-empty strings.');
            }
            $normalized[] = $clean;
         }
      }

      // * Config
      $this->file = $file;
      $this->entries = $entries;
      $this->bytes = $bytes;
      $this->ratio = $ratio;
      $this->extensions = $normalized;
   }

   /**
    * List the archive's files (directories omitted), in central-directory order.
    *
    * `skipped` is `'extension'` when excluded by `$extensions`, or `null` otherwise.
    *
    * @return array<int,array{path:string,method:int,crc:int,compressed:int,size:int,offset:int,skipped:null|string}>
    * @throws Refusal
    */
   public function list (): array
   {
      // ?: Listed once
      if ($this->listed !== null) {
         return $this->listed;
      }

      [$Handle, $length] = $this->open();
      try {
         [$count, $size, $offset] = self::locate($Handle, $length);
         // ?
         if ($count > $this->entries) {
            throw new Refusal('entries', "The archive holds {$count} entries (at most {$this->entries})");
         }
         // ? Larger than its records can be (46 bytes + three fields of at most 65,535 each), or than the cap
         if ($size > self::DIRECTORY || $size > $count * (46 + 3 * 65_535)) {
            throw new Refusal('corrupt', 'The central directory is larger than its entries can be');
         }

         $directory = '';
         if ($size > 0) {
            if (fseek($Handle, $offset) !== 0) {
               throw new Refusal('corrupt', 'Cannot seek to the central directory');
            }
            $directory = self::take($Handle, $size);
         }

         $entries = [];
         $paths = [];
         $spans = [];
         $nameMismatch = false;
         $total = 0;
         $totalCompressed = 0;
         $at = 0;

         // @@ One central-directory record per entry
         for ($i = 0; $i < $count; $i++) {
            if (strlen($directory) < $at + 46 || substr($directory, $at, 4) !== "PK\x01\x02") {
               throw new Refusal('corrupt', 'A central-directory record is truncated or missing');
            }
            $unpacked = unpack(
               'vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/vdisk/vinternal/Vexternal/Voffset',
               substr($directory, $at + 4, 42)
            );
            if (is_array($unpacked) === false) {
               throw new Refusal('corrupt', 'Cannot unpack a central-directory record');
            }

            $made = (int) $unpacked['made'];
            $flags = (int) $unpacked['flags'];
            $method = (int) $unpacked['method'];
            $crc = (int) $unpacked['crc'];
            $compressed = (int) $unpacked['compressed'];
            $uncompressed = (int) $unpacked['size'];
            $nameLength = (int) $unpacked['name'];
            $extraLength = (int) $unpacked['extra'];
            $commentLength = (int) $unpacked['comment'];
            $disk = (int) $unpacked['disk'];
            $external = (int) $unpacked['external'];
            $localOffset = (int) $unpacked['offset'];

            $recordEnd = $at + 46 + $nameLength + $extraLength + $commentLength;
            if ($recordEnd > $size) {
               throw new Refusal('corrupt', 'A central-directory record is truncated');
            }

            $name = substr($directory, $at + 46, $nameLength);
            $extra = substr($directory, $at + 46 + $nameLength, $extraLength);
            $at = $recordEnd;

            // ? ZIP64 sentinels
            if (
               $compressed === 0xFFFFFFFF
               || $uncompressed === 0xFFFFFFFF
               || $localOffset === 0xFFFFFFFF
               || $disk === 0xFFFF
            ) {
               throw new Refusal('zip64', 'ZIP64 archives are not accepted');
            }
            // ? Inspect CD extra fields for ZIP64 (0x0001) and Info-ZIP Unicode Path (0x7075) differentials
            if ($extra !== '') {
               self::inspect($extra, $name);
            }
            // ? Multi-disk entry
            if ($disk !== 0) {
               throw new Refusal('multidisk', 'Multi-disk archives are not accepted');
            }
            // ? Encryption: traditional (bit 0), strong (bit 6), masked CD (bit 13), or AE-x (method 99)
            if (($flags & 0x2041) !== 0 || $method === 99) {
               throw new Refusal('encrypted', 'Encrypted entries are not accepted');
            }

            // ? Symlinks & special Unix file types (creator-agnostic) plus Windows NTFS reparse points
            $creator = $made >> 8;
            $unixType = ($external >> 16) & 0xF000;
            if ($unixType !== 0) {
               if ($unixType === 0xA000) {
                  throw new Refusal('symlink', 'Symbolic links are not accepted');
               }
               if ($unixType !== 0x8000 && $unixType !== 0x4000) {
                  throw new Refusal('symlink', 'Special Unix file types are not accepted');
               }
            }
            if (in_array($creator, [0, 10, 11, 14], true) && ($external & 0x0400) !== 0) {
               throw new Refusal('symlink', 'Symbolic links are not accepted');
            }

            $path = self::normalize($name);
            $isDirectory = str_ends_with($path, '/');
            if ($unixType === 0x4000 && $isDirectory === false) {
               $path = "{$path}/";
               $isDirectory = true;
            }
            if ($unixType === 0x8000 && $isDirectory === true) {
               throw new Refusal('invalid', 'A regular file entry cannot end with a directory separator');
            }

            // ? Supported methods only (stored or deflate)
            if (in_array($method, [0, 8], true) === false) {
               throw new Refusal('method', "Compression method {$method} is not accepted (stored or deflate only)");
            }
            if ($method === 0 && $compressed !== $uncompressed) {
               throw new Refusal('corrupt', 'A stored entry declares mismatched sizes');
            }
            if ($method === 8 && $compressed === 0) {
               throw new Refusal('corrupt', 'A deflated entry has zero compressed bytes');
            }

            // ? Directory entries: require empty content (stored 0 B, or canonical empty raw deflate 2 B / 5 B)
            if ($isDirectory === true) {
               if (
                  $uncompressed !== 0
                  || $crc !== 0
                  || ($method === 0 && $compressed !== 0)
                  || ($method === 8 && $compressed !== 2 && $compressed !== 5)
               ) {
                  throw new Refusal('corrupt', 'A directory entry cannot carry payload data');
               }
               if ($path !== '/') {
                  $dirPath = substr($path, 0, -1);
                  $paths[] = [str_replace('/', "\0", $dirPath), $dirPath, true];
               }

               [$spanEnd, $matchedName] = self::verify(
                  $Handle,
                  $offset,
                  $localOffset,
                  $flags,
                  $method,
                  $crc,
                  $compressed,
                  $uncompressed,
                  $name,
                  true
               );
               $spans[] = [$localOffset, $spanEnd];
               if ($matchedName === false) {
                  $nameMismatch = true;
               }

               continue;
            }

            $paths[] = [str_replace('/', "\0", $path), $path, false];

            // ? Zip-bomb metadata caps: per-entry ratio and aggregate uncompressed bytes
            if (self::exceed($uncompressed, $compressed, $this->ratio)) {
               throw new Refusal('ratio', "An entry expands over {$this->ratio}:1");
            }
            if ($uncompressed > $this->bytes - $total) {
               throw new Refusal('bytes', "The archive expands over {$this->bytes} bytes");
            }
            $total += $uncompressed;
            $totalCompressed += $compressed;

            // @ Verify local header + optional data descriptor and record physical span
            [$spanEnd, $matchedName] = self::verify(
               $Handle,
               $offset,
               $localOffset,
               $flags,
               $method,
               $crc,
               $compressed,
               $uncompressed,
               $name
            );
            $spans[] = [$localOffset, $spanEnd];
            if ($matchedName === false) {
               $nameMismatch = true;
            }

            $skipped = null;
            if ($this->extensions !== null) {
               $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
               $skipped = in_array($extension, $this->extensions, true) === true ? null : 'extension';
            }

            $entries[] = [
               'path' => $path,
               'method' => $method,
               'crc' => $crc,
               'compressed' => $compressed,
               'size' => $uncompressed,
               'offset' => $localOffset,
               'skipped' => $skipped
            ];
         }

         // ? Trailing bytes inside central directory
         if ($at !== $size) {
            throw new Refusal('corrupt', 'The central directory contains unexpected trailing data');
         }

         // ? Aggregate archive expansion ratio cap (evaluated across all entries so order does not cause false refusals)
         if (self::exceed($total, $totalCompressed, $this->ratio)) {
            throw new Refusal('ratio', "The archive expands over {$this->ratio}:1");
         }

         // ? O(N log N) duplicate and file/directory collision check (NUL < every valid path byte, so descendants are adjacent)
         if (count($paths) > 1) {
            usort($paths, static function (array $a, array $b): int {
               $cmp = strcmp($a[0], $b[0]);

               return $cmp !== 0 ? $cmp : ((int) $a[2] <=> (int) $b[2]);
            });
            $pathCount = count($paths);
            for ($p = 1; $p < $pathCount; $p++) {
               $prevPath = $paths[$p - 1][1];
               $prevIsDir = $paths[$p - 1][2];
               $currPath = $paths[$p][1];
               $currIsDir = $paths[$p][2];

               if ($currPath === $prevPath) {
                  if ($prevIsDir === false || $currIsDir === false) {
                     throw new Refusal('duplicate', 'The archive holds a duplicate or colliding path');
                  }
               }
               else if ($prevIsDir === false && str_starts_with($currPath, "{$prevPath}/")) {
                  throw new Refusal('duplicate', 'An archive path collides as both a file and a directory');
               }
            }
         }

         // ? Enforce contiguous non-overlapping physical coverage of [0, $offset) (blocks overlapping bombs & orphan-LFH polyglots)
         if ($spans === []) {
            if ($offset !== 0) {
               throw new Refusal('corrupt', 'The archive contains unexpected leading data');
            }
         }
         else {
            usort($spans, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $previousEnd = 0;
            $hasGap = false;
            foreach ($spans as [$start, $end]) {
               if ($start < $previousEnd) {
                  throw new Refusal('overlap', 'Archive entries overlap');
               }
               if ($start > $previousEnd) {
                  $hasGap = true;
               }
               $previousEnd = $end;
            }
            if ($hasGap === true || $previousEnd !== $offset) {
               throw new Refusal('corrupt', 'Archive entries do not cover the archive contiguously');
            }
         }

         // ? Local vs central entry-name mismatch (checked after overlap so shared offsets report overlap)
         if ($nameMismatch === true) {
            throw new Refusal('corrupt', 'Local and central headers disagree on entry name');
         }
      }
      finally {
         fclose($Handle);
      }

      // :
      return $this->listed = $entries;
   }

   /**
    * Stream one listed entry's bytes to `$Sink` (`fn (string $chunk): void`),
    * enforcing extension policy, upfront ratio/size caps, bounded inflate steps,
    * live size/bytes bounds, deflate stream completeness, and CRC-32 verification.
    *
    * @param array{path:string,method:int,crc:int,compressed:int,size:int,offset:int,skipped:null|string} $entry
    * @param Closure(string):void $Sink
    * @throws Refusal
    */
   public function stream (array $entry, Closure $Sink): void
   {
      $parsed = self::parse($entry);
      $path = $parsed['path'];
      $method = $parsed['method'];
      $compressed = $parsed['compressed'];
      $size = $parsed['size'];
      $offset = $parsed['offset'];
      $crc = $parsed['crc'];

      // ? Refuse skipped entries, directory/empty paths, and extensions outside this instance's allowlist
      if ($parsed['skipped'] !== null) {
         throw new Refusal('extension', 'The entry is skipped by the extension policy');
      }
      if ($path === '' || str_ends_with($path, '/')) {
         throw new Refusal('invalid', 'A directory or empty path cannot be streamed');
      }
      if ($this->extensions !== null) {
         $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));
         if (in_array($extension, $this->extensions, true) === false) {
            throw new Refusal('extension', 'The entry is skipped by the extension policy');
         }
      }

      if (in_array($method, [0, 8], true) === false) {
         throw new Refusal('method', "Compression method {$method} is not accepted (stored or deflate only)");
      }
      if ($offset < 0 || $compressed < 0 || $size < 0) {
         throw new Refusal('corrupt', 'Invalid entry metadata');
      }
      if ($method === 0 && $compressed !== $size) {
         throw new Refusal('corrupt', 'A stored entry declares mismatched sizes');
      }
      if ($method === 8 && $compressed === 0) {
         throw new Refusal('corrupt', 'A deflated entry has zero compressed bytes');
      }
      if ($size > $this->bytes) {
         throw new Refusal('bytes', "The entry expands over {$this->bytes} bytes");
      }
      if (self::exceed($size, $compressed, $this->ratio)) {
         throw new Refusal('ratio', "The entry expands over {$this->ratio}:1");
      }

      [$Handle, $length] = $this->open();
      try {
         // # Re-check local header bounds, name, extra fields, and metadata (guards against TOCTOU mutation)
         if ($length < 30 || $offset > $length - 30 || fseek($Handle, $offset) !== 0) {
            throw new Refusal('corrupt', 'The local file header is missing');
         }
         $local = self::take($Handle, 30);
         if (substr($local, 0, 4) !== "PK\x03\x04") {
            throw new Refusal('corrupt', 'The local file header is missing');
         }
         $header = unpack('vflags/vmethod/x4/Vcrc/Vcompressed/Vsize/vname/vextra', substr($local, 6, 24));
         if (is_array($header) === false) {
            throw new Refusal('corrupt', 'Cannot unpack the local file header');
         }
         $localFlags = (int) $header['flags'];
         $localMethod = (int) $header['method'];
         $localCrc = (int) $header['crc'];
         $localCompressed = (int) $header['compressed'];
         $localSize = (int) $header['size'];
         if ($localCompressed === 0xFFFFFFFF || $localSize === 0xFFFFFFFF) {
            throw new Refusal('zip64', 'ZIP64 archives are not accepted');
         }
         if (($localFlags & 0x2041) !== 0 || $localMethod === 99) {
            throw new Refusal('encrypted', 'Encrypted entries are not accepted');
         }
         if ($localMethod !== $method) {
            throw new Refusal('corrupt', 'Local and central headers disagree on compression method');
         }
         $hasDescriptor = ($localFlags & 0x0008) !== 0;
         if ($hasDescriptor === false) {
            if ($localCrc !== $crc || $localCompressed !== $compressed || $localSize !== $size) {
               throw new Refusal('corrupt', 'Local and central headers disagree on entry metadata');
            }
         }
         else if (
            ($localCrc !== 0 && $localCrc !== $crc)
            || ($localCompressed !== 0 && $localCompressed !== $compressed)
            || ($localSize !== 0 && $localSize !== $size)
         ) {
            throw new Refusal('corrupt', 'Local and central headers disagree on entry metadata');
         }
         $localNameLength = (int) $header['name'];
         $localExtraLength = (int) $header['extra'];
         $headerTail = $localNameLength + $localExtraLength;
         if ($offset > $length - 30 - $headerTail) {
            throw new Refusal('corrupt', 'The entry is truncated');
         }
         $localName = $localNameLength > 0 ? self::take($Handle, $localNameLength) : '';
         if (self::normalize($localName) !== $path) {
            throw new Refusal('corrupt', 'Local and central headers disagree on entry name');
         }
         $localExtra = $localExtraLength > 0 ? self::take($Handle, $localExtraLength) : '';
         if ($localExtra !== '') {
            self::inspect($localExtra, $localName);
         }
         $dataStart = $offset + 30 + $headerTail;
         if ($compressed > $length - $dataStart) {
            throw new Refusal('corrupt', 'The entry is truncated');
         }

         $Inflate = null;
         if ($method === 8) {
            if (
               function_exists('inflate_init') === false
               || function_exists('inflate_add') === false
               || function_exists('inflate_get_status') === false
               || function_exists('inflate_get_read_len') === false
            ) {
               throw new Refusal('deflate', 'ext-zlib is required to read deflated ZIP entries');
            }
            $Inflate = inflate_init(ZLIB_ENCODING_RAW);
            if ($Inflate === false) {
               throw new Refusal('corrupt', 'Cannot initialize deflate decoder');
            }
         }

         $CRC = hash_init('crc32b');
         $left = $compressed;
         $written = 0;
         $ended = false;

         // @@ Compressed chunks in, bounded plain steps out
         while ($left > 0) {
            $chunk = self::take($Handle, min(self::CHUNK, $left));
            $chunkLength = strlen($chunk);
            $left -= $chunkLength;
            $span = $Inflate === null ? $chunkLength : self::STEP;

            // @@ One bounded step at a time, checked before sinking
            for ($at = 0; $at < $chunkLength; $at += $span) {
               $slice = $span === $chunkLength ? $chunk : substr($chunk, $at, $span);
               $last = ($left === 0 && $at + strlen($slice) >= $chunkLength);

               if ($Inflate !== null) {
                  $plain = self::inflate($Inflate, $slice, $last ? ZLIB_FINISH : ZLIB_SYNC_FLUSH);
                  if ($plain === false) {
                     throw new Refusal('corrupt', 'The entry does not inflate');
                  }
               }
               else {
                  $plain = $slice;
               }

               $plainLength = strlen($plain);
               // ? Live size check: refuse lying bombs before sinking
               if ($plainLength > $size - $written || $plainLength > $this->bytes - $written) {
                  throw new Refusal('bytes', 'The entry expands past its declared size');
               }
               $written += $plainLength;

               if ($Inflate !== null && inflate_get_status($Inflate) === ZLIB_STREAM_END) {
                  if (inflate_get_read_len($Inflate) !== $compressed) {
                     throw new Refusal('corrupt', 'The entry has trailing data after its deflate stream');
                  }
                  $ended = true;
               }

               hash_update($CRC, $plain);
               if ($plain !== '') {
                  $Sink($plain);
               }
            }
         }

         // ? Deflate stream must have terminated cleanly with exact size and CRC-32
         if ($Inflate !== null && $ended === false) {
            throw new Refusal('corrupt', 'The entry has a truncated deflate stream');
         }
         if ($written !== $size) {
            throw new Refusal('corrupt', 'The entry is shorter than its declared size');
         }
         if (hash_final($CRC) !== sprintf('%08x', $crc)) {
            throw new Refusal('crc', 'The entry fails its CRC-32');
         }
      }
      finally {
         fclose($Handle);
      }
   }

   /**
    * Read one listed entry's full bytes in memory (throws on CRC/size refusal
    * without returning partial data).
    *
    * @param array{path:string,method:int,crc:int,compressed:int,size:int,offset:int,skipped:null|string} $entry
    * @throws Refusal
    */
   public function read (array $entry): string
   {
      $parts = [];
      $this->stream($entry, static function (string $chunk) use (&$parts): void {
         $parts[] = $chunk;
      });

      // :
      return implode('', $parts);
   }

   /**
    * Validate `$entry` array keys and scalar types without emitting PHP warnings.
    *
    * @param array<mixed,mixed> $entry
    * @return array{path:string,method:int,crc:int,compressed:int,size:int,offset:int,skipped:null|string}
    * @throws Refusal
    */
   private static function parse (array $entry): array
   {
      if (
         array_key_exists('path', $entry) === false || is_string($entry['path']) === false
         || array_key_exists('method', $entry) === false || is_int($entry['method']) === false
         || array_key_exists('crc', $entry) === false || is_int($entry['crc']) === false
         || array_key_exists('compressed', $entry) === false || is_int($entry['compressed']) === false
         || array_key_exists('size', $entry) === false || is_int($entry['size']) === false
         || array_key_exists('offset', $entry) === false || is_int($entry['offset']) === false
         || array_key_exists('skipped', $entry) === false || ($entry['skipped'] !== null && is_string($entry['skipped']) === false)
      ) {
         throw new Refusal('corrupt', 'Invalid entry metadata');
      }

      // :
      return [
         'path' => $entry['path'],
         'method' => $entry['method'],
         'crc' => $entry['crc'],
         'compressed' => $entry['compressed'],
         'size' => $entry['size'],
         'offset' => $entry['offset'],
         'skipped' => $entry['skipped'],
      ];
   }

   /**
    * Open the archive read-only, rejecting stream wrappers and non-regular files
    * (including FIFOs) before `fopen()` and guarding `(dev, ino)` after `fopen()`.
    *
    * @return array{0:resource,1:int}
    * @throws Refusal
    */
   private function open (): array
   {
      // ? Reject empty paths, NUL bytes, and PHP stream wrappers (matching php_stream_locate_url_wrapper, incl. slashless data:) before stat()
      if (
         $this->file === ''
         || str_contains($this->file, "\0")
         || str_starts_with($this->file, 'data:')
         || preg_match('/^[A-Za-z0-9+.-]{2,}:\/\//', $this->file) === 1
      ) {
         throw new Refusal('corrupt', 'The archive path is invalid');
      }

      // ! Fresh stat() before fopen() so FIFOs, sockets, devices and directories fail without blocking
      clearstatcache(true, $this->file);
      set_error_handler(static fn (): bool => true, E_WARNING);
      try {
         $pre = stat($this->file);
      }
      finally {
         restore_error_handler();
      }
      if (is_array($pre) === false) {
         throw new Refusal('corrupt', 'The archive cannot be opened');
      }
      if (($pre['mode'] & 0o170000) !== 0o100000) {
         throw new Refusal('corrupt', 'The archive must be a regular file');
      }

      set_error_handler(static fn (): bool => true, E_WARNING);
      try {
         $Handle = fopen($this->file, 'rb');
      }
      finally {
         restore_error_handler();
      }
      // ?
      if (is_resource($Handle) === false) {
         throw new Refusal('corrupt', 'The archive cannot be opened');
      }

      $stat = fstat($Handle);
      // ? Regular file only and identical (dev, ino) to pre-check
      if (
         is_array($stat) === false
         || (($stat['mode'] & 0o170000) !== 0o100000)
         || $stat['dev'] !== $pre['dev']
         || $stat['ino'] !== $pre['ino']
      ) {
         fclose($Handle);
         throw new Refusal('corrupt', 'The archive must be a regular file');
      }

      // :
      return [$Handle, $stat['size']];
   }

   /**
    * Locate the unambiguous EOCD record whose comment length reaches EOF exactly
    * and whose central directory ends contiguously at EOCD → `[entries, directory size, directory offset]`.
    *
    * @param resource $Handle
    * @return array{0:int,1:int,2:int}
    * @throws Refusal
    */
   private static function locate (mixed $Handle, int $length): array
   {
      // ? Smaller than the minimum 22-byte EOCD record
      if ($length < 22) {
         throw new Refusal('corrupt', 'Not a ZIP archive (no end of central directory)');
      }

      // ! EOCD is 22 bytes plus a comment of at most 65,535 bytes
      $span = min($length, 22 + 65_535);
      $tailStart = $length - $span;
      if (fseek($Handle, $tailStart) !== 0) {
         throw new Refusal('corrupt', 'Cannot seek to the end of central directory');
      }
      $tail = self::take($Handle, $span);
      $tailLength = strlen($tail);

      $cursor = $tailLength - 22;
      $matched = null;
      $hits = 0;

      // @@ Scan backwards for every PK\x05\x06 whose comment length reaches EOF exactly
      while ($cursor >= 0) {
         $at = strrpos($tail, "PK\x05\x06", $cursor - $tailLength);
         if ($at === false) {
            break;
         }
         $comment = unpack('vlength', substr($tail, $at + 20, 2));
         if (is_array($comment) && 22 + (int) $comment['length'] === $tailLength - $at) {
            $matched = $at;
            $hits++;
            if ($hits > 1) {
               throw new Refusal('corrupt', 'Ambiguous end-of-central-directory records');
            }
         }
         $cursor = $at - 1;
      }

      // ?
      if ($matched === null) {
         throw new Refusal('corrupt', 'Not a ZIP archive (no valid end of central directory)');
      }

      $eocdOffset = $tailStart + $matched;

      $end = unpack('vdisk/vstart/vhere/vtotal/Vsize/Voffset', substr($tail, $matched + 4, 16));
      if (is_array($end) === false) {
         throw new Refusal('corrupt', 'Cannot unpack end of central directory');
      }

      $disk = (int) $end['disk'];
      $start = (int) $end['start'];
      $here = (int) $end['here'];
      $total = (int) $end['total'];
      $cdSize = (int) $end['size'];
      $cdOffset = (int) $end['offset'];

      // ? ZIP64 sentinels in EOCD (checked before multi-disk so 0xFFFF reports zip64)
      if (
         $disk === 0xFFFF
         || $start === 0xFFFF
         || $here === 0xFFFF
         || $total === 0xFFFF
         || $cdSize === 0xFFFFFFFF
         || $cdOffset === 0xFFFFFFFF
      ) {
         throw new Refusal('zip64', 'ZIP64 archives are not accepted');
      }
      if ($disk !== 0 || $start !== 0 || $here !== $total) {
         throw new Refusal('multidisk', 'Multi-disk archives are not accepted');
      }

      // ? Inspect ZIP64 EOCD locator ONLY when a >= 20-byte gap sits between CD end and EOCD (avoids CD-comment false positive)
      if ($eocdOffset >= 20 && $cdOffset + $cdSize <= $eocdOffset - 20) {
         if ($matched >= 20) {
            $locatorSig = substr($tail, $matched - 20, 4);
         }
         else {
            if (fseek($Handle, $eocdOffset - 20) !== 0) {
               throw new Refusal('corrupt', 'Cannot inspect bytes preceding the end of central directory');
            }
            $locatorSig = self::take($Handle, 4);
         }
         if ($locatorSig === "PK\x06\x07") {
            throw new Refusal('zip64', 'ZIP64 archives are not accepted');
         }
      }

      // ? Strict CD/EOCD contiguity (blocks concat-offset Janus polyglots and out-of-bounds CDs)
      if ($cdOffset + $cdSize !== $eocdOffset) {
         throw new Refusal('corrupt', 'The central directory does not end at the end of central directory');
      }

      // :
      return [$total, $cdSize, $cdOffset];
   }

   /**
    * Verify one entry's local file header (and data descriptor when bit 3 is set)
    * against its central-directory metadata → `[spanEnd, localNameMatches]`.
    *
    * @param resource $Handle
    * @return array{0:int,1:bool}
    * @throws Refusal
    */
   private static function verify (
      mixed $Handle,
      int $cdOffset,
      int $localOffset,
      int $flags,
      int $method,
      int $crc,
      int $compressed,
      int $uncompressed,
      string $name,
      bool $isDirectory = false
   ): array
   {
      if ($localOffset + 30 > $cdOffset || fseek($Handle, $localOffset) !== 0) {
         throw new Refusal('corrupt', 'A local file header lies outside the archive');
      }
      $local = self::take($Handle, 30);
      if (substr($local, 0, 4) !== "PK\x03\x04") {
         throw new Refusal('corrupt', 'A local file header signature is missing or invalid');
      }
      $header = unpack('vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcompressed/Vsize/vname/vextra', substr($local, 4, 26));
      if (is_array($header) === false) {
         throw new Refusal('corrupt', 'Cannot unpack a local file header');
      }

      $localFlags = (int) $header['flags'];
      $localMethod = (int) $header['method'];
      $localCrc = (int) $header['crc'];
      $localCompressed = (int) $header['compressed'];
      $localUncompressed = (int) $header['size'];
      $localNameLength = (int) $header['name'];
      $localExtraLength = (int) $header['extra'];

      if ($localCompressed === 0xFFFFFFFF || $localUncompressed === 0xFFFFFFFF) {
         throw new Refusal('zip64', 'ZIP64 archives are not accepted');
      }
      if (($localFlags & 0x2041) !== 0 || $localMethod === 99) {
         throw new Refusal('encrypted', 'Encrypted entries are not accepted');
      }
      if ($localMethod !== $method) {
         throw new Refusal('corrupt', 'Local and central headers disagree on compression method');
      }
      if ((($flags ^ $localFlags) & 0x0008) !== 0) {
         throw new Refusal('corrupt', 'Local and central headers disagree on data-descriptor flag');
      }

      $hasDescriptor = ($localFlags & 0x0008) !== 0;
      if ($hasDescriptor === false) {
         if ($localCrc !== $crc || $localCompressed !== $compressed || $localUncompressed !== $uncompressed) {
            throw new Refusal('corrupt', 'Local and central headers disagree on entry metadata');
         }
      }
      else if (
         ($localCrc !== 0 && $localCrc !== $crc)
         || ($localCompressed !== 0 && $localCompressed !== $compressed)
         || ($localUncompressed !== 0 && $localUncompressed !== $uncompressed)
      ) {
         throw new Refusal('corrupt', 'Local and central headers disagree on entry metadata');
      }

      $dataStart = $localOffset + 30 + $localNameLength + $localExtraLength;
      $dataEnd = $dataStart + $compressed;
      if ($dataEnd > $cdOffset) {
         throw new Refusal('corrupt', 'An entry payload extends past the central directory');
      }

      $localName = $localNameLength > 0 ? self::take($Handle, $localNameLength) : '';
      $localExtra = $localExtraLength > 0 ? self::take($Handle, $localExtraLength) : '';
      if ($localExtra !== '') {
         self::inspect($localExtra, $localName);
      }

      // ? Deflated directory entries may carry only canonical empty raw deflate streams (2 B or 5 B, no ext-zlib needed)
      if ($isDirectory === true && $method === 8) {
         $dirPayload = self::take($Handle, $compressed);
         if (
            ($compressed === 2 && $dirPayload !== "\x03\x00")
            || ($compressed === 5 && $dirPayload !== "\x01\x00\x00\xff\xff")
         ) {
            throw new Refusal('corrupt', 'A directory entry cannot carry payload data');
         }
      }

      $spanEnd = $dataEnd;
      // ? When bit 3 (data descriptor) is set, verify the trailing 12- or 16-byte descriptor matches central directory
      if ($hasDescriptor === true) {
         if ($dataEnd + 12 > $cdOffset || fseek($Handle, $dataEnd) !== 0) {
            throw new Refusal('corrupt', 'A data descriptor is truncated or missing');
         }
         $available = min(16, $cdOffset - $dataEnd);
         $descriptor = self::take($Handle, $available);

         $matchedDescriptor = false;
         // @ Prefer 16-byte form with optional PK\x07\x08 signature when present and matching
         if ($available === 16 && substr($descriptor, 0, 4) === "PK\x07\x08") {
            $dd16 = unpack('Vcrc/Vcompressed/Vsize', substr($descriptor, 4, 12));
            if (
               is_array($dd16)
               && (int) $dd16['crc'] === $crc
               && (int) $dd16['compressed'] === $compressed
               && (int) $dd16['size'] === $uncompressed
            ) {
               $spanEnd = $dataEnd + 16;
               $matchedDescriptor = true;
            }
         }
         // @ Fall back to 12-byte signatureless form (covers CRC === 0x08074b50 too)
         if ($matchedDescriptor === false) {
            $dd12 = unpack('Vcrc/Vcompressed/Vsize', substr($descriptor, 0, 12));
            if (
               is_array($dd12)
               && (int) $dd12['crc'] === $crc
               && (int) $dd12['compressed'] === $compressed
               && (int) $dd12['size'] === $uncompressed
            ) {
               $spanEnd = $dataEnd + 12;
               $matchedDescriptor = true;
            }
         }
         if ($matchedDescriptor === false) {
            throw new Refusal('corrupt', 'Data descriptor disagrees with central directory');
         }
      }

      // :
      return [$spanEnd, $localName === $name];
   }

   /**
    * Normalize an entry name into a safe relative UTF-8 path (`\` -> `/`, no `.` segments).
    *
    * @throws Refusal
    */
   private static function normalize (string $name): string
   {
      // ? Empty, oversized, invalid UTF-8, or C0/DEL/C1/line-separator/BiDi control characters
      if (
         $name === ''
         || strlen($name) > self::PATH
         || preg_match('//u', $name) !== 1
         || preg_match('/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{061C}\x{200E}\x{200F}\x{2028}\x{2029}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1
      ) {
         throw new Refusal('invalid', 'An entry name is empty, oversized, holds control bytes, or is not valid UTF-8');
      }

      $name = str_replace('\\', '/', $name);
      // ? Absolute: /x, //host/x, C:x
      if (str_starts_with($name, '/') === true || preg_match('/^[A-Za-z]:/', $name) === 1) {
         throw new Refusal('absolute', 'An entry has an absolute path');
      }

      $directory = str_ends_with($name, '/');
      $parts = explode('/', $name);
      // ? Refuse trailing `/.` or bare `.` without a trailing directory slash
      if ($directory === false && $parts[count($parts) - 1] === '.') {
         throw new Refusal('invalid', 'An entry name cannot end with a dot segment');
      }

      $segments = [];
      foreach ($parts as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            throw new Refusal('traversal', 'An entry path climbs out of the archive');
         }
         $segments[] = $segment;
         if (count($segments) > self::DEPTH) {
            throw new Refusal('invalid', 'An entry path exceeds the maximum allowed depth');
         }
      }

      // ? Re-check Windows drive prefix after collapsing leading `./` segments
      if ($segments !== [] && preg_match('/^[A-Za-z]:/', $segments[0]) === 1) {
         throw new Refusal('absolute', 'An entry has an absolute path');
      }

      // ? Benign root directory entry (`./`)
      if ($segments === []) {
         return '/';
      }

      $joined = implode('/', $segments);

      // :
      return $directory === true ? "{$joined}/" : $joined;
   }

   /**
    * Inspect an extra field block for ZIP64 (`0x0001`) and Info-ZIP Unicode Path (`0x7075`) differentials.
    *
    * @throws Refusal
    */
   private static function inspect (string $extra, string $rawName): void
   {
      $at = 0;
      $length = strlen($extra);
      // @@ id (2) + size (2) + data
      while ($at + 4 <= $length) {
         $field = unpack('vid/vsize', substr($extra, $at, 4));
         if (is_array($field) === false) {
            return;
         }
         $id = (int) $field['id'];
         $fieldSize = (int) $field['size'];

         if ($at + 4 + $fieldSize > $length) {
            throw new Refusal('corrupt', 'Truncated extra field');
         }
         if ($id === 0x0001) {
            throw new Refusal('zip64', 'ZIP64 archives are not accepted');
         }
         if ($id === 0x7075) {
            if ($fieldSize < 5) {
               throw new Refusal('corrupt', 'Malformed Unicode path extra field');
            }
            $header = unpack('Cversion/Vcrc', substr($extra, $at + 4, 5));
            if (is_array($header) === false || (int) $header['version'] !== 1) {
               throw new Refusal('corrupt', 'Unsupported Unicode path extra field');
            }
            $unicodeName = substr($extra, $at + 9, $fieldSize - 5);
            if ($unicodeName !== $rawName) {
               throw new Refusal('corrupt', 'Unicode path extra field disagrees with entry name');
            }
         }
         $at += 4 + $fieldSize;
      }

      if ($at !== $length) {
         throw new Refusal('corrupt', 'Trailing bytes in extra field');
      }
   }

   /**
    * Check whether `$uncompressed` exceeds `$ratio` over `$compressed` (overflow-safe, above `SMALL`).
    */
   private static function exceed (int $uncompressed, int $compressed, int $ratio): bool
   {
      if ($uncompressed <= self::SMALL) {
         return false;
      }
      $base = max(1, $compressed);

      // :
      return $base <= intdiv(PHP_INT_MAX, $ratio) && $uncompressed > $base * $ratio;
   }

   /**
    * Feed one bounded slice to `inflate_add()` with scoped `E_WARNING` suppression.
    */
   private static function inflate (InflateContext $Inflate, string $slice, int $flush): false|string
   {
      set_error_handler(static fn (): bool => true, E_WARNING);
      try {
         return inflate_add($Inflate, $slice, $flush);
      }
      finally {
         restore_error_handler();
      }
   }

   /**
    * Read exactly `$length` bytes from `$Handle`.
    *
    * @param resource $Handle
    * @throws Refusal
    */
   private static function take (mixed $Handle, int $length): string
   {
      if ($length <= 0) {
         return '';
      }

      $data = '';
      // @@
      while (($remaining = $length - strlen($data)) > 0) {
         $want = min(self::CHUNK, $remaining);
         set_error_handler(static fn (): bool => true, E_WARNING);
         try {
            $chunk = fread($Handle, $want);
         }
         finally {
            restore_error_handler();
         }
         if ($chunk === false || $chunk === '') {
            throw new Refusal('corrupt', 'The archive is truncated');
         }
         $data .= $chunk;
      }

      // :
      return $data;
   }
}
