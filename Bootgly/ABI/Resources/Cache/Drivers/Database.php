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


use const PHP_INT_MAX;
use const PHP_INT_MIN;
use function array_key_exists;
use function array_map;
use function array_unique;
use function base64_decode;
use function base64_encode;
use function explode;
use function getmypid;
use function hash;
use function implode;
use function in_array;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_nan;
use function is_scalar;
use function is_string;
use function max;
use function min;
use function preg_match;
use function random_int;
use function serialize;
use function spl_object_id;
use function str_contains;
use function strlen;
use function strtolower;
use function usleep;
use Closure;
use InvalidArgumentException;
use PDOException;
use ReflectionFunction;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Resources\Cache\Atomic;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Resources\Cache\Driver;


/**
 * Database-backed blocking cache driver (`Atomic`) for PostgreSQL, MySQL and SQLite.
 *
 * Uses one portable table (`bootgly_cache`, created by `migrate create --template=cache`)
 * accessed through an injected primary-pinned query runner closure (`Config::$Runner`)
 * so `ABI\Resources\Cache` never imports `ADI`.
 *
 * - Keys are SHA-256 hashed with length-delimited prefix domain separation
 *   (`strlen($prefix) . ':' . $prefix . "\0" . $key`) so raw keys/session IDs never
 *   sit in the primary key column, key length never exceeds MySQL utf8mb4 PK limits,
 *   and caches with different prefixes can never collide or poison each other.
 * - Values are wrapped in a plain array envelope (`['v' => $value]`), serialized and
 *   base64-encoded (safe across NUL bytes, invalid UTF-8 and every PHP scalar/array),
 *   and decoded strictly through `Driver::decode()` under the fail-closed `Config::$classes`
 *   allow-list (`ENUMS = false`: undeclared enums are refused before autoloading).
 * - `create()`, `swap()`, `evict()` and `renew()` are atomic across PostgreSQL, MySQL
 *   and SQLite (never using `RETURNING` on SQLite) and enforce `Config::$classes` /
 *   strict PHP `===` semantics; `increment()` uses bounded CAS on the stored integer
 *   while preserving existing `expires_at` and `tags`.
 * - `clear()`, `invalidate()` and `purge()` scope strictly to `Config::$prefix`, using
 *   binary-exact UTF-8 comparisons on MySQL so case-distinct prefixes, trailing spaces,
 *   base64 payloads and case-distinct tags never collide under `_ci` collations.
 * - All timestamps come from `Config::$Clock->time` (never the database's `now()`).
 * - `Config::$Runner` accepts either a canonical statement runner (such as `SQL::pin()`)
 *   or a zero-argument per-process runner factory `Closure(): Closure`; a forked child
 *   keeps any inherited factory runner unused so it never closes the parent's socket.
 * - Retries cap cumulative backoff sleep at `50 ms` per call so synchronous event-loop
 *   workers stay responsive under contention; high-contention hot counters belong in
 *   Redis or shared memory (`APCu` / `Shared`).
 */
class Database extends Driver implements Atomic
{
   use Redactable;


   /** An enum obeys `Config::$classes` in this format, loaded or not. */
   protected const bool ENUMS = false;
   /** Seconds between opportunistic expired-row sweeps per process. */
   public const int SWEEP = 300;
   /**
    * Supported SQL dialects.
    *
    * @var list<string>
    */
   private const array DIALECTS = ['pgsql', 'mysql', 'sqlite'];
   /** Longest TTL a write applies, matching `Cache::HORIZON` (`2^31 - 1`). */
   private const int HORIZON = 2_147_483_647;
   /** Maximum prefix length in bytes (matches `VARCHAR(128)` index limit). */
   private const int PREFIX_LIMIT = 128;
   /** Maximum retries on transient lock/deadlock/busy contention. */
   private const int RETRIES = 6;
   /** Compare-and-swap attempts for `increment()`, `renew()`, `swap()` and `evict()`. */
   private const int ATTEMPTS = 32;
   /** Maximum cumulative backoff sleep in microseconds per public call (`50 ms`). */
   private const int BACKOFF_CAP = 50_000;

   // * Metadata
   private string $dialect;
   private string $table;
   private bool $factory;
   #[Secret]
   private null|Closure $Runner = null;
   private int $PID = 0;
   private null|int $swept = null;
   /**
    * Current Unix timestamp, in whole seconds, from `Config::$Clock`.
    */
   private int $now {
      get => $this->Config->Clock->time;
   }
   /**
    * Runners inherited across a fork when using a per-process factory: kept,
    * never freed, so a child never closes or shuts down its parent's socket.
    *
    * @var array<int,Closure>
    */
   // @phpstan-ignore property.onlyWritten (retains inherited pre-fork runners so GC never closes the parent's socket)
   private static array $Inherited = [];


   /**
    * @throws InvalidArgumentException On unsupported dialect, invalid table identifier, invalid/oversized prefix or missing runner.
    */
   public function __construct (Config $Config)
   {
      parent::__construct($Config);

      $dialect = strtolower($Config->dialect);
      if (in_array($dialect, self::DIALECTS, true) === false) {
         throw new InvalidArgumentException("Unsupported database cache dialect: {$Config->dialect}.");
      }

      if ($Config->Runner === null) {
         throw new InvalidArgumentException('Database cache driver requires a query runner closure (Config::$Runner).');
      }

      if (
         strlen($Config->prefix) > self::PREFIX_LIMIT
         || str_contains($Config->prefix, "\0")
         || preg_match('//u', $Config->prefix) !== 1
      ) {
         throw new InvalidArgumentException(
            'Database cache prefix must be valid UTF-8 without NUL bytes and at most ' . self::PREFIX_LIMIT . ' bytes.'
         );
      }

      // * Metadata
      $this->dialect = $dialect;
      $this->table = $this->quote($Config->table);

      $Reflection = new ReflectionFunction($Config->Runner);
      $this->factory = $Reflection->getNumberOfParameters() === 0;
      if ($this->factory === false) {
         $this->Runner = $Config->Runner;
         $this->PID = (int) getmypid();
      }
   }

   public function fetch (string $key): mixed
   {
      $table = $this->table;
      $hash = $this->hash($key);
      $now = $this->now;

      if ($this->dialect === 'pgsql') {
         $SQL = "SELECT \"payload\" FROM {$table} WHERE \"key_hash\" = \$1 AND (\"expires_at\" = 0 OR \"expires_at\" > \$2) LIMIT 1";
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "SELECT `payload` FROM {$table} WHERE `key_hash` = ? AND (`expires_at` = 0 OR `expires_at` > ?) LIMIT 1";
      }
      else {
         $SQL = "SELECT \"payload\" FROM {$table} WHERE \"key_hash\" = ? AND (\"expires_at\" = 0 OR \"expires_at\" > ?) LIMIT 1";
      }

      $result = $this->execute($SQL, [$hash, $now]);
      $row = $result['rows'][0] ?? null;
      if ($row === null) {
         return null;
      }

      [$live, $value] = $this->unpack($row['payload'] ?? null);

      // :
      return $live === true ? $value : null;
   }

   /**
    * @param array<int,string> $tags
    */
   public function store (string $key, #[SensitiveParameter] mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $now = $this->now;
      $expires = self::expire($now, $TTL);
      $hash = $this->hash($key);
      $prefix = $this->Config->prefix;
      $payload = self::encode($value);
      $encodedTags = self::tag($tags);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "INSERT INTO {$table} (\"key_hash\", \"prefix\", \"payload\", \"tags\", \"expires_at\", \"updated_at\")"
            . ' VALUES ($1, $2, $3, $4, $5, $6)'
            . ' ON CONFLICT ("key_hash") DO UPDATE'
            . ' SET "prefix" = EXCLUDED."prefix",'
            . ' "payload" = EXCLUDED."payload",'
            . ' "tags" = EXCLUDED."tags",'
            . ' "expires_at" = EXCLUDED."expires_at",'
            . ' "updated_at" = EXCLUDED."updated_at"';
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "INSERT INTO {$table} (`key_hash`, `prefix`, `payload`, `tags`, `expires_at`, `updated_at`)"
            . ' VALUES (?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `prefix` = VALUES(`prefix`),'
            . ' `payload` = VALUES(`payload`),'
            . ' `tags` = VALUES(`tags`),'
            . ' `expires_at` = VALUES(`expires_at`),'
            . ' `updated_at` = VALUES(`updated_at`)';
      }
      else {
         $SQL = "INSERT INTO {$table} (\"key_hash\", \"prefix\", \"payload\", \"tags\", \"expires_at\", \"updated_at\")"
            . ' VALUES (?, ?, ?, ?, ?, ?)'
            . ' ON CONFLICT ("key_hash") DO UPDATE'
            . ' SET "prefix" = excluded."prefix",'
            . ' "payload" = excluded."payload",'
            . ' "tags" = excluded."tags",'
            . ' "expires_at" = excluded."expires_at",'
            . ' "updated_at" = excluded."updated_at"';
      }

      $slept = 0;
      $this->execute($SQL, [$hash, $prefix, $payload, $encodedTags, $expires, $now], $slept);
      $this->sweep($now, $slept);

      // :
      return true;
   }

   /**
    * @param array<int,string> $tags
    */
   public function create (string $key, #[SensitiveParameter] mixed $value, int $TTL = 0, array $tags = []): bool
   {
      $slept = 0;

      // :
      return $this->insert($key, $value, $TTL, $tags, $slept);
   }

   /**
    * @param array<int,string> $tags
    */
   private function insert (string $key, #[SensitiveParameter] mixed $value, int $TTL, array $tags, int &$slept): bool
   {
      $now = $this->now;
      $expires = self::expire($now, $TTL);
      $hash = $this->hash($key);
      $prefix = $this->Config->prefix;
      $payload = self::encode($value);
      $encodedTags = self::tag($tags);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "INSERT INTO {$table} AS \"bootgly_target\" (\"key_hash\", \"prefix\", \"payload\", \"tags\", \"expires_at\", \"updated_at\")"
            . ' VALUES ($1, $2, $3, $4, $5, $6)'
            . ' ON CONFLICT ("key_hash") DO UPDATE'
            . ' SET "prefix" = EXCLUDED."prefix",'
            . ' "payload" = EXCLUDED."payload",'
            . ' "tags" = EXCLUDED."tags",'
            . ' "expires_at" = EXCLUDED."expires_at",'
            . ' "updated_at" = EXCLUDED."updated_at"'
            . ' WHERE "bootgly_target"."expires_at" > 0 AND "bootgly_target"."expires_at" <= $7'
            . ' RETURNING "key_hash"';
         $result = $this->execute($SQL, [$hash, $prefix, $payload, $encodedTags, $expires, $now, $now], $slept);
         if ($result['rows'] === []) {
            return false;
         }

         $this->sweep($now, $slept);

         // :
         return true;
      }

      if ($this->dialect === 'mysql') {
         // @ Evict only an expired occupant first, then rely on PK uniqueness for atomicity
         $evict = "DELETE FROM {$table} WHERE `key_hash` = ? AND `expires_at` > 0 AND `expires_at` <= ?";
         $this->execute($evict, [$hash, $now], $slept);

         $insert = "INSERT INTO {$table} (`key_hash`, `prefix`, `payload`, `tags`, `expires_at`, `updated_at`)"
            . ' VALUES (?, ?, ?, ?, ?, ?)';
         try {
            $result = $this->execute($insert, [$hash, $prefix, $payload, $encodedTags, $expires, $now], $slept);
         }
         catch (Throwable $Throwable) {
            if ($this->collide($Throwable) === true) {
               return false;
            }

            throw $Throwable;
         }

         if ($result['affected'] <= 0) {
            return false;
         }

         $this->sweep($now, $slept);

         // :
         return true;
      }

      // # SQLite (never RETURNING — ext-sqlite3 steps RETURNING twice)
      $SQL = "INSERT INTO {$table} AS \"bootgly_target\" (\"key_hash\", \"prefix\", \"payload\", \"tags\", \"expires_at\", \"updated_at\")"
         . ' VALUES (?, ?, ?, ?, ?, ?)'
         . ' ON CONFLICT ("key_hash") DO UPDATE'
         . ' SET "prefix" = excluded."prefix",'
         . ' "payload" = excluded."payload",'
         . ' "tags" = excluded."tags",'
         . ' "expires_at" = excluded."expires_at",'
         . ' "updated_at" = excluded."updated_at"'
         . ' WHERE "bootgly_target"."expires_at" > 0 AND "bootgly_target"."expires_at" <= ?';
      $result = $this->execute($SQL, [$hash, $prefix, $payload, $encodedTags, $expires, $now, $now], $slept);
      if ($result['affected'] <= 0) {
         return false;
      }

      $this->sweep($now, $slept);

      // :
      return true;
   }

   /**
    * @param array<int,string> $tags
    */
   public function swap (
      string $key,
      #[SensitiveParameter] mixed $expected,
      #[SensitiveParameter] mixed $value,
      int $TTL = 0,
      array $tags = [],
   ): bool
   {
      $now = $this->now;
      $expires = self::expire($now, $TTL);

      // ? NAN is never strictly identical to any value (including itself)
      if (is_float($expected) && is_nan($expected)) {
         return false;
      }

      $hash = $this->hash($key);
      $prefix = $this->Config->prefix;
      $newPayload = self::encode($value);
      $encodedTags = self::tag($tags);

      // ?: Fast single-statement CAS when serialized bytes uniquely prove strict `===`
      if (self::weigh($expected)) {
         return $this->replace($hash, self::encode($expected), $prefix, $newPayload, $encodedTags, $expires, $now);
      }

      // @@ Decoded CAS for floats (`-0.0 === 0.0`, nested `NAN`), objects, enums and deep arrays
      $select = $this->select();
      $slept = 0;
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         $now = $this->now;
         $expires = self::expire($now, $TTL);
         $selected = $this->execute($select, [$hash, $now], $slept);
         $row = $selected['rows'][0] ?? null;
         if ($row === null) {
            return false;
         }

         $stored = is_string($row['payload'] ?? null) ? $row['payload'] : '';
         [$live, $current] = $this->unpack($stored);
         if ($live === false || $current !== $expected) {
            return false;
         }

         if ($this->replace($hash, $stored, $prefix, $newPayload, $encodedTags, $expires, $now, $slept)) {
            return true;
         }

         if ($this->backoff(random_int(250, 1_000) * min($attempt + 1, 8), $slept) === false) {
            break;
         }
      }

      // :
      return false;
   }

   public function evict (string $key, #[SensitiveParameter] mixed $expected): bool
   {
      // ? NAN is never strictly identical to any value (including itself)
      if (is_float($expected) && is_nan($expected)) {
         return false;
      }

      $hash = $this->hash($key);

      // ?: Fast single-statement CAS when serialized bytes uniquely prove strict `===`
      if (self::weigh($expected)) {
         return $this->remove($hash, self::encode($expected), $this->now);
      }

      // @@ Decoded CAS for floats (`-0.0 === 0.0`, nested `NAN`), objects, enums and deep arrays
      $select = $this->select();
      $slept = 0;
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         $now = $this->now;
         $selected = $this->execute($select, [$hash, $now], $slept);
         $row = $selected['rows'][0] ?? null;
         if ($row === null) {
            return false;
         }

         $stored = is_string($row['payload'] ?? null) ? $row['payload'] : '';
         [$live, $current] = $this->unpack($stored);
         if ($live === false || $current !== $expected) {
            return false;
         }

         if ($this->remove($hash, $stored, $now, $slept)) {
            return true;
         }

         if ($this->backoff(random_int(250, 1_000) * min($attempt + 1, 8), $slept) === false) {
            break;
         }
      }

      // :
      return false;
   }

   public function renew (string $key, int $TTL = 0): bool
   {
      // ? Validate TTL up front before touching the backend
      self::expire($this->now, $TTL);

      $hash = $this->hash($key);
      $table = $this->table;
      $select = $this->select();
      $probe = '';

      if ($this->dialect === 'pgsql') {
         $update = "UPDATE {$table}"
            . ' SET "expires_at" = $3, "updated_at" = $4'
            . ' WHERE "key_hash" = $1 AND "payload" = $2 AND ("expires_at" = 0 OR "expires_at" > $5)'
            . ' RETURNING "key_hash"';
      }
      else if ($this->dialect === 'mysql') {
         $update = "UPDATE {$table}"
            . ' SET `expires_at` = ?, `updated_at` = ?'
            . ' WHERE `key_hash` = ?'
            . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND (`expires_at` = 0 OR `expires_at` > ?)';
         $probe = "SELECT 1 AS `alive` FROM {$table}"
            . ' WHERE `key_hash` = ?'
            . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND `expires_at` = ?'
            . ' AND (`expires_at` = 0 OR `expires_at` > ?)'
            . ' LIMIT 1';
      }
      else {
         $update = "UPDATE {$table}"
            . ' SET "expires_at" = ?, "updated_at" = ?'
            . ' WHERE "key_hash" = ? AND "payload" = ? AND ("expires_at" = 0 OR "expires_at" > ?)';
      }

      // @@ Verify decodability under `Config::$classes`, then CAS-renew against those exact bytes
      $slept = 0;
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         $now = $this->now;
         $expires = self::expire($now, $TTL);
         $selected = $this->execute($select, [$hash, $now], $slept);
         $row = $selected['rows'][0] ?? null;
         if ($row === null) {
            return false;
         }

         $stored = is_string($row['payload'] ?? null) ? $row['payload'] : '';
         if ($this->unpack($stored)[0] === false) {
            return false;
         }

         if ($this->dialect === 'pgsql') {
            $updated = $this->execute($update, [$hash, $stored, $expires, $now, $now], $slept);
            if ($updated['rows'] !== []) {
               return true;
            }
         }
         else if ($this->dialect === 'mysql') {
            $updated = $this->execute($update, [$expires, $now, $hash, $stored, $now], $slept);
            if ($updated['affected'] > 0) {
               return true;
            }

            // ? MySQL counts changed rows only (not matched rows): confirm same-second renewal
            $check = $this->execute($probe, [$hash, $stored, $expires, $now], $slept);
            if ($check['rows'] !== []) {
               return true;
            }
         }
         else {
            $updated = $this->execute($update, [$expires, $now, $hash, $stored, $now], $slept);
            if ($updated['affected'] > 0) {
               return true;
            }
         }

         if ($this->backoff(random_int(250, 1_000) * min($attempt + 1, 8), $slept) === false) {
            break;
         }
      }

      // :
      return false;
   }

   public function delete (string $key): bool
   {
      $hash = $this->hash($key);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"key_hash\" = \$1";
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table} WHERE `key_hash` = ?";
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"key_hash\" = ?";
      }

      $this->execute($SQL, [$hash]);

      // :
      return true;
   }

   public function clear (): bool
   {
      $prefix = $this->Config->prefix;
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = \$1";
         $parameters = [$prefix];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table} WHERE `prefix` = ? AND CAST(CONVERT(`prefix` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)";
         $parameters = [$prefix, $prefix];
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = ?";
         $parameters = [$prefix];
      }

      $this->execute($SQL, $parameters);

      // :
      return true;
   }

   public function check (string $key): bool
   {
      $hash = $this->hash($key);
      $now = $this->now;
      $result = $this->execute($this->select(), [$hash, $now]);
      $row = $result['rows'][0] ?? null;
      if ($row === null) {
         return false;
      }

      // :
      return $this->unpack($row['payload'] ?? null)[0];
   }

   public function increment (string $key, int $by = 1, int $TTL = 0): int
   {
      // ? Validate TTL up front even when an existing live counter will keep its expiry
      self::expire($this->now, $TTL);

      $hash = $this->hash($key);
      $table = $this->table;
      $select = $this->select();

      if ($this->dialect === 'pgsql') {
         $update = "UPDATE {$table}"
            . ' SET "payload" = $3, "updated_at" = $4'
            . ' WHERE "key_hash" = $1 AND "payload" = $2 AND ("expires_at" = 0 OR "expires_at" > $5)'
            . ' RETURNING "key_hash"';
      }
      else if ($this->dialect === 'mysql') {
         $update = "UPDATE {$table}"
            . ' SET `payload` = ?, `updated_at` = ?'
            . ' WHERE `key_hash` = ?'
            . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND (`expires_at` = 0 OR `expires_at` > ?)';
      }
      else {
         $update = "UPDATE {$table}"
            . ' SET "payload" = ?, "updated_at" = ?'
            . ' WHERE "key_hash" = ? AND "payload" = ? AND ("expires_at" = 0 OR "expires_at" > ?)';
      }

      // @@ Atomic compare-and-swap (keeps existing `expires_at` and `tags` untouched on live counters)
      $slept = 0;
      for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
         $now = $this->now;
         $selected = $this->execute($select, [$hash, $now], $slept);
         $row = $selected['rows'][0] ?? null;

         // ?: Absent or expired — create atomically at `$by`
         if ($row === null) {
            if ($this->insert($key, $by, $TTL, [], $slept) === true) {
               return $by;
            }

            if ($this->backoff(random_int(250, 1_000) * min($attempt + 1, 8), $slept) === false) {
               break;
            }

            continue;
         }

         $stored = is_string($row['payload'] ?? null) ? $row['payload'] : '';
         [$live, $current] = $this->unpack($stored);
         if ($live === false || is_int($current) === false) {
            throw new RuntimeException('Cache Database driver: entry is not an integer counter.');
         }

         if (($by > 0 && $current > PHP_INT_MAX - $by) || ($by < 0 && $current < PHP_INT_MIN - $by)) {
            throw new RuntimeException('Cache Database driver: counter increment overflows integer range.');
         }

         // ?: Zero delta needs no mutation once the live counter is verified
         if ($by === 0) {
            return $current;
         }

         $next = $current + $by;
         $nextPayload = self::encode($next);

         if ($this->dialect === 'pgsql') {
            $updated = $this->execute($update, [$hash, $stored, $nextPayload, $now, $now], $slept);
            if ($updated['rows'] !== []) {
               return $next;
            }
         }
         else {
            $updated = $this->execute($update, [$nextPayload, $now, $hash, $stored, $now], $slept);
            if ($updated['affected'] > 0) {
               return $next;
            }
         }

         if ($this->backoff(random_int(250, 1_000) * min($attempt + 1, 8), $slept) === false) {
            break;
         }
      }

      throw new RuntimeException('Cache Database driver: counter increment contended.');
   }

   public function remain (string $key): int
   {
      $now = $this->now;
      $hash = $this->hash($key);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "SELECT \"payload\", \"expires_at\" FROM {$table} WHERE \"key_hash\" = \$1 LIMIT 1";
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "SELECT `payload`, `expires_at` FROM {$table} WHERE `key_hash` = ? LIMIT 1";
      }
      else {
         $SQL = "SELECT \"payload\", \"expires_at\" FROM {$table} WHERE \"key_hash\" = ? LIMIT 1";
      }

      $result = $this->execute($SQL, [$hash]);
      $row = $result['rows'][0] ?? null;
      if ($row === null) {
         return -2;
      }

      $rawExpires = $row['expires_at'] ?? 0;
      $expires = is_scalar($rawExpires) ? (int) $rawExpires : 0;
      if ($expires !== 0 && $expires <= $now) {
         return -2;
      }

      // ? A value this cache cannot decode is a miss here too
      if ($this->unpack($row['payload'] ?? null)[0] === false) {
         return -2;
      }

      if ($expires === 0) {
         return -1;
      }

      // :
      return $expires - $now;
   }

   public function invalidate (string $tag): bool
   {
      $prefix = $this->Config->prefix;
      $needle = '|' . base64_encode($tag) . '|';
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = \$1 AND position(\$2 in \"tags\") > 0";
         $parameters = [$prefix, $needle];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table}"
            . ' WHERE `prefix` = ?'
            . ' AND CAST(CONVERT(`prefix` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND LOCATE(CAST(CONVERT(? USING utf8mb4) AS BINARY), CAST(CONVERT(`tags` USING utf8mb4) AS BINARY)) > 0';
         $parameters = [$prefix, $prefix, $needle];
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = ? AND instr(\"tags\", ?) > 0";
         $parameters = [$prefix, $needle];
      }

      $this->execute($SQL, $parameters);

      // :
      return true;
   }

   public function purge (): int
   {
      $slept = 0;

      // :
      return $this->reclaim($slept);
   }

   /**
    * Reclaim expired rows of this prefix while sharing the caller's `$slept`
    * backoff budget.
    */
   private function reclaim (int &$slept): int
   {
      $prefix = $this->Config->prefix;
      $now = $this->now;
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = \$1 AND \"expires_at\" > 0 AND \"expires_at\" <= \$2";
         $parameters = [$prefix, $now];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table}"
            . ' WHERE `prefix` = ?'
            . ' AND CAST(CONVERT(`prefix` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND `expires_at` > 0 AND `expires_at` <= ?';
         $parameters = [$prefix, $prefix, $now];
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"prefix\" = ? AND \"expires_at\" > 0 AND \"expires_at\" <= ?";
         $parameters = [$prefix, $now];
      }

      $result = $this->execute($SQL, $parameters, $slept);

      // :
      return max(0, $result['affected']);
   }

   // ---

   /**
    * Dialect SQL selecting the live payload of one hashed key.
    */
   private function select (): string
   {
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         return "SELECT \"payload\" FROM {$table} WHERE \"key_hash\" = \$1 AND (\"expires_at\" = 0 OR \"expires_at\" > \$2) LIMIT 1";
      }

      if ($this->dialect === 'mysql') {
         return "SELECT `payload` FROM {$table} WHERE `key_hash` = ? AND (`expires_at` = 0 OR `expires_at` > ?) LIMIT 1";
      }

      // :
      return "SELECT \"payload\" FROM {$table} WHERE \"key_hash\" = ? AND (\"expires_at\" = 0 OR \"expires_at\" > ?) LIMIT 1";
   }

   /**
    * Atomically replace one live row matching `$expectedPayload`.
    */
   private function replace (
      string $hash,
      #[SensitiveParameter] string $expectedPayload,
      string $prefix,
      #[SensitiveParameter] string $newPayload,
      string $encodedTags,
      int $expires,
      int $now,
      int &$slept = 0,
   ): bool
   {
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table}"
            . ' SET "prefix" = $3, "payload" = $4, "tags" = $5, "expires_at" = $6, "updated_at" = $7'
            . ' WHERE "key_hash" = $1 AND "payload" = $2 AND ("expires_at" = 0 OR "expires_at" > $8)'
            . ' RETURNING "key_hash"';
         $result = $this->execute($SQL, [$hash, $expectedPayload, $prefix, $newPayload, $encodedTags, $expires, $now, $now], $slept);

         // :
         return $result['rows'] !== [];
      }

      if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table}"
            . ' SET `prefix` = ?, `payload` = ?, `tags` = ?, `expires_at` = ?, `updated_at` = ?'
            . ' WHERE `key_hash` = ?'
            . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND (`expires_at` = 0 OR `expires_at` > ?)';
         $result = $this->execute($SQL, [$prefix, $newPayload, $encodedTags, $expires, $now, $hash, $expectedPayload, $now], $slept);
         if ($result['affected'] > 0) {
            return true;
         }

         // ? MySQL counts changed rows only (not matched rows): confirm a no-op identical swap
         if ($expectedPayload === $newPayload) {
            $probe = "SELECT 1 AS `alive` FROM {$table}"
               . ' WHERE `key_hash` = ?'
               . ' AND `prefix` = ?'
               . ' AND CAST(CONVERT(`prefix` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
               . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
               . ' AND CAST(CONVERT(`tags` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
               . ' AND `expires_at` = ?'
               . ' AND (`expires_at` = 0 OR `expires_at` > ?)'
               . ' LIMIT 1';
            $check = $this->execute($probe, [$hash, $prefix, $prefix, $newPayload, $encodedTags, $expires, $now], $slept);

            // :
            return $check['rows'] !== [];
         }

         // :
         return false;
      }

      // # SQLite
      $SQL = "UPDATE {$table}"
         . ' SET "prefix" = ?, "payload" = ?, "tags" = ?, "expires_at" = ?, "updated_at" = ?'
         . ' WHERE "key_hash" = ? AND "payload" = ? AND ("expires_at" = 0 OR "expires_at" > ?)';
      $result = $this->execute($SQL, [$prefix, $newPayload, $encodedTags, $expires, $now, $hash, $expectedPayload, $now], $slept);

      // :
      return $result['affected'] > 0;
   }

   /**
    * Atomically delete one live row matching `$expectedPayload`.
    */
   private function remove (string $hash, #[SensitiveParameter] string $expectedPayload, int $now, int &$slept = 0): bool
   {
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table}"
            . ' WHERE "key_hash" = $1 AND "payload" = $2 AND ("expires_at" = 0 OR "expires_at" > $3)'
            . ' RETURNING "key_hash"';
         $result = $this->execute($SQL, [$hash, $expectedPayload, $now], $slept);

         // :
         return $result['rows'] !== [];
      }

      if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table}"
            . ' WHERE `key_hash` = ?'
            . ' AND CAST(CONVERT(`payload` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)'
            . ' AND (`expires_at` = 0 OR `expires_at` > ?)';
         $result = $this->execute($SQL, [$hash, $expectedPayload, $now], $slept);

         // :
         return $result['affected'] > 0;
      }

      // # SQLite
      $SQL = "DELETE FROM {$table}"
         . ' WHERE "key_hash" = ? AND "payload" = ? AND ("expires_at" = 0 OR "expires_at" > ?)';
      $result = $this->execute($SQL, [$hash, $expectedPayload, $now], $slept);

      // :
      return $result['affected'] > 0;
   }

   /**
    * Resolve the statement runner for the current PID (fork-safe for factory runners).
    */
   private function resolve (): Closure
   {
      if ($this->factory === false && $this->Runner !== null) {
         return $this->Runner;
      }

      $PID = (int) getmypid();
      if ($this->Runner === null || $this->PID !== $PID) {
         if ($this->Runner !== null) {
            self::$Inherited[spl_object_id($this->Runner)] = $this->Runner;
            $this->Runner = null;
         }

         $Factory = $this->Config->Runner;
         if ($Factory === null) {
            throw new RuntimeException('Database cache driver has no query runner configured.');
         }

         $Runner = $Factory();
         if ($Runner instanceof Closure === false) {
            throw new RuntimeException('Database cache runner factory must return a Closure.');
         }

         $this->Runner = $Runner;
         $this->PID = $PID;
      }

      // :
      return $this->Runner;
   }

   /**
    * Run a query through the active runner with bounded retry on transient
    * deadlock, lock-wait or SQLite busy contention.
    *
    * @param array<int,mixed> $parameters
    *
    * @return array{rows:array<int,array<string,mixed>>,affected:int}
    */
   private function execute (string $SQL, #[SensitiveParameter] array $parameters = [], int &$slept = 0): array
   {
      $Runner = $this->resolve();

      for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
         try {
            $raw = $Runner($SQL, $parameters);
            if (is_array($raw) === false) {
               throw new RuntimeException('Database cache query runner must return an array.');
            }

            /** @var array<int,array<string,mixed>> $rows */
            $rows = is_array($raw['rows'] ?? null) ? $raw['rows'] : [];
            $affected = is_int($raw['affected'] ?? null) ? $raw['affected'] : 0;

            // :
            return [
               'rows' => $rows,
               'affected' => $affected,
            ];
         }
         catch (Throwable $Throwable) {
            if ($attempt >= self::RETRIES || $this->detect($Throwable) === false) {
               if ($Throwable instanceof RuntimeException) {
                  throw $Throwable;
               }

               $code = $Throwable->getCode();
               throw new RuntimeException($Throwable->getMessage(), is_int($code) ? $code : 0, $Throwable);
            }

            if ($this->backoff(random_int(2_000, 3_300) * $attempt, $slept) === false) {
               if ($Throwable instanceof RuntimeException) {
                  throw $Throwable;
               }

               $code = $Throwable->getCode();
               throw new RuntimeException($Throwable->getMessage(), is_int($code) ? $code : 0, $Throwable);
            }
         }
      }

      // @phpstan-ignore deadCode.unreachable
      return ['rows' => [], 'affected' => 0];
   }

   /**
    * Sleep up to the remaining `BACKOFF_CAP` (`50 ms`) budget for this call;
    * returns `false` once the per-call sleep budget is exhausted.
    */
   private function backoff (int $microseconds, int &$slept): bool
   {
      if ($slept >= self::BACKOFF_CAP) {
         return false;
      }

      $wait = min($microseconds, self::BACKOFF_CAP - $slept);
      if ($wait > 0) {
         usleep($wait);
         $slept += $wait;
      }

      // :
      return true;
   }

   /**
    * Opportunistically reclaim expired rows of this prefix once per `SWEEP`
    * seconds per process; best effort (never fails a write and never exceeds
    * the caller's remaining `BACKOFF_CAP` budget).
    */
   private function sweep (int $now, int &$slept): void
   {
      if ($this->swept === null) {
         $this->swept = $now;

         return;
      }

      if ($now - $this->swept < self::SWEEP || $slept >= self::BACKOFF_CAP) {
         return;
      }

      $this->swept = $now;

      try {
         $this->reclaim($slept);
      }
      catch (Throwable) {
         // ! Best effort: expired rows are already invisible to reads
      }
   }

   /**
    * Unpack a stored payload under `Driver::decode()`'s fail-closed allow-list.
    *
    * @return array{0:bool,1:mixed}
    */
   private function unpack (#[SensitiveParameter] mixed $payload): array
   {
      if (is_string($payload) === false || $payload === '') {
         return [false, null];
      }

      $bytes = base64_decode($payload, true);
      if ($bytes === false || $bytes === '') {
         return [false, null];
      }

      $decoded = $this->decode($bytes);
      if (is_array($decoded) === false || array_key_exists('v', $decoded) === false) {
         return [false, null];
      }

      // :
      return [true, $decoded['v']];
   }

   /**
    * Whether an exception represents transient database lock/deadlock/busy contention.
    */
   private function detect (Throwable $Throwable): bool
   {
      if ($Throwable instanceof PDOException && is_array($Throwable->errorInfo)) {
         $driverCode = $Throwable->errorInfo[1] ?? null;
         if (
            is_scalar($driverCode)
            && in_array((string) $driverCode, ['1213', '1205', '5', '6', '261', '262', '517', '773'], true)
         ) {
            return true;
         }
      }

      $code = (string) $Throwable->getCode();
      if (in_array($code, ['40P01', '40001', '55P03', '1213', '1205', '5', '6', '261', '262', '517', '773'], true)) {
         return true;
      }

      $message = strtolower($Throwable->getMessage());

      // :
      return str_contains($message, 'deadlock')
         || str_contains($message, 'lock wait timeout')
         || str_contains($message, 'try restarting transaction')
         || str_contains($message, 'could not obtain lock')
         || str_contains($message, 'could not serialize access')
         || str_contains($message, 'database is locked')
         || str_contains($message, 'database table is locked')
         || str_contains($message, 'sqlstate[40p01]')
         || str_contains($message, 'sqlstate[40001]')
         || str_contains($message, 'sqlstate[55p03]');
   }

   /**
    * Whether an exception represents a unique / primary-key collision.
    */
   private function collide (Throwable $Throwable): bool
   {
      if ($Throwable instanceof PDOException && is_array($Throwable->errorInfo)) {
         $driverCode = $Throwable->errorInfo[1] ?? null;
         if (is_scalar($driverCode) && (string) $driverCode === '1062') {
            return true;
         }
      }

      $code = (string) $Throwable->getCode();
      if ($code === '1062') {
         return true;
      }

      $message = strtolower($Throwable->getMessage());

      // :
      return str_contains($message, 'duplicate entry')
         || str_contains($message, 'unique constraint')
         || str_contains($message, 'duplicate key');
   }

   /**
    * Validate and dialect-quote a table (or `schema.table`) identifier.
    */
   private function quote (string $table): string
   {
      if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,62}(?:\.[A-Za-z_][A-Za-z0-9_]{0,62})?\z/', $table) !== 1) {
         throw new InvalidArgumentException("Invalid database cache table identifier: {$table}.");
      }

      $quote = $this->dialect === 'mysql' ? '`' : '"';
      $parts = array_map(
         static fn (string $part): string => "{$quote}{$part}{$quote}",
         explode('.', $table)
      );

      // :
      return implode('.', $parts);
   }

   /**
    * Primary key hash of a cache key with length-delimited prefix domain separation:
    * 64-char lowercase SHA-256 hex.
    */
   private function hash (string $key): string
   {
      $prefix = $this->Config->prefix;

      return hash('sha256', strlen($prefix) . ':' . $prefix . "\0" . $key);
   }

   /**
    * Whether the serialized envelope of `$value` uniquely proves PHP `===`
    * equality and cannot match any float, object, enum or corrupt record.
    */
   private static function weigh (#[SensitiveParameter] mixed $value, int $levels = 8): bool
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
    * Wrap and encode a value for portable `TEXT` storage.
    */
   private static function encode (#[SensitiveParameter] mixed $value): string
   {
      return base64_encode(serialize(['v' => $value]));
   }

   /**
    * Encode tags as pipe-delimited base64 tokens (immune to wildcards, pipes, NUL bytes and case folding).
    *
    * @param array<int,string> $tags
    */
   private static function tag (array $tags): string
   {
      if ($tags === []) {
         return '';
      }

      $encoded = [];
      foreach (array_unique($tags) as $tag) {
         $encoded[] = base64_encode($tag);
      }

      // :
      return '|' . implode('|', $encoded) . '|';
   }

   /**
    * Deadline in whole Unix seconds (`0` = no expiry), saturating past `HORIZON`.
    */
   private static function expire (int $now, int $TTL): int
   {
      if ($TTL < 0) {
         throw new InvalidArgumentException("Cache Database driver: a TTL must not be negative ({$TTL} given).");
      }

      if ($TTL === 0) {
         return 0;
      }

      $bounded = $TTL > self::HORIZON ? self::HORIZON : $TTL;

      // :
      return $now > PHP_INT_MAX - $bounded ? PHP_INT_MAX : $now + $bounded;
   }
}
