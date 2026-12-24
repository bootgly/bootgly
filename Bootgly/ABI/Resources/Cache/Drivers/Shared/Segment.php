<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache\Drivers\Shared;


use const PHP_INT_MAX;
use function array_values;
use function count;
use function hash;
use function intdiv;
use function is_int;
use function max;
use function min;
use function pack;
use function random_bytes;
use function shmop_delete;
use function shmop_read;
use function shmop_size;
use function shmop_write;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function strpos;
use function strrpos;
use function strspn;
use function substr;
use function substr_compare;
use function substr_count;
use function substr_replace;
use function unpack;
use RuntimeException;
use Shmop;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * The record format of the `Shared` cache driver, over raw shared memory.
 *
 * Every read answers bytes, never a value: nothing here deserializes. The bytes
 * are **not trusted** — another process of the same user can write them — so
 * the layout is computed from the size of the segment, never read from it, and
 * each number read is checked before it is used. A structure that fails a check
 * empties the segment instead of being followed.
 *
 * Layout, all numbers little-endian:
 *
 *    header (64)          magic 8 · journal: new block 4, old block 4
 *                         · free blocks 4 · hint 4 · sweep cursor 4 · reserved 4
 *                         · index seed 16 · reserved 16
 *    buckets (4 each)     first block of each chain, 0 when empty
 *    map (1 per block)    0 free, 1 the first of a record, 2 any other of one
 *    heap (64 per block)  the records; blocks are numbered from 1
 *
 * A record is a 48-byte header, then its key, its tags and its serialized value:
 *
 *    index check 4 · next record 4 · blocks here 4 · next extent 4 · expiry 8
 *    · integer, or value length 8 · key length 4 · tags length 4
 *    · prefix length 4 · flags 4
 *
 * It takes one run of blocks when one is free, and else as many extents as
 * needed (`blocks here 4 · next extent 4`, then bytes). Freeing it zeroes its
 * bytes in the map, where free neighbors are one run again with no more work:
 * what a record gave back is always usable, whatever its size was.
 *
 * A writer can be killed between any two writes. A record is complete before it
 * is linked and one 4-byte write links it; the journal names the records whose
 * blocks are being taken or given back, so the next process under the lock
 * settles them by one question: is the record linked?
 *
 * The records this object checked are remembered, and never believed: each use
 * reads the bytes again, under the lock and through the index, and only when
 * they are the very same ones is the work of checking them spared.
 *
 * Every method expects the caller to hold the lock of the segment, and `open()`
 * to have answered true under that same lock.
 */
final class Segment
{
   use Redactable;


   /** Version of the layout; part of the magic and of the derived SysV key. */
   public const int FORMAT = 3;
   /** The smallest segment that holds a cache at all. */
   public const int MINIMUM = 4096;
   private const string MAGIC = "BOOTGLY\x03";
   /** How the header of a sound segment starts: the magic, and no journal open. */
   private const string READY = "BOOTGLY\x03\0\0\0\0\0\0\0\0";
   /** The magic of a segment that is new, or whose format was interrupted. */
   private const string BLANK = "\0\0\0\0\0\0\0\0";
   /** A link to no record. */
   private const string NONE = "\0\0\0\0";
   /** A journal that names nothing. */
   private const string CLOSED = "\0\0\0\0\0\0\0\0";
   /** The magic of a segment that is being removed: whoever is attached leaves it. */
   private const string RETIRED = "RETIRED\0";
   private const int HEADER = 64;
   private const int BLOCK = 64;
   /** Bytes before the payload: of a record, and of each extent after its first. */
   private const int RECORD = 48;
   private const int EXTENT = 8;
   /** How much of a record one read brings: most records whole. */
   private const int HEAD = 256;
   /** The far end ext-shmop can address in one read. */
   private const int CEILING = 0x7fffffff;
   /**
    * Records one chain may hold. The index is keyed by a random seed and holds
    * one bucket for each four blocks, so a longer chain was not built here.
    */
   private const int CHAIN = 256;
   /** Extents one record may be split into: it bounds the work of one write. */
   private const int EXTENTS = 1024;
   /** Bytes of a value that are not worth one more copy to write them at once. */
   private const int LARGE = 16_384;
   /** Bytes of the map read around the hint before the whole map is. */
   private const int WINDOW = 1024;
   /** Records one sweep visits, give or take a chain. */
   private const int BATCH = 256;
   /** Buckets one sweep goes over at most: empty ones cost next to nothing. */
   private const int STRETCH = 16_384;
   /** Blocks one sift goes over at most, and those it reads at once. */
   private const int SPREAD = 262_144;
   private const int CHUNK = 1024;
   /** What reading those counts for, in records: 1 MiB of them is one batch. */
   private const int WEIGHT = 16;
   private const int INTEGER = 1;
   /**
    * Records remembered at most; then all are forgotten. A worker that goes over
    * more keys than these in turn remembers them for nothing.
    */
   private const int KNOWN = 1024;

   // * Data
   private Shmop $Memory;

   // * Metadata
   /** Buckets of the index. */
   public private(set) int $buckets;
   /** Blocks of the heap. */
   public private(set) int $blocks;
   /** Free blocks, as the header counts them. */
   public int $free {
      get {
         $this->settle();

         return $this->available;
      }
   }
   /** Buckets the last `sweep()` went over, or blocks the last `sift()` did. */
   public private(set) int $visited = 0;
   /** Blocks of the records that sweep left where they were. */
   public private(set) int $kept = 0;
   private int $size;
   private int $map;
   private int $heap;
   #[Secret]
   private string $seed = '';
   /**
    * The header as `open()` read it last, or as `commit()` left it; empty while
    * this object is changing it.
    */
   #[Secret]
   private string $header = '';
   /** What follows the hint in that header: the cursor, the seed. */
   #[Secret]
   private string $tail = '';
   /** Whether the numbers of that header were taken (`settle()`). */
   private bool $settled = true;
   private int $available = 0;
   private int $hint = 0;
   /** Bucket where the next automatic sweep starts. */
   private int $cursor = 0;
   /** The key located last (null: none under this seed), its bucket and check. */
   #[Secret]
   private null|string $key = null;
   private int $bucket = 0;
   private int $check = 0;
   /**
    * What the bucket of that key links to, as a `find()` that found nothing left
    * it; null once another lock began, or the link changed.
    */
   private null|int $first = null;
   /** Where the next record is read into, unless it is a known one. */
   private Record $Record;
   /** @var array<int|string,Record> The records known by their key. */
   #[Secret]
   private array $Records = [];


   /**
    * @throws RuntimeException When the segment is too small to hold a cache.
    */
   public function __construct (Shmop $Memory)
   {
      // * Data
      $this->Memory = $Memory;

      // * Metadata
      $this->Record = new Record;
      $this->size = min(shmop_size($Memory), self::CEILING);
      // ?
      if ($this->size < self::MINIMUM) {
         throw new RuntimeException("Shared-memory segment too small: {$this->size} bytes.");
      }
      // ! Per block: its 64 bytes, 1 of the map and, one bucket for each 4, 1 of the index
      $blocks = intdiv($this->size - self::HEADER - self::BLOCK - 4, self::BLOCK + 2);
      $this->blocks = $blocks;
      $this->buckets = intdiv($blocks, 4) + 1;
      $this->map = self::HEADER + ($this->buckets * 4);
      $this->heap = intdiv($this->map + $blocks + self::BLOCK - 1, self::BLOCK) * self::BLOCK;
   }

   /**
    * Read the header, and finish what an interrupted writer left.
    *
    * Its numbers are only taken when something needs them (`settle()`): a read,
    * or a counter that exists, needs the seed alone.
    *
    * @return bool False when the segment holds something that is not this
    *    format: it was not written to, and must not be.
    */
   public function open (): bool
   {
      $this->first = null;
      $header = shmop_read($this->Memory, 0, self::HEADER);
      // ?: Nobody wrote a record since the last time
      if ($header === $this->header) {
         return true;
      }

      $magic = substr($header, 0, 8);
      if ($magic !== self::MAGIC) {
         // ?
         if ($magic !== self::BLANK) {
            return false;
         }

         $this->format();

         return true;
      }

      $tail = substr($header, 24);
      if ($tail !== $this->tail) {
         $seed = substr($header, 32, 16);
         // ? Formatted by another process: every key moved
         if ($seed !== $this->seed) {
            $this->forget();
            $this->seed = $seed;
         }
         $this->tail = $tail;
      }
      $this->header = $header;
      $this->settled = false;

      // ? A writer was killed halfway
      if (str_starts_with($header, self::READY) === false) {
         [$new, $old] = self::parse($header, 8, 2);
         $this->settle();
         // ! Not known until it is closed: when a signal handler throws in the
         //   middle, the next `open()` of this process recovers too
         $this->header = '';
         $this->recover($new, $old);
      }

      // :
      return true;
   }

   /**
    * Empty the segment, in place: the processes attached to it stay with it.
    */
   public function format (): void
   {
      // ! The magic goes first and comes back last: a format cut in the middle
      //   leaves a blank segment, which the next open() formats again
      $this->put(0, self::BLANK);

      $offset = strlen(self::BLANK);
      while ($offset < $this->heap) {
         $length = min(1_048_576, $this->heap - $offset);
         $this->put($offset, str_repeat("\0", $length));
         $offset += $length;
      }

      $this->header = '';
      $this->settled = true;
      $this->tail = '';
      $this->seed = random_bytes(16);
      $this->forget();
      $this->available = $this->blocks;
      $this->hint = 0;
      $this->cursor = 0;
      $this->put(16, pack('V', $this->available));
      $this->put(32, $this->seed);
      $this->put(0, self::MAGIC);
   }

   /**
    * Find the record of a key, expired or not.
    *
    * @param bool $learn Whether to remember it: not one about to be removed.
    *
    * @return null|Record It describes the record under this lock only, and until
    *    the next one is read.
    */
   public function find (string $key, bool $learn = true): null|Record
   {
      $Known = $this->Records[$key] ?? null;
      if ($Known !== null) {
         $bucket = $Known->bucket;
         $check = $Known->check;
      }
      else {
         // ? Not the key of the last time
         if ($key !== $this->key) {
            $this->locate($key);
         }
         $bucket = $this->bucket;
         $check = $this->check;
      }

      $previous = 0;
      $link = shmop_read($this->Memory, self::HEADER + ($bucket * 4), 4);
      // ? Still where it was
      if ($Known !== null && $link === $Known->link) {
         $block = $Known->block;
      }
      // ?: Nothing is indexed there
      else if ($link === self::NONE) {
         $this->first = $Known === null ? 0 : null;

         return null;
      }
      else {
         /** @var array{1:int} $numbers */
         $numbers = unpack('V', $link);
         $block = $numbers[1];
      }
      $first = $block;
      // @@
      for ($step = 0; $block !== 0; $step++) {
         $Record = $step < self::CHAIN ? $this->load($block, $Known) : null;
         // ? Corrupt
         if ($Record === null) {
            $this->format();

            return null;
         }

         // ?:
         if ($Record === $Known) {
            $Record->previous = $previous;

            return $Record;
         }

         if ($Record->check === $check && $Record->key === strlen($key)) {
            $bytes = $this->read($Record, 0, $Record->key);
            // ? Corrupt
            if ($bytes === null) {
               $this->format();

               return null;
            }
            if ($bytes === $key) {
               $Record->bucket = $bucket;
               $Record->previous = $previous;
               $Record->link = $previous === 0 ? $link : '';
               if ($learn) {
                  $this->learn($key, $Record, $Known);
               }

               return $Record;
            }
         }

         $previous = $block;
         $block = $Record->next;
      }
      // ! Of the key located last: not of one known by its record
      $this->first = $Known === null ? $first : null;

      // :
      return null;
   }

   /**
    * Read the serialized value of a record.
    *
    * @return null|string Null when its bytes are corrupt: the segment was
    *    emptied, and the record is not one any more.
    */
   public function extract (Record $Record): null|string
   {
      $offset = $Record->key + $Record->tags;
      // ?: What `read()` would answer, on the path of every hit
      if (self::RECORD + $offset + $Record->value <= strlen($Record->head)) {
         return substr($Record->head, self::RECORD + $offset, $Record->value);
      }
      if ($Record->length <= $Record->span * self::BLOCK) {
         // ! No serialized value is empty, and 0 bytes are all up to the end here
         return $Record->value === 0 ? '' : shmop_read(
            $this->Memory,
            $this->heap + (($Record->block - 1) * self::BLOCK) + self::RECORD + $offset,
            $Record->value
         );
      }

      $bytes = $this->read($Record, $offset, $Record->value);
      // ? Corrupt
      if ($bytes === null) {
         $this->format();
      }

      // :
      return $bytes;
   }

   /**
    * Read the raw tag list of a record, as `write()` received it.
    */
   public function collect (Record $Record): string
   {
      return $Record->tags === 0
         ? ''
         : $this->read($Record, $Record->key, $Record->tags) ?? '';
   }

   /**
    * Write the record of a key, in place of the one it had.
    *
    * @param int $prefix How many of the key's first bytes are the cache prefix.
    * @param string $tags The tag list, as `join()` builds it.
    * @param int|string $value An integer, or the serialized bytes of any other value.
    * @param null|Record $Old What `find()` answered for this key, under this
    *    lock.
    *
    * @return bool False when it does not fit; nothing was changed then.
    */
   public function write (
      string $key,
      int $prefix,
      string $tags,
      int|string $value,
      int $expiry,
      null|Record $Old,
   ): bool
   {
      // !
      $integer = is_int($value);
      $text = $integer ? '' : $value;
      $length = self::RECORD + strlen($key) + strlen($tags) + strlen($text);

      $this->settled || $this->settle();
      $extents = $this->allocate($length);
      if ($extents === null) {
         // ? It may still fit where the old one is: only then the old one goes
         //   first, and a writer killed right there loses this key alone
         $extents = $Old === null ? null : $this->allocate($length, $this->measure($Old));
         if ($Old === null || $extents === null) {
            return false;
         }

         $this->remove($Old);
         $Old = null;
      }

      if ($Old === null) {
         // ? `find()` emptied the segment, or knew the key
         if ($key !== $this->key) {
            $this->locate($key);
            $this->first = null;
         }
         $bucket = $this->bucket;
         $next = $this->first ?? $this->follow($bucket, 0);
         $check = $this->check;
         $previous = 0;
      }
      else {
         $bucket = $Old->bucket;
         $next = $Old->next;
         $check = $Old->check;
         $previous = $Old->previous;
      }
      [$block, $span] = $extents[0];

      // @ The whole record, into blocks still free
      // ! Six words cost half of what ten numbers do
      $head = pack(
         'P6',
         $check | ($next << 32),
         $span | (($extents[1][0] ?? 0) << 32),
         $expiry,
         $integer ? $value : strlen($text),
         strlen($key) | (strlen($tags) << 32),
         $prefix | ($integer ? self::INTEGER << 32 : 0),
      );
      $size = $span * self::BLOCK;
      $end = $block + $span - 1;
      if (isSet($extents[1]) === false && strlen($text) > self::LARGE) {
         $bytes = "{$head}{$key}{$tags}";
         $this->put($this->point($block), $bytes);
         $this->put($this->point($block) + strlen($bytes), $text);
      }
      else if (isSet($extents[1]) === false) {
         $bytes = "{$head}{$key}{$tags}{$text}";
         $this->put($this->point($block), $bytes);
      }
      else {
         $bytes = "{$head}{$key}{$tags}{$text}";
         $this->put($this->point($block), substr($bytes, 0, $size));
         $taken = $size;
         for ($index = 1; isSet($extents[$index]); $index++) {
            [$start, $run] = $extents[$index];
            $room = ($run * self::BLOCK) - self::EXTENT;
            $this->put(
               $this->point($start),
               pack('VV', $run, $extents[$index + 1][0] ?? 0) . substr($bytes, $taken, $room)
            );
            $taken += $room;
            $end = $start + $run - 1;
         }
      }

      // @ Take the blocks, link the record over the old one, give the old ones back
      $this->begin($block, $Old === null ? 0 : $Old->block);
      $this->hint = $end % $this->blocks;
      $this->mark($extents, true);
      $link = $this->link($bucket, $previous, $block);
      if ($Old !== null) {
         $this->release($Old);

         // ! What it describes now, for the next search
         $Old->block = $block;
         $Old->link = $previous === 0 ? $link : '';
         // ! What `load()` would keep: only what is together in the memory
         $own = min($length, $size, self::HEAD);
         $Old->head = $own < strlen($bytes) ? substr($bytes, 0, $own) : $bytes;
         // ? Its key is in pieces now: it cannot be compared whole
         if (self::RECORD + $Old->key > $own) {
            unset($this->Records[$key]);
         }
         $Old->span = $span;
         $Old->length = $length;
         $Old->deadline = $expiry === 0 ? PHP_INT_MAX : $expiry;
         $Old->value = $integer ? $value : strlen($text);
         $Old->tags = strlen($tags);
         $Old->integer = $integer;
      }
      $this->commit();

      // :
      return true;
   }

   /**
    * Overwrite an integer value where it is.
    */
   public function advance (Record $Record, int $value): void
   {
      // ! One aligned 8-byte copy: a killed writer leaves the old or the new
      $bytes = pack('P', $value);
      $this->put($this->point($Record->block) + 24, $bytes);
      $Record->head = substr_replace($Record->head, $bytes, 24, 8);
      $Record->value = $value;
   }

   /**
    * Overwrite the expiry of a record where it is.
    */
   public function renew (Record $Record, int $expiry): void
   {
      $bytes = pack('P', $expiry);
      $this->put($this->point($Record->block) + 16, $bytes);
      $Record->head = substr_replace($Record->head, $bytes, 16, 8);
      $Record->deadline = $expiry === 0 ? PHP_INT_MAX : $expiry;
   }

   /**
    * Unlink a record and give its blocks back.
    */
   public function remove (Record $Record): void
   {
      $this->settled || $this->settle();
      $this->unlink($Record);
      $this->commit();
   }

   /**
    * Remove the matching records of the next buckets, from one on.
    *
    * It goes over as many as hold `BATCH` records, `STRETCH` at most, and
    * leaves in `$visited` how many that was.
    *
    * With no tag, a record matches when it expired. With one, when a cache of no
    * prefix wrote it with that tag: under a prefix `sift()` costs far less.
    *
    * No block has two owners, so the records of any range take no more blocks
    * than the heap has. Bytes that say otherwise (buckets that share a chain,
    * records that share extents) empty the segment, before they can hold the
    * lock for more work than a sound segment asks for.
    *
    * @return int How many records were removed.
    */
   public function sweep (
      int $bucket,
      int $now,
      null|string $tag = null,
   ): int
   {
      $count = min(self::STRETCH, $this->buckets - $bucket);
      // ?
      if ($count < 1) {
         $this->visited = 0;
         $this->kept = 0;

         return 0;
      }

      // !
      $removed = 0;
      $kept = 0;
      $records = 0;
      $taken = 0;
      $links = shmop_read($this->Memory, self::HEADER + ($bucket * 4), $count * 4);

      // @@
      for (
         $index = self::skip($links, 0);
         $index < $count && $records < self::BATCH;
         $index = self::skip($links, $index + 1)
      ) {
         $previous = 0;
         $block = self::parse($links, $index * 4, 1)[0];
         for ($step = 0; $block !== 0; $step++) {
            $Record = $step < self::CHAIN ? $this->load($block) : null;
            $blocks = $Record === null ? 0 : self::count($Record->length);
            $taken += $blocks;
            // ? Corrupt
            if ($Record === null || $taken > $this->blocks) {
               $this->format();
               $this->visited = $this->buckets - $bucket;
               $this->kept = 0;

               return $removed;
            }
            $records++;

            $match = $tag === null
               ? $Record->deadline <= $now
               : $Record->tags > 0
                  // ? Most are told by the bytes in hand
                  && (
                     strlen($Record->head) < self::RECORD + $Record->key + $Record->tags
                     || strpos($Record->head, $tag, self::RECORD) !== false
                  )
                  && $Record->prefix === 0
                  && self::search($this->collect($Record), $tag);
            $next = $Record->next;
            if ($match) {
               $Record->bucket = $bucket + $index;
               $Record->previous = $previous;
               $this->remove($Record);
               $removed++;
            }
            else {
               $previous = $block;
               $kept += $blocks;
            }

            $block = $next;
         }
      }
      $this->visited = min($index, $count);
      $this->kept = $kept;

      // :
      return $removed;
   }

   /**
    * Remove the records under a prefix out of the next blocks, from one on.
    *
    * It looks for the text of the prefix where the key of a record starts: the
    * records of other caches are not visited. Only the first block of a record
    * can hold one, and the map tells which those are: a value may hold any bytes,
    * and what reads like a record there is never followed. Then the index has to
    * lead to it.
    *
    * It goes over as many blocks as hold `BATCH` places with that text, `SPREAD`
    * at most, and leaves in `$visited` how many that was.
    *
    * @param int $first The blocks gone over already.
    * @param string $prefix Not empty: a key of any cache starts with it.
    * @param null|string $tag Only what a cache of exactly that prefix wrote with
    *    that tag.
    *
    * @return int How many records were removed.
    */
   public function sift (int $first, string $prefix, null|string $tag = null): int
   {
      // !
      $this->settle();
      $count = min(self::SPREAD, $this->blocks - $first);
      $this->visited = max(0, $count);
      // ?
      if ($count < 1) {
         return 0;
      }
      $map = shmop_read($this->Memory, $this->map + $first, $count);
      // ! As much of it as the first block of a record always holds
      $text = substr($prefix, 0, self::BLOCK - self::RECORD);
      $size = pack('V', strlen($prefix));
      $entry = $tag === null ? '' : pack('V', strlen($tag)) . $tag;
      $removed = 0;
      $work = 0;
      $index = strpos($map, "\1");

      // @@
      while ($index !== false) {
         // ? Enough under one lock
         if ($work >= self::BATCH) {
            $this->visited = $index;
            break;
         }
         $work += self::WEIGHT;

         $used = substr($map, $index, self::CHUNK);
         $length = (int) strrpos($used, "\1") + 1;
         $bytes = shmop_read($this->Memory, $this->point($first + $index + 1), $length * self::BLOCK);
         $position = strpos($bytes, $text, self::RECORD);
         while ($position !== false) {
            $work++;
            $place = intdiv($position, self::BLOCK);
            // ? Where a key starts, in the first block of a record
            $key = $position % self::BLOCK === self::RECORD && $used[$place] === "\1";
            if (
               $key
               && (
                  $tag === null
                  || (
                     // ? Written by a cache of exactly this prefix
                     substr_compare($bytes, $size, $position - 8, 4) === 0
                     && self::suspect($bytes, $position, $entry)
                  )
               )
            ) {
               $steps = $this->pick($first + $index + $place + 1, $prefix, $tag);
               // ? The segment was emptied
               if ($steps === null) {
                  return $removed;
               }
               // ! Below zero when it was one, and is gone
               $removed += $steps < 0 ? 1 : 0;
               $work += $steps < 0 ? -$steps : $steps;
            }

            // ? As above: go on at the first block whose key was not seen
            if ($work >= self::BATCH + self::WEIGHT) {
               $this->visited = $index + $place + ($position % self::BLOCK < self::RECORD ? 0 : 1);
               break 2;
            }

            $position = strpos($bytes, $text, $position + 1);
         }

         $index = $index + $length < $count ? strpos($map, "\1", $index + $length) : false;
      }
      if ($removed > 0) {
         $this->commit();
      }

      // :
      return $removed;
   }

   /**
    * Remove the expired records of the next buckets.
    *
    * It starts where the last one stopped, in whatever process that was.
    *
    * @return int How many buckets it went over.
    */
   public function resume (int $now): int
   {
      $this->settle();
      $bucket = $this->cursor;
      $this->sweep($bucket, $now);

      $next = $bucket + $this->visited;
      $this->header = '';
      $this->tail = '';
      $this->cursor = $next < $this->buckets ? $next : 0;
      $this->put(24, pack('V', $this->cursor));

      // :
      return $this->visited;
   }

   /**
    * Count the free blocks again, from the map.
    *
    * The count in the header saves reading the map on every write. Any process
    * that can write the segment can also spoil it, and a count too low refuses
    * writes that fit.
    */
   public function recount (): void
   {
      $this->settle();
      // ! The used ones: they are what a search stops at, and most are free
      $map = shmop_read($this->Memory, $this->map, $this->blocks);
      $this->available = $this->blocks - substr_count($map, "\1") - substr_count($map, "\2");
      $this->header = '';
      $this->put(16, pack('V', $this->available));
   }

   /**
    * Prove that a small record can be written, without writing one.
    */
   public function probe (): bool
   {
      $this->settle();
      $extents = $this->allocate(self::BLOCK * 2);
      // ?
      if ($extents === null) {
         return false;
      }

      $bytes = random_bytes(16);
      $offset = $this->point($extents[0][0]);
      $this->put($offset, $bytes);

      // :
      return shmop_read($this->Memory, $offset, 16) === $bytes;
   }

   /**
    * Mark the segment for removal from the host.
    *
    * The processes attached to it keep it until they leave. In this format they
    * find it retired under their next lock, and attach the one that follows;
    * one of another format is never written to.
    */
   public function destroy (): void
   {
      $magic = shmop_read($this->Memory, 0, 8);
      // ?
      if ($magic === self::MAGIC || $magic === self::BLANK) {
         $this->put(0, self::RETIRED);
      }

      // ! Already removed is what was asked
      @shmop_delete($this->Memory);
   }

   /**
    * Build the tag list a record carries.
    *
    * @param array<int,string> $tags
    */
   public static function join (array $tags): string
   {
      $list = '';
      foreach ($tags as $tag) {
         $list .= pack('V', strlen($tag)) . $tag;
      }

      // :
      return $list;
   }

   // ---

   /**
    * Whether a tag list, trusted or not, holds a tag.
    */
   private static function search (string $list, string $tag): bool
   {
      $entry = pack('V', strlen($tag)) . $tag;
      // ?: The only one, or nowhere in the list
      if ($list === $entry) {
         return true;
      }
      if (strpos($list, $entry) === false) {
         return false;
      }

      // !
      $size = strlen($list);
      $offset = 0;
      // @@ Each turn moves at least 4 bytes
      while ($size - $offset >= 4) {
         $length = self::parse($list, $offset, 1)[0];
         $offset += 4;
         if ($length === strlen($tag) && substr($list, $offset, $length) === $tag) {
            return true;
         }
         $offset += $length;
      }

      // :
      return false;
   }

   /**
    * Whether a record may have a tag, by the bytes in hand: false only when its
    * tag list is whole among them, and does not hold it.
    *
    * @param int $position Where the key of the record starts.
    * @param string $entry The tag, as `join()` writes it.
    */
   private static function suspect (string $bytes, int $position, string $entry): bool
   {
      // ! From the blocks of the record to the lengths of its key and tags
      /** @var array{1:int,2:int,3:int,4:int} $words */
      $words = unpack('P4', $bytes, $position - 40);
      $key = $words[4] & 0xffffffff;
      $tags = ($words[4] >> 32) & 0xffffffff;

      // :
      return ($words[1] & 0xffffffff) * self::BLOCK < self::RECORD + $key + $tags
         || $position + $key + $tags > strlen($bytes)
         || strpos(substr($bytes, $position + $key, $tags), $entry) !== false;
   }

   /**
    * Take out the record that starts at a block, if there is one, under a prefix.
    * The journal stays open then.
    *
    * @return null|int What it took to tell: the links that were followed, and the
    *    KiB of key and tags that were read. Below zero when it is gone; null when
    *    the links are corrupt: the segment was emptied.
    */
   private function pick (int $block, string $prefix, null|string $tag): null|int
   {
      $Record = $this->load($block);
      // ? Bytes of something else
      if ($Record === null) {
         return 0;
      }
      $read = intdiv($Record->key + $Record->tags, 1024);
      // ? Without the tag
      if ($tag !== null && self::search($this->collect($Record), $tag) === false) {
         return $read;
      }
      $key = $this->read($Record, 0, $Record->key);
      if ($key === null || str_starts_with($key, $prefix) === false) {
         return $read;
      }

      $this->locate($key);
      $previous = 0;
      $link = $this->follow($this->bucket, 0);
      // @@ Whether the index leads to it
      for ($steps = 1; $link !== $block; $steps++) {
         // ?: Bytes left by a record that is gone, or inside a value
         if ($link === 0) {
            return $steps + $read;
         }
         // ? Corrupt
         if ($link > $this->blocks || $steps > self::CHAIN) {
            $this->format();

            return null;
         }
         $previous = $link;
         $link = $this->follow($this->bucket, $link);
      }

      $Record->bucket = $this->bucket;
      $Record->previous = $previous;
      $this->unlink($Record);

      // :
      return -$steps - $read;
   }

   /**
    * Find the first bucket that is not empty, from one on.
    *
    * @param string $links The bytes of the buckets, 4 for each.
    */
   private static function skip (string $links, int $index): int
   {
      $offset = $index * 4;
      // ?: Not far away, as when the segment is in use
      $zeros = strspn($links, "\0", $offset, 64);
      if ($zeros < 64) {
         return intdiv($offset + $zeros, 4);
      }

      $size = strlen($links);
      static $empty = str_repeat("\0", 16_384);

      // @@ Over the empty ones in large steps, then in smaller ones
      foreach ([16_384, 1_024, 64] as $step) {
         while ($offset < $size && substr_compare($links, $empty, $offset, $step) === 0) {
            $offset += $step;
         }
      }

      // :
      return intdiv($offset + strspn($links, "\0", $offset), 4);
   }

   /** How many blocks a number of bytes takes, in one run. */
   private static function count (int $bytes): int
   {
      return intdiv($bytes + self::BLOCK - 1, self::BLOCK);
   }

   /**
    * Read unsigned 32-bit numbers out of bytes already in hand.
    *
    * @return array<int,int>
    */
   private static function parse (string $bytes, int $offset, int $count): array
   {
      /** @var array<int,int> $numbers */
      $numbers = unpack("V{$count}", $bytes, $offset);

      return array_values($numbers);
   }

   /**
    * Take the numbers of the header the last `open()` read, each one bounded.
    */
   private function settle (): void
   {
      // ?: Already taken
      if ($this->settled) {
         return;
      }

      /** @var array{1:int,2:int,3:int} $numbers */
      $numbers = unpack('V3', $this->header, 16);
      $this->available = min($numbers[1], $this->blocks);
      $this->hint = $numbers[2] < $this->blocks ? $numbers[2] : 0;
      $this->cursor = $numbers[3] % $this->buckets;
      $this->settled = true;
   }

   /**
    * Work out where a key is indexed: its bucket, and the 4 bytes its record
    * repeats.
    *
    * The seed is random per segment, so a client that picks its own keys cannot
    * pick keys of one bucket.
    */
   private function locate (string $key): void
   {
      /** @var array{1:int} $numbers */
      $numbers = unpack('P', hash('sha256', "{$this->seed}{$key}", true));
      $this->key = $key;
      $this->bucket = ($numbers[1] & 0xffffffff) % $this->buckets;
      $this->check = ($numbers[1] >> 32) & 0xffffffff;
   }

   /**
    * Remember a record by its key, once it was found.
    *
    * @param null|Record $Known What was remembered of it: not its bytes any more.
    */
   private function learn (string $key, Record $Record, null|Record $Known): void
   {
      // ? The whole key must be among the bytes that are compared: it is long, or
      //   the record starts with few blocks
      if (self::RECORD + $Record->key > strlen($Record->head)) {
         unset($this->Records[$key]);

         return;
      }
      // ? Full
      if ($Known === null && count($this->Records) >= self::KNOWN) {
         $this->Records = [];
      }

      $this->Records[$key] = $Record;
      $this->Record = $Known ?? new Record;
   }

   /** Forget what was located and remembered: the keys moved. */
   private function forget (): void
   {
      $this->key = null;
      $this->first = null;
      $this->Records = [];
   }

   /** Offset of the first byte of a block. */
   private function point (int $block): int
   {
      return $this->heap + (($block - 1) * self::BLOCK);
   }

   /**
    * Write bytes, all of them: `shmop_write()` cuts what does not fit and
    * answers how much it wrote, without a word.
    */
   private function put (int $offset, string $bytes): void
   {
      $length = strlen($bytes);
      if (
         $offset < 0
         || $length > $this->size - $offset
         || shmop_write($this->Memory, $bytes, $offset) !== $length
      ) {
         throw new RuntimeException("Failed to write {$length} shared-memory bytes at {$offset}.");
      }
   }

   /** Read the link a bucket, or a record of its chain, holds. */
   private function follow (int $bucket, int $previous): int
   {
      $offset = $previous === 0
         ? self::HEADER + ($bucket * 4)
         : $this->point($previous) + 4;

      /** @var array{1:int} $numbers */
      $numbers = unpack('V', shmop_read($this->Memory, $offset, 4));

      return $numbers[1];
   }

   /**
    * Write the link a bucket, or a record of its chain, holds.
    *
    * @return string Its bytes.
    */
   private function link (int $bucket, int $previous, int $block): string
   {
      $link = pack('V', $block);
      $this->first = null;
      $this->put(
         $previous === 0
            ? self::HEADER + ($bucket * 4)
            : $this->point($previous) + 4,
         $link
      );

      // :
      return $link;
   }

   /**
    * Load and check the header of a record; null when it is corrupt.
    *
    * @param null|Record $Known One already checked, answered itself when this
    *    block still holds the same bytes.
    */
   private function load (int $block, null|Record $Known = null): null|Record
   {
      // ?
      if ($block < 1 || $block > $this->blocks) {
         return null;
      }

      // !
      $left = $this->blocks - $block + 1;
      $head = shmop_read(
         $this->Memory,
         $this->heap + (($block - 1) * self::BLOCK),
         min(self::HEAD, $left * self::BLOCK)
      );
      // ?: Every byte that was checked
      if ($Known !== null && $Known->block === $block && str_starts_with($head, $Known->head)) {
         return $Known;
      }

      // ! Six 8-byte words: about half of what ten named numbers cost, on the
      //   path of every hit
      /** @var array{1:int,2:int,3:int,4:int,5:int,6:int} $words */
      $words = unpack('P6', $head);
      $next = ($words[1] >> 32) & 0xffffffff;
      $span = $words[2] & 0xffffffff;
      $key = $words[5] & 0xffffffff;
      $tags = ($words[5] >> 32) & 0xffffffff;
      $flags = ($words[6] >> 32) & 0xffffffff;
      $value = $flags === self::INTEGER ? 0 : $words[4];
      // ! The two of the key are below 2^32, so with a value below 0 refused
      //   apart, a sum past the integer range is a float, and larger still
      $length = self::RECORD + $key + $tags + $value;

      // ? In more blocks than its bytes take, longer than the heap, …
      if (
         $flags > self::INTEGER
         || $span < 1
         || $span > $left
         || $next > $this->blocks
         || $value < 0
         || $length > $this->blocks * self::BLOCK
         || ($span - 1) * self::BLOCK >= $length
         || ($words[6] & 0xffffffff) > $key
      ) {
         return null;
      }

      $Record = $this->Record;
      $Record->block = $block;
      // ! Not what follows it: that belongs to its neighbors
      $own = min($length, $span * self::BLOCK);
      $Record->head = $own < strlen($head) ? substr($head, 0, $own) : $head;
      $Record->length = $length;
      $Record->check = $words[1] & 0xffffffff;
      $Record->next = $next;
      $Record->span = $span;
      $Record->deadline = $words[3] === 0 ? PHP_INT_MAX : $words[3];
      $Record->value = $words[4];
      $Record->key = $key;
      $Record->tags = $tags;
      $Record->integer = $flags === self::INTEGER;

      // :
      return $Record;
   }

   /**
    * Read part of a record's payload; null when its extents are corrupt.
    */
   private function read (Record $Record, int $offset, int $length): null|string
   {
      // ?: All of it came with the header
      $end = self::RECORD + $offset + $length;
      if ($end <= strlen($Record->head)) {
         return substr($Record->head, self::RECORD + $offset, $length);
      }

      // !
      // ?: All of it is in the blocks it starts with
      $first = $Record->span * self::BLOCK;
      if ($end <= $first) {
         return shmop_read($this->Memory, $this->point($Record->block) + self::RECORD + $offset, $length);
      }

      $bytes = shmop_read($this->Memory, $this->point($Record->block), $first);
      $left = $end - $first;
      $rest = $Record->length - $first;
      $block = $Record->more;

      // @@
      for ($step = 1; $left > 0; $step++) {
         $extent = $step < self::EXTENTS ? $this->visit($block, $rest) : null;
         if ($extent === null) {
            return null;
         }
         $room = ($extent[0] * self::BLOCK) - self::EXTENT;
         $chunk = min($left, $room);
         $bytes .= shmop_read($this->Memory, $this->point($block) + self::EXTENT, $chunk);
         $left -= $chunk;
         $rest -= $room;
         $block = $extent[1];
      }

      // :
      return substr($bytes, self::RECORD + $offset, $length);
   }

   /**
    * Read the header of a later extent; null when it is corrupt.
    *
    * @param int $left Bytes of the record from this extent on.
    *
    * @return null|array{0:int,1:int} Its blocks, and the extent after it.
    */
   private function visit (int $block, int $left): null|array
   {
      // ?
      if ($block < 1 || $block > $this->blocks) {
         return null;
      }

      [$span, $more] = self::parse(
         shmop_read($this->Memory, $this->point($block), self::EXTENT),
         0,
         2
      );

      // :
      return $span < 1
         || $span > $this->blocks - $block + 1
         || $span > self::count($left + self::EXTENT)
         ? null
         : [$span, $more];
   }

   /**
    * List the extents of a record, as far as they can be followed.
    *
    * @return array<int,array{0:int,1:int}> Each one's first block and blocks.
    */
   private function measure (Record $Record): array
   {
      $extents = [[$Record->block, $Record->span]];
      $left = $Record->length - ($Record->span * self::BLOCK);
      // ?: In one run, as almost all are
      if ($left <= 0) {
         return $extents;
      }

      $block = $Record->more;

      // @@
      for ($step = 1; $left > 0 && $step < self::EXTENTS; $step++) {
         $extent = $this->visit($block, $left);
         if ($extent === null) {
            break;
         }
         $extents[] = [$block, $extent[0]];
         $left -= ($extent[0] * self::BLOCK) - self::EXTENT;
         $block = $extent[1];
      }

      // :
      return $extents;
   }

   /**
    * Choose free blocks for a record; nothing is taken yet.
    *
    * @param int $length Bytes of the record, its header included.
    * @param array<int,array{0:int,1:int}> $reused Extents to count as free.
    *
    * @return null|array<int,array{0:int,1:int}> Null when it does not fit.
    */
   private function allocate (int $length, array $reused = []): null|array
   {
      $count = intdiv($length + self::BLOCK - 1, self::BLOCK);
      // ? Full, by the count
      if ($count > ($reused === [] ? $this->available : $this->blocks)) {
         return null;
      }

      $run = str_repeat("\0", $count);
      if ($reused === []) {
         // ?: A run right after the last one taken
         $window = shmop_read(
            $this->Memory,
            $this->map + $this->hint,
            min(self::WINDOW + $count, $this->blocks - $this->hint)
         );
         // ! Most are right there, and to search a long run costs its length
         $position = str_starts_with($window, $run) ? 0 : strpos($window, $run);
         if ($position !== false) {
            return [[$this->hint + $position + 1, $count]];
         }
      }

      $map = shmop_read($this->Memory, $this->map, $this->blocks);
      foreach ($reused as [$block, $span]) {
         for ($index = $block - 1; $index < $block - 1 + $span; $index++) {
            $map[$index] = "\0";
         }
      }

      // ?: One run anywhere
      $position = strpos($map, $run);
      if ($position !== false) {
         return [[$position + 1, $count]];
      }

      // @@ As many runs as it takes, in order
      $extents = [];
      $offset = 0;
      $left = $length;
      while ($left > 0 && count($extents) < self::EXTENTS) {
         $position = strpos($map, "\0", $offset);
         if ($position === false) {
            return null;
         }
         $overhead = $extents === [] ? 0 : self::EXTENT;
         $span = strspn($map, "\0", $position, self::count($left + $overhead));
         $extents[] = [$position + 1, $span];
         $left -= ($span * self::BLOCK) - $overhead;
         $offset = $position + $span;
      }

      // :
      return $left > 0 ? null : $extents;
   }

   /**
    * Write in the map that the blocks of a record are used, or free.
    *
    * @param array<int,array{0:int,1:int}> $extents
    */
   private function mark (array $extents, bool $used): void
   {
      $mark = $used ? "\1" : "\0";
      $rest = $used ? "\2" : "\0";
      foreach ($extents as [$block, $span]) {
         $this->put($this->map + $block - 1, $span === 1 ? $mark : $mark . str_repeat($rest, $span - 1));
         $this->available += $used ? -$span : $span;
         // ! A record starts once: in its first extent
         $mark = $rest;
      }
   }

   /**
    * Write in the map that the blocks of a record are free.
    */
   private function release (Record $Record): void
   {
      $span = $Record->span;
      // ? In pieces
      if ($span * self::BLOCK < $Record->length) {
         $this->mark($this->measure($Record), false);

         return;
      }

      $this->put($this->map + $Record->block - 1, str_repeat("\0", $span));
      $this->available += $span;
   }

   /**
    * Name in the journal the records whose blocks are about to change hands.
    *
    * One aligned 8-byte copy: it is open, with both names, or it is not.
    */
   private function begin (int $new, int $old): void
   {
      $this->header = '';
      $this->put(8, pack('P', $new | ($old << 32)));
   }

   /**
    * Close the journal, and store the free count and the hint.
    *
    * They only guide the next writer, who proves every block free by the map:
    * a copy cut between the two halves costs at most a recount.
    */
   private function commit (): void
   {
      $this->available = max(0, min($this->available, $this->blocks));
      $free = pack('P', $this->available | ($this->hint << 32));
      $closed = self::CLOSED;
      $this->put(8, "{$closed}{$free}");
      // ! As it is now: the next `open()` has nothing to take from it. With no
      //   tail it is not known whole, and matches nothing
      $ready = self::READY;
      $this->header = "{$ready}{$free}{$this->tail}";
   }

   /**
    * Take a record out of its chain and give its blocks back, with the journal
    * left open: `commit()` closes it, after one record or after many. The name of
    * the one before is not needed any more when the next one is written over it.
    */
   private function unlink (Record $Record): void
   {
      $this->begin(0, $Record->block);
      $this->link($Record->bucket, $Record->previous, $Record->next);
      $this->release($Record);
   }

   /**
    * Settle the blocks an interrupted writer was moving.
    */
   private function recover (int $new, int $old): void
   {
      $this->settle();

      // @@ A linked record owns its blocks; one that is not, does not
      foreach ([$old, $new] as $block) {
         if ($block === 0) {
            continue;
         }

         // ! Both were whole before the journal opened: its key says where it is
         $Record = $this->load($block);
         $key = $Record === null ? null : $this->read($Record, 0, $Record->key);
         // ? Corrupt
         if ($Record === null || $key === null) {
            $this->format();

            return;
         }
         $extents = $this->measure($Record);

         $this->locate($key);
         $linked = false;
         $link = $this->follow($this->bucket, 0);
         for ($step = 0; $link !== 0; $step++) {
            $linked = $linked || $link === $block;
            $Record = $step < self::CHAIN ? $this->load($link) : null;
            if ($Record === null) {
               $this->format();

               return;
            }
            $link = $Record->next;
         }

         $this->mark($extents, $linked);
      }

      $this->recount();
      $this->commit();
   }
}
