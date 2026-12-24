<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache\Drivers;


use const FILE_IGNORE_NEW_LINES;
use const FILE_SKIP_EMPTY_LINES;
use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function crc32;
use function extension_loaded;
use function file;
use function function_exists;
use function getmypid;
use function is_array;
use function is_bool;
use function is_int;
use function is_readable;
use function is_string;
use function octdec;
use function posix_geteuid;
use function preg_split;
use function sem_acquire;
use function sem_get;
use function sem_release;
use function sem_remove;
use function serialize;
use function shmop_delete;
use function shmop_open;
use function shmop_size;
use function str_starts_with;
use function strcmp;
use function strlen;
use function strpos;
use function trim;
use Closure;
use RuntimeException;
use SysvSemaphore;
use Throwable;

use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Resources\Cache\Atomic;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Record;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;


/**
 * Shared-memory cache driver (per-host, cross-worker).
 *
 * Backed by a System V shared-memory segment read and written as raw bytes
 * (ext-shmop), guarded by a System V semaphore (ext-sysvsem): every forked
 * worker on the host sees the same data, so this is the canonical shared
 * backend for the multi-worker rate limiter. `increment()` is atomic under the
 * semaphore. The segment is fixed-size, so Redis remains the choice for
 * unbounded caches.
 *
 * `Segment` owns the format: a hash index over blocks of memory, where the full
 * key identifies a record, so two keys never share one. This class owns what
 * the cache means — the lock, the clock, expiry, the values.
 *
 * **The bytes are not trusted.** Another process of the same user can write the
 * segment. Its bytes are bounds-checked and handed to `decode()`, so nothing is
 * rebuilt from them that `Config::$classes` does not name — an enum included —
 * and a corrupt structure empties the segment. What such a process can still do
 * is to change or remove the values themselves: keep `permissions` at `0600`.
 *
 * **The lock is held for bounded work.** `purge()`, `invalidate()`, `clear()`
 * under a prefix and the automatic reclaim of `increment()` visit the whole
 * segment, but a few hundred records per lock: another worker waits for those.
 * No value is decoded under it either: that can run application code, which may
 * use this very cache.
 */
class Shared extends Driver implements Atomic
{
   use Redactable;


   /** An enum obeys `Config::$classes` in this format, loaded or not. */
   protected const bool ENUMS = false;
   /** Internal RuntimeException code identifying fixed-segment capacity. */
   private const int CAPACITY_ERROR = 1;
   /** Times the pair is attached again when another process removes it meanwhile. */
   private const int ATTEMPTS = 16;
   /** Longest value whose bytes are kept to spare decoding them again. */
   private const int PROOF = 4096;

   // * Metadata
   /** @var array<int,int> Last complete reclaim tick per segment in this worker. */
   private static array $reclaimed = [];
   /**
    * The semaphore of each key, one for the whole process.
    *
    * PHP counts who uses a semaphore, 32,767 at most over all processes. With no
    * auto release only the end of the process lowers that count, and past its end
    * `sem_get()` waits for ever: so a cache never takes a handle of its own.
    *
    * @var array<int,SysvSemaphore>
    */
   private static array $Semaphores = [];
   /** Process that took them: a fork inherits them, uncounted. */
   private static int $owner = 0;
   private Segment $Segment;
   private SysvSemaphore $Semaphore;
   /** The SysV key, as the 32 signed bits the kernel keeps. */
   private int $segment;
   /** Process that attached: a fork inherits the handles, and must not use them. */
   private int $PID = 0;
   /** The bytes this object decoded last with success, when they are few. */
   #[Secret]
   private null|string $proven = null;


   public function fetch (string $key): mixed
   {
      $this->lock();
      try {
         $Record = $this->Segment->find($key);
         // ? Missing, or expired (lazy — purge() reclaims space)
         if ($Record === null || $Record->deadline <= $this->Config->Clock->time) {
            return null;
         }
         // ?:
         if ($Record->integer) {
            return $Record->value;
         }

         $bytes = $this->Segment->extract($Record);
      }
      finally {
         sem_release($this->Semaphore);
      }

      // ? Corrupt
      if ($bytes === null) {
         return null;
      }

      // @ With the lock released: it can run application code
      // ! `restore()`, without its call: this is the path of every hit
      $value = $this->decode($bytes);
      if ($value === false && $bytes !== 'b:0;') {
         return null;
      }
      $this->proven = strlen($bytes) <= self::PROOF ? $bytes : null;

      // :
      return $value;
   }

   /**
    * @param array<int,string> $tags
    */
   public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      return $this->persist($key, $value, $TTL, $tags);
   }

   /** @param array<int,string> $tags */
   public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      return $this->persist($key, $value, $TTL, $tags, true);
   }

   /** @param array<int,string> $tags */
   public function swap (
      string $key,
      mixed $expected,
      mixed $value,
      int $TTL = 0,
      array $tags = [],
   ): bool
   {
      // ! Outside the lock: it can run application code, and throw
      $bytes = is_int($value) ? $value : serialize($value);

      return $this->alter($key, $expected, $bytes, $TTL, $tags === [] ? '' : Segment::join($tags));
   }

   /**
    * @param array<int,string> $tags
    * @param bool $create Whether a live record refuses the write.
    */
   private function persist (string $key, mixed $value, int $TTL, array $tags, bool $create = false): bool
   {
      // ! Outside the lock: it can run application code, and throw
      $bytes = is_int($value) ? $value : serialize($value);
      $list = $tags === [] ? '' : Segment::join($tags);

      $this->lock();
      try {
         $now = $this->Config->Clock->time;
         $expiry = $TTL > 0 ? $now + $TTL : 0;
         $Record = $this->Segment->find($key);
         // ?
         if ($create && $Record !== null && $Record->deadline > $now) {
            return false;
         }

         if ($this->Segment->write($key, $this->measure($key), $list, $bytes, $expiry, $Record) === false) {
            throw $this->exhaust($key);
         }
      }
      finally {
         sem_release($this->Semaphore);
      }

      return true;
   }

   public function evict (string $key, mixed $expected): bool
   {
      return $this->alter($key, $expected, null);
   }

   public function renew (string $key, int $TTL = 0): bool
   {
      $judged = null;

      // @@ As in `alter()`: judged with the lock released, changed under it
      while (true) {
         $this->lock();
         try {
            $now = $this->Config->Clock->time;
            $Record = $this->Segment->find($key);
            // ? Missing or expired
            if ($Record === null || $Record->deadline <= $now) {
               return false;
            }

            $bytes = $Record->integer ? null : $this->Segment->extract($Record);
            // ?:
            if (
               $Record->integer
               || (
                  $bytes !== null
                  // ! `strcmp()`: on a large value it costs a small part of `===`
                  && ($judged === null ? $this->recall($bytes) : strcmp($bytes, $judged) === 0)
               )
            ) {
               $this->Segment->renew($Record, $TTL > 0 ? $now + $TTL : 0);

               return true;
            }
         }
         finally {
            sem_release($this->Semaphore);
         }

         // ? Corrupt, or a value this cache cannot decode: a miss here too
         if ($bytes === null || $this->prove($bytes) === false) {
            return false;
         }

         $judged = $bytes;
      }
   }

   public function delete (string $key): bool
   {
      $this->lock();
      try {
         $Record = $this->Segment->find($key, false);
         if ($Record !== null) {
            $this->Segment->remove($Record);
         }
      }
      finally {
         sem_release($this->Semaphore);
      }

      return true;
   }

   /**
    * Remove every key under this cache's prefix.
    *
    * A cache with an empty prefix empties the whole segment. Under a prefix the
    * segment is visited in batches: a key another worker stores meanwhile may
    * stay, as one stored right after would.
    */
   public function clear (): bool
   {
      $prefix = $this->Config->prefix;
      // ?: The whole store
      if ($prefix === '') {
         $this->lock();
         try {
            $this->Segment->format();
         }
         finally {
            sem_release($this->Semaphore);
         }

         return true;
      }

      $this->sweep($prefix);

      return true;
   }

   public function check (string $key): bool
   {
      $this->lock();
      try {
         $Record = $this->Segment->find($key);
         if ($Record === null || $Record->deadline <= $this->Config->Clock->time) {
            return false;
         }
         // ?:
         if ($Record->integer) {
            return true;
         }

         $bytes = $this->Segment->extract($Record);
      }
      finally {
         sem_release($this->Semaphore);
      }

      // : A value this cache cannot decode is a miss here too
      return $bytes !== null && $this->prove($bytes);
   }

   /**
    * Atomically increase an integer counter (see `Driver::increment()`).
    *
    * When the segment is full, the expired records of all caches in it are
    * removed until the counter fits. A result past the integer range stays at
    * its end instead of wrapping.
    *
    * @throws RuntimeException When the segment is full of live records.
    */
   public function increment (string $key, int $by = 1, int $TTL = 0): int
   {
      $value = $this->advance($key, $by, $TTL);
      if ($value !== null) {
         return $value;
      }

      // ! Reclaim only after proven capacity pressure. Each attempt reads the
      //   counter and the clock again, so shared state another worker changed
      //   meanwhile is never overwritten, and a short window cannot get an
      //   expiry already elapsed.
      $value = $this->reclaim(
         fn (bool $resume): null|int => $this->advance($key, $by, $TTL, $resume)
      );

      // :
      return $value ?? throw $this->exhaust($key);
   }

   public function remain (string $key): int
   {
      $this->lock();
      try {
         $now = $this->Config->Clock->time;
         $Record = $this->Segment->find($key);
         // ? Missing or expired
         if ($Record === null || $Record->deadline <= $now) {
            return -2;
         }

         $deadline = $Record->deadline;
         $integer = $Record->integer;
         $bytes = $integer ? '' : $this->Segment->extract($Record);
      }
      finally {
         sem_release($this->Semaphore);
      }

      // ? A value this cache cannot decode is a miss here too
      if ($integer === false && ($bytes === null || $this->prove($bytes) === false)) {
         return -2;
      }

      // : -1 when it never expires
      return $deadline === PHP_INT_MAX ? -1 : $deadline - $now;
   }

   /**
    * Remove every key a cache of this same prefix stored under a tag.
    *
    * The segment is visited in batches, as by `clear()`.
    */
   public function invalidate (string $tag): bool
   {
      $this->sweep($this->Config->prefix, $tag);

      return true;
   }

   /**
    * Remove the expired records of every cache in the segment.
    */
   public function purge (): int
   {
      $now = $this->Config->Clock->time;
      [$count, $kept] = $this->sweep();
      // ? What is left takes just the blocks that are not free: the count in the
      //   header is right. Else it is spoiled, or somebody wrote meanwhile
      if ($kept !== $this->Segment->blocks - $this->Segment->free) {
         $this->recount();
      }
      self::$reclaimed[$this->segment] = $now;

      return $count;
   }

   /**
    * Eagerly attach and verify the shared-memory segment, semaphore and capacity.
    *
    * Writes a small payload into free memory under the semaphore, and reads it
    * back, so startup preflights surface missing extensions, SysV permission or
    * ownership mismatches, attach failures and exhausted segments before serving
    * live traffic. No record is created. Attempts one reclaim on capacity
    * failure before throwing with `CAPACITY_ERROR`.
    *
    * @throws RuntimeException When extensions are missing, SysV attach/guard fails, or the segment has no writable capacity.
    */
   public function probe (): void
   {
      $attempt = function (bool $resume): null|int {
         $this->lock();
         try {
            if ($resume) {
               // ! Not straight into the call: PHP 8.5 has a tracing JIT that
               //   ends the process there, once a hooked property is hot
               $now = $this->Config->Clock->time;
               $this->Segment->resume($now);
            }

            return $this->Segment->probe() ? 1 : null;
         }
         finally {
            sem_release($this->Semaphore);
         }
      };

      // ? Remove what expired before reporting exhaustion
      if ($attempt(false) === null && $this->reclaim($attempt) === null) {
         throw new RuntimeException(
            'Shared-memory capacity exhausted during probe.',
            self::CAPACITY_ERROR,
         );
      }
   }

   /**
    * Remove the shared-memory segment and semaphore from the host.
    *
    * Frees the OS resources for the whole host (not just this worker); a later
    * operation re-attaches a fresh segment lazily. The other workers find out
    * under their next lock and move to that one too.
    */
   public function destroy (): bool
   {
      // ?
      if (isset($this->Segment) === false) {
         return true;
      }

      $segment = $this->segment;
      try {
         // ! With the lock held nobody is inside, and nobody can make the next
         //   segment under this semaphore: who waits for it fails, and attaches
         //   the next pair. When it is gone already, another process did this
         if (@sem_acquire($this->Semaphore)) {
            try {
               if ($this->Segment->open() === false) {
                  $this->Segment = $this->adopt($segment);
               }
               $this->Segment->destroy();
            }
            finally {
               @sem_remove($this->Semaphore);
            }
         }
      }
      finally {
         $this->detach();
         unset($this->segment);
         unset(self::$reclaimed[$segment]);
      }

      return true;
   }

   // ---

   /**
    * Replace or remove a live record, when it holds the value expected.
    *
    * A value is judged by its bytes when they are enough, and else by decoding
    * it, with the lock released: the change is made under a second lock, and
    * only if the record still holds the very bytes that were judged. If it does
    * not, the new ones are judged.
    *
    * @param null|int|string $bytes What `Segment->write()` takes; null removes
    *    the record.
    * @param string $list The tag list, as `Segment::join()` builds it.
    */
   private function alter (
      string $key,
      mixed $expected,
      null|int|string $bytes,
      int $TTL = 0,
      string $list = '',
   ): bool
   {
      // ! Outside the lock. Null: only a decoded value tells
      $proven = self::weigh($expected) ? serialize($expected) : null;

      // @@
      while (true) {
         $this->lock();
         try {
            $now = $this->Config->Clock->time;
            $Record = $this->Segment->find($key, $bytes !== null);
            // ? Missing or expired
            if ($Record === null || $Record->deadline <= $now) {
               return false;
            }

            $stored = $Record->integer ? $Record->value : $this->Segment->extract($Record);
            // ?: An integer needs no decode
            if (is_int($stored) ? $stored === $expected : ($stored !== null && $stored === $proven)) {
               if ($bytes === null) {
                  $this->Segment->remove($Record);
               }
               else if (
                  $this->Segment->write(
                     $key,
                     $this->measure($key),
                     $list,
                     $bytes,
                     $TTL > 0 ? $now + $TTL : 0,
                     $Record
                  ) === false
               ) {
                  throw $this->exhaust($key);
               }

               return true;
            }
         }
         finally {
            sem_release($this->Semaphore);
         }

         // ? Corrupt, or not the integer expected
         if (is_string($stored) === false) {
            return false;
         }
         $value = $this->restore($stored);
         // ? A value this cache cannot decode is a miss here too
         if ($value !== $expected || ($value === null && $this->prove($stored) === false)) {
            return false;
         }

         $proven = $stored;
      }
   }

   /**
    * Whether the bytes of a value are enough to tell it from any other.
    *
    * Text, booleans, null, and arrays of those and of integers, a few levels
    * deep: what has the same bytes is identical, and it always decodes. Not so
    * an object, which is identical to itself alone, nor `NAN`, to nothing.
    */
   private static function weigh (mixed $value, int $levels = 8): bool
   {
      // ?:
      if (is_array($value) === false) {
         return is_string($value) || is_int($value) || is_bool($value) || $value === null;
      }

      // @@
      foreach ($value as $item) {
         if (
            is_string($item) === false
            && is_int($item) === false
            && ($levels === 0 || self::weigh($item, $levels - 1) === false)
         ) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Decode a serialized value; null when this cache cannot.
    */
   private function restore (string $bytes): mixed
   {
      $value = $this->decode($bytes);
      // ? Refused: a stored `false` is not
      if ($value === false && $bytes !== 'b:0;') {
         return null;
      }

      $this->proven = strlen($bytes) <= self::PROOF ? $bytes : null;

      // :
      return $value;
   }

   /**
    * Whether this cache can decode a serialized value.
    */
   private function prove (string $bytes): bool
   {
      return $this->recall($bytes) || $this->restore($bytes) !== null || $bytes === 'N;';
   }

   /**
    * Whether a serialized value is the one this cache decoded last, so that it
    * decodes again: a session is read, and then renewed.
    *
    * Not when the bytes may name a class: what one does while it wakes up is its
    * own, and may end otherwise the next time.
    */
   private function recall (string $bytes): bool
   {
      return $bytes === $this->proven
         && strpos($bytes, 'O:') === false
         && strpos($bytes, 'E:') === false
         && strpos($bytes, 'C:') === false;
   }

   /** How many of a key's first bytes are this cache's prefix. */
   private function measure (string $key): int
   {
      $prefix = $this->Config->prefix;

      return str_starts_with($key, $prefix) ? strlen($prefix) : 0;
   }

   /** Build the refusal of a write that does not fit; the key itself is not shown. */
   private function exhaust (string $key): RuntimeException
   {
      $id = crc32($key);

      return new RuntimeException(
         "Shared-memory capacity exhausted while writing variable {$id}.",
         self::CAPACITY_ERROR,
      );
   }

   /**
    * Execute one atomic counter mutation; null when a new record does not fit.
    *
    * @param bool $resume Whether to remove some expired records first, under the
    *    same lock: no other worker can take what they free.
    */
   private function advance (string $key, int $by, int $TTL, bool $resume = false): null|int
   {
      $this->lock();
      try {
         $now = $this->Config->Clock->time;
         if ($resume) {
            $this->Segment->resume($now);
         }
         $Record = $this->Segment->find($key);
         $live = $Record !== null && $Record->deadline > $now;
         $base = $live && $Record->integer ? $Record->value : 0;

         // ! A sum past the integer range would be a float
         $value = match (true) {
            $by > 0 && $base > PHP_INT_MAX - $by => PHP_INT_MAX,
            $by < 0 && $base < PHP_INT_MIN - $by => PHP_INT_MIN,
            default => $base + $by
         };

         // ?: The hot path: eight bytes, in place
         if ($live && $Record->integer) {
            $this->Segment->advance($Record, $value);

            return $value;
         }

         // @ TTL applies only when creating the counter
         $expiry = match (true) {
            $live => $Record->deadline === PHP_INT_MAX ? 0 : $Record->deadline,
            $TTL > 0 => $now + $TTL,
            default => 0
         };
         $written = $this->Segment->write(
            $key,
            $this->measure($key),
            $live ? $this->Segment->collect($Record) : '',
            $value,
            $expiry,
            $Record
         );

         // :
         return $written ? $value : null;
      }
      finally {
         sem_release($this->Semaphore);
      }
   }

   /**
    * Remove the matching records of the whole segment, batch by batch.
    *
    * With no prefix, no tag: the expired ones of every cache.
    *
    * @return array{0:int,1:int} How many were removed, and the blocks of the
    *    others, when they were visited: with no prefix.
    */
   private function sweep (string $prefix = '', null|string $tag = null): array
   {
      $count = 0;
      $kept = 0;
      $next = 0;

      // @@
      do {
         $this->lock();
         try {
            if ($prefix === '') {
               // ! Not straight into the call: see `probe()`
               $now = $this->Config->Clock->time;
               $count += $this->Segment->sweep($next, $now, $tag);
               $kept += $this->Segment->kept;
               $last = $this->Segment->buckets;
            }
            else {
               $count += $this->Segment->sift($next, $prefix, $tag);
               $last = $this->Segment->blocks;
            }
            $next += $this->Segment->visited;
         }
         finally {
            sem_release($this->Semaphore);
         }
      }
      while ($next < $last);

      // :
      return [$count, $kept];
   }

   /**
    * Remove expired records until what was refused fits, or all were visited.
    *
    * The batches start where the last reclaim of any worker stopped. A complete
    * visit that did not help is stamped, so one hostile full segment can trigger
    * at most one per clock tick in each worker, even when nothing expired.
    *
    * @param Closure(bool):(null|int) $Attempt Tries again, after removing some
    *    of what expired when asked to, all under one lock; null when it does not
    *    fit.
    */
   private function reclaim (Closure $Attempt): null|int
   {
      $now = $this->Config->Clock->time;
      // ?
      if ((self::$reclaimed[$this->segment] ?? null) === $now) {
         return null;
      }

      // @@
      $visited = 0;
      do {
         $result = $Attempt(true);
         // ?: Enough, with more left to visit for the next one
         if ($result !== null) {
            return $result;
         }
         $visited += $this->Segment->visited;
      }
      while ($visited < $this->Segment->buckets);

      // @ The refusal may come from a count somebody spoiled
      $this->recount();
      $result = $Attempt(false);
      if ($result === null) {
         self::$reclaimed[$this->segment] = $now;
      }

      // :
      return $result;
   }

   /** Count the free blocks of the segment again. */
   private function recount (): void
   {
      $this->lock();
      try {
         $this->Segment->recount();
      }
      finally {
         sem_release($this->Semaphore);
      }
   }

   /**
    * Take the lock, with a segment of this format attached and settled.
    */
   private function lock (): void
   {
      // ? A fork inherits the handles, but the semaphore does not count it as a
      //   user: once the parent ends, the next one to attach would find no user
      //   and set the lock free while it is held. So each process attaches
      $PID = (int) getmypid();
      if ($this->PID !== $PID) {
         unset($this->Segment, $this->Semaphore);
         $this->PID = $PID;
      }

      // @@ Another process can remove the pair between any two steps
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         if (isset($this->Semaphore) === false && $this->attach() === false) {
            continue;
         }
         if (@sem_acquire($this->Semaphore) === false) {
            $this->detach();
            continue;
         }

         try {
            // ? The first time, or another process took the segment over
            if (isset($this->Segment) === false || $this->Segment->open() === false) {
               $this->Segment = $this->adopt($this->segment);
            }
         }
         catch (Throwable $Throwable) {
            sem_release($this->Semaphore);

            throw $Throwable;
         }

         return;
      }

      throw new RuntimeException('Failed to acquire the shared-memory semaphore.');
   }

   /**
    * Attach the semaphore, which guards who makes the segment as well.
    *
    * @return bool False when there is none to use: another process may have
    *    removed it right now.
    */
   private function attach (): bool
   {
      // ? Required extensions
      if (extension_loaded('shmop') === false || extension_loaded('sysvsem') === false) {
         throw new RuntimeException('The Shared-memory cache driver requires ext-shmop and ext-sysvsem.');
      }

      $key = $this->Config->segment !== 0
         ? $this->Config->segment
         : $this->derive();
      // ? The kernel would cut it, and give one segment to two keys
      if ($key > 0xffffffff || $key < -0x80000000) {
         throw new RuntimeException("A SysV key has 32 bits: {$key} does not fit.");
      }
      // ! The upper half of them are negative there: `crc32()` answers those
      $this->segment = $key > 0x7fffffff ? $key - 0x100000000 : $key;

      // ? Those of the process this one is a fork of
      if (self::$owner !== $this->PID) {
         self::$Semaphores = [];
         self::$owner = $this->PID;
      }
      $Semaphore = self::$Semaphores[$this->segment] ?? null;
      if ($Semaphore === null) {
         // ! With no auto release: the kernel undoes what a process that ends
         //   still holds, and PHP's own release waits for ever when it is not
         //   counted
         $Semaphore = @sem_get($this->segment, 1, $this->Config->permissions, false);
         // ?
         if ($Semaphore === false) {
            return false;
         }
         // ! Before it is judged: a refused one is not taken again and again
         self::$Semaphores[$this->segment] = $Semaphore;
      }

      // ? Not there any more
      if ($this->guard($this->segment, 'sem') === false) {
         unset(self::$Semaphores[$this->segment]);

         return false;
      }
      $this->Semaphore = $Semaphore;

      // :
      return true;
   }

   /**
    * Let go of a pair that was removed from the host, and of the semaphore the
    * process kept.
    */
   private function detach (): void
   {
      // ? Another cache of this process may have taken the next one already
      if ((self::$Semaphores[$this->segment] ?? null) === $this->Semaphore) {
         unset(self::$Semaphores[$this->segment]);
      }
      unset($this->Segment, $this->Semaphore);
   }

   /**
    * Attach the segment of a key, making it when there is none (caller holds
    * the lock).
    *
    * One that exists is used at its own size: `Config::$size` only sizes a new
    * one. A segment that holds another format — the one of 1.5, whose processes
    * may still be attached and follow its bytes as offsets inside the extension
    * — is never written to. It is removed: those processes keep it, and the key
    * is free for a new one.
    */
   private function adopt (int $key): Segment
   {
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         $Memory = @shmop_open($key, 'w', 0, 0);
         if ($Memory === false) {
            $size = $this->Config->size;
            // ?
            if ($size < Segment::MINIMUM) {
               $minimum = Segment::MINIMUM;
               throw new RuntimeException("A shared-memory segment needs at least {$minimum} bytes ({$size} configured).");
            }
            $Memory = @shmop_open($key, 'c', $this->Config->permissions, $size);
         }
         if ($Memory === false) {
            throw new RuntimeException('Failed to attach the shared-memory segment.');
         }

         // ? Removed meanwhile
         if ($this->guard($key, 'shm') === false) {
            continue;
         }
         // ? One of 1.5 can be smaller than this format allows
         if (shmop_size($Memory) < Segment::MINIMUM) {
            @shmop_delete($Memory);
            continue;
         }

         $Segment = new Segment($Memory);
         if ($Segment->open()) {
            return $Segment;
         }
         $Segment->destroy();
      }

      throw new RuntimeException('Failed to replace a shared-memory segment of another format.');
   }

   /**
    * Derive a stable per-project, per-identity key when no explicit segment is
    * configured. The format version is part of it, so a release that changed the
    * format never meets the segment of a process still running the one before.
    */
   private function derive (): int
   {
      $scope = Context::identify();
      if ($scope === '' && $this->Config->located === false) {
         $scope = $this->Config->path;
      }
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : 0;
      $file = __FILE__;
      $format = Segment::FORMAT;
      $key = crc32("bootgly.shared\0{$scope}\0{$EUID}\0{$file}\0{$format}")
         & 0x7fffffff;

      return $key > 0 ? $key : 1;
   }

   /**
    * On Linux, reject a pre-existing SysV object whose owner or effective
    * permissions do not match this cache configuration.
    *
    * @return bool False when the object is not there any more.
    */
   private function guard (int $key, string $table): bool
   {
      $path = "/proc/sysvipc/{$table}";
      if (is_readable($path) === false) {
         return true;
      }

      $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
      if (is_array($lines) === false) {
         throw new RuntimeException("Failed to inspect the SysV {$table} table.");
      }

      $ownerIndex = $table === 'shm' ? 7 : 4;
      $creatorIndex = $table === 'shm' ? 9 : 6;
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;

      foreach ($lines as $line) {
         $fields = preg_split('/\s+/', trim($line));
         if (
            is_array($fields) === false
            || isset($fields[0], $fields[2], $fields[$ownerIndex], $fields[$creatorIndex]) === false
            || (int) $fields[0] !== $key
         ) {
            continue;
         }

         $permissions = octdec($fields[2]);
         $owner = (int) $fields[$ownerIndex];
         $creator = (int) $fields[$creatorIndex];
         if (
            $permissions !== $this->Config->permissions
            || ($EUID !== null && ($owner !== $EUID || $creator !== $EUID))
         ) {
            throw new RuntimeException(
               "Refusing SysV {$table} key {$key}: unexpected owner or permissions."
            );
         }

         return true;
      }

      return false;
   }
}
