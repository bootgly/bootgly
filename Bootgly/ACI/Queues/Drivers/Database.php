<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues\Drivers;


use function array_map;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function explode;
use function implode;
use function in_array;
use function is_int;
use function is_scalar;
use function is_string;
use function max;
use function preg_match;
use function random_bytes;
use function random_int;
use function serialize;
use function sort;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function strlen;
use function strtolower;
use function substr;
use function usleep;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use WeakMap;

use Bootgly\ACI\Queues\Config;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Job;


/**
 * Database-backed blocking queue driver for PostgreSQL, MySQL and SQLite.
 *
 * Uses a single portable table (created by `migrate create --template=queues`)
 * accessed through an injected primary-pinned query runner closure
 * (`Config::$Runner`) so `ACI\Queues` never imports `ADI`.
 *
 * Claim paths by dialect:
 * - PostgreSQL: one atomic `UPDATE … WHERE id = (SELECT … FOR UPDATE SKIP LOCKED LIMIT 1) RETURNING …`
 * - MySQL (5.7 / 8.0 / 8.4): `UPDATE … ORDER BY available_at ASC, id ASC LIMIT 1` with a unique claim token, then `SELECT` by claim token
 * - SQLite: `UPDATE … WHERE id = (SELECT … LIMIT 1) AND status = 'ready'` with a unique claim token, then `SELECT` by claim token (never `RETURNING`)
 *
 * `complete()`, `release()`, `bury()` and `renew()` are fenced by per-claim
 * token stored in a `WeakMap` keyed by the `Job` object `reserve()` returned —
 * a reclaimed job never inherits the new holder's token. All timestamps come
 * from `Config::$Clock->time` (never the database's `now()`), and payloads are
 * base64-encoded serialized `Job` bytes decoded through `Driver::decode()`.
 */
class Database extends Driver
{
   /**
    * Supported SQL dialects.
    *
    * @var list<string>
    */
   private const array DIALECTS = ['pgsql', 'mysql', 'sqlite'];
   /**
    * Maximum retries on transient lock/deadlock/busy contention.
    */
   private const int RETRIES = 6;
   /**
    * Maximum scoped queue name length (fits MySQL utf8mb4 composite index limits).
    */
   private const int QUEUE_LIMIT = 128;

   // * Metadata
   private string $dialect;
   private string $table;
   /**
    * @var Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int}
    */
   private Closure $Runner;
   /**
    * Active claim records fenced by the `Job` object returned from `reserve()`.
    *
    * @var WeakMap<Job,array{id:int|string,token:string,queue:string}>
    */
   private WeakMap $Claims;
   /**
    * Current Unix timestamp, in whole seconds, from the Config Clock.
    */
   private int $now {
      get => $this->Config->Clock->time;
   }


   /**
    * @throws InvalidArgumentException On unsupported dialect, invalid table identifier or missing runner.
    */
   public function __construct (Config $Config)
   {
      parent::__construct($Config);

      $dialect = strtolower($Config->dialect);
      if (in_array($dialect, self::DIALECTS, true) === false) {
         throw new InvalidArgumentException("Unsupported database queue dialect: {$Config->dialect}.");
      }

      if ($Config->Runner === null) {
         throw new InvalidArgumentException('Database queue driver requires a query runner closure (Config::$Runner).');
      }

      // * Metadata
      $this->dialect = $dialect;
      $this->table = $this->quote($Config->table);
      $this->Runner = $Config->Runner;
      $this->Claims = new WeakMap();
   }

   /**
    * Insert a job row into the database table as `ready`.
    *
    * @param string $queue Target queue name.
    * @param Job $Job Job to enqueue.
    */
   public function enqueue (string $queue, Job $Job): bool
   {
      $scoped = $this->scope($queue);

      if (Job::verify($Job->payload) === false) {
         throw new InvalidArgumentException('Job payload must contain only scalars, null, and arrays.');
      }

      $now = $this->now;
      if ($Job->available <= 0) {
         $Job->postpone($now);
      }

      $encoded = base64_encode(serialize($Job));
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "INSERT INTO {$table} (\"queue\", \"status\", \"payload\", \"attempts\", \"available_at\", \"created_at\") VALUES (\$1, 'ready', \$2, \$3, \$4, \$5)";
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "INSERT INTO {$table} (`queue`, `status`, `payload`, `attempts`, `available_at`, `created_at`) VALUES (?, 'ready', ?, ?, ?, ?)";
      }
      else {
         $SQL = "INSERT INTO {$table} (\"queue\", \"status\", \"payload\", \"attempts\", \"available_at\", \"created_at\") VALUES (?, 'ready', ?, ?, ?, ?)";
      }

      $result = $this->execute($SQL, [$scoped, $encoded, $Job->attempts, $Job->available, $now]);

      // :
      return $result['affected'] > 0;
   }

   /**
    * Atomically claim the next due job; returns `null` when idle or when bounded
    * contention retries are exhausted.
    *
    * @param string $queue Queue to claim from.
    */
   public function reserve (string $queue): null|Job
   {
      $scoped = $this->scope($queue);
      $now = $this->now;
      $until = $now + $this->Config->visibility;

      $claimed = $this->claim($scoped, $now, $until);
      if ($claimed === null) {
         return null;
      }

      $rowId = $claimed['id'];
      $token = $claimed['token'];
      $raw = base64_decode($claimed['payload'], true);
      $Job = is_string($raw) === true ? $this->decode($raw) : null;

      // ? Corrupt or tampered payload — quarantine into failed and throw outside any contention catch
      if ($Job === null) {
         $this->quarantine($rowId, $scoped, $token);

         throw new RuntimeException("Corrupt job record #{$rowId} quarantined on queue {$queue}.");
      }

      $this->Claims[$Job] = [
         'id' => $rowId,
         'token' => $token,
         'queue' => $scoped,
      ];

      // :
      return $Job;
   }

   /**
    * Acknowledge a finished job, fenced by its claim token.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to acknowledge.
    */
   public function complete (string $queue, Job $Job): bool
   {
      $scoped = $this->scope($queue);
      $claim = $this->Claims[$Job] ?? null;
      if ($claim === null || $claim['queue'] !== $scoped) {
         return false;
      }

      $table = $this->table;
      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"id\" = \$1 AND \"queue\" = \$2 AND \"status\" = 'reserved' AND \"claim_token\" = \$3";
         $parameters = [$claim['id'], $scoped, $claim['token']];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table} WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `claim_token` = ?";
         $parameters = [$claim['id'], $scoped, $scoped, $claim['token']];
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"id\" = ? AND \"queue\" = ? AND \"status\" = 'reserved' AND \"claim_token\" = ?";
         $parameters = [$claim['id'], $scoped, $claim['token']];
      }

      $result = $this->execute($SQL, $parameters);
      unset($this->Claims[$Job]);

      // :
      return $result['affected'] > 0;
   }

   /**
    * Requeue a reserved job with one more attempt and a delay, fenced by its claim token.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to requeue.
    * @param int $delay Seconds until the job becomes due again.
    */
   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      $scoped = $this->scope($queue);
      $claim = $this->Claims[$Job] ?? null;
      if ($claim === null || $claim['queue'] !== $scoped) {
         return false;
      }

      // ! Build an updated copy first so a lost lease never mutates $Job in memory
      $Updated = clone $Job;
      $Updated->attempt();
      $Updated->postpone($this->now + $delay);
      $encoded = base64_encode(serialize($Updated));

      $table = $this->table;
      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table} SET \"status\" = 'ready', \"payload\" = \$1, \"attempts\" = \$2, \"available_at\" = \$3, \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = \$4 AND \"queue\" = \$5 AND \"status\" = 'reserved' AND \"claim_token\" = \$6";
         $parameters = [$encoded, $Updated->attempts, $Updated->available, $claim['id'], $scoped, $claim['token']];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `status` = 'ready', `payload` = ?, `attempts` = ?, `available_at` = ?, `reserved_at` = NULL, `reserved_until` = NULL, `claim_token` = NULL WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `claim_token` = ?";
         $parameters = [$encoded, $Updated->attempts, $Updated->available, $claim['id'], $scoped, $scoped, $claim['token']];
      }
      else {
         $SQL = "UPDATE {$table} SET \"status\" = 'ready', \"payload\" = ?, \"attempts\" = ?, \"available_at\" = ?, \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = ? AND \"queue\" = ? AND \"status\" = 'reserved' AND \"claim_token\" = ?";
         $parameters = [$encoded, $Updated->attempts, $Updated->available, $claim['id'], $scoped, $claim['token']];
      }

      $result = $this->execute($SQL, $parameters);
      unset($this->Claims[$Job]);

      if ($result['affected'] <= 0) {
         return false;
      }

      $Job->attempt();
      $Job->postpone($Updated->available);

      // :
      return true;
   }

   /**
    * Dead-letter a reserved job, fenced by its claim token.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to dead-letter.
    */
   public function bury (string $queue, Job $Job): bool
   {
      $scoped = $this->scope($queue);
      $claim = $this->Claims[$Job] ?? null;
      if ($claim === null || $claim['queue'] !== $scoped) {
         return false;
      }

      $table = $this->table;
      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table} SET \"status\" = 'failed', \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = \$1 AND \"queue\" = \$2 AND \"status\" = 'reserved' AND \"claim_token\" = \$3";
         $parameters = [$claim['id'], $scoped, $claim['token']];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `status` = 'failed', `reserved_at` = NULL, `reserved_until` = NULL, `claim_token` = NULL WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `claim_token` = ?";
         $parameters = [$claim['id'], $scoped, $scoped, $claim['token']];
      }
      else {
         $SQL = "UPDATE {$table} SET \"status\" = 'failed', \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = ? AND \"queue\" = ? AND \"status\" = 'reserved' AND \"claim_token\" = ?";
         $parameters = [$claim['id'], $scoped, $claim['token']];
      }

      $result = $this->execute($SQL, $parameters);
      unset($this->Claims[$Job]);

      // :
      return $result['affected'] > 0;
   }

   /**
    * Extend the active reservation lease for a reserved job, fenced by its claim token.
    *
    * MySQL counts changed rows only (not matched rows), so a `0` affected count
    * is confirmed with a read before returning `false` — keeping same-second
    * renewals returning `true` while still detecting a truly lost lease.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to renew.
    */
   public function renew (string $queue, Job $Job): bool
   {
      $scoped = $this->scope($queue);
      $claim = $this->Claims[$Job] ?? null;
      if ($claim === null || $claim['queue'] !== $scoped) {
         return false;
      }

      $until = $this->now + $this->Config->visibility;
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table} SET \"reserved_until\" = \$1 WHERE \"id\" = \$2 AND \"queue\" = \$3 AND \"status\" = 'reserved' AND \"claim_token\" = \$4";
         $parameters = [$until, $claim['id'], $scoped, $claim['token']];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `reserved_until` = ? WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `claim_token` = ?";
         $parameters = [$until, $claim['id'], $scoped, $scoped, $claim['token']];
      }
      else {
         $SQL = "UPDATE {$table} SET \"reserved_until\" = ? WHERE \"id\" = ? AND \"queue\" = ? AND \"status\" = 'reserved' AND \"claim_token\" = ?";
         $parameters = [$until, $claim['id'], $scoped, $claim['token']];
      }

      $result = $this->execute($SQL, $parameters);
      if ($result['affected'] > 0) {
         return true;
      }

      // ? Confirm whether the lease is still held (MySQL reports 0 affected when reserved_until is unchanged)
      if ($this->dialect === 'pgsql') {
         $probe = "SELECT 1 AS alive FROM {$table} WHERE \"id\" = \$1 AND \"queue\" = \$2 AND \"status\" = 'reserved' AND \"claim_token\" = \$3 LIMIT 1";
         $probeParameters = [$claim['id'], $scoped, $claim['token']];
      }
      else if ($this->dialect === 'mysql') {
         $probe = "SELECT 1 AS alive FROM {$table} WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `claim_token` = ? LIMIT 1";
         $probeParameters = [$claim['id'], $scoped, $scoped, $claim['token']];
      }
      else {
         $probe = "SELECT 1 AS alive FROM {$table} WHERE \"id\" = ? AND \"queue\" = ? AND \"status\" = 'reserved' AND \"claim_token\" = ? LIMIT 1";
         $probeParameters = [$claim['id'], $scoped, $claim['token']];
      }

      $check = $this->execute($probe, $probeParameters);
      if ($check['rows'] !== []) {
         return true;
      }

      unset($this->Claims[$Job]);

      // :
      return false;
   }

   /**
    * Return claims whose `reserved_until` has expired back to `ready`.
    *
    * @param string $queue Queue to recover stale claims for.
    */
   public function recover (string $queue): int
   {
      $scoped = $this->scope($queue);
      $now = $this->now;
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table} SET \"status\" = 'ready', \"available_at\" = CASE WHEN \"available_at\" > \$1 THEN \$2 ELSE \"available_at\" END, \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"queue\" = \$3 AND \"status\" = 'reserved' AND \"reserved_until\" <= \$4";
         $parameters = [$now, $now, $scoped, $now];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `status` = 'ready', `available_at` = CASE WHEN `available_at` > ? THEN ? ELSE `available_at` END, `reserved_at` = NULL, `reserved_until` = NULL, `claim_token` = NULL WHERE `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved' AND `reserved_until` <= ?";
         $parameters = [$now, $now, $scoped, $scoped, $now];
      }
      else {
         $SQL = "UPDATE {$table} SET \"status\" = 'ready', \"available_at\" = CASE WHEN \"available_at\" > ? THEN ? ELSE \"available_at\" END, \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"queue\" = ? AND \"status\" = 'reserved' AND \"reserved_until\" <= ?";
         $parameters = [$now, $now, $scoped, $now];
      }

      $result = $this->execute($SQL, $parameters);

      // :
      return max(0, $result['affected']);
   }

   /**
    * Count ready jobs for a queue.
    *
    * @param string $queue Queue to count.
    */
   public function count (string $queue): int
   {
      $scoped = $this->scope($queue);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "SELECT COUNT(*) AS total FROM {$table} WHERE \"queue\" = \$1 AND \"status\" = 'ready'";
         $parameters = [$scoped];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "SELECT COUNT(*) AS total FROM {$table} WHERE `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'ready'";
         $parameters = [$scoped, $scoped];
      }
      else {
         $SQL = "SELECT COUNT(*) AS total FROM {$table} WHERE \"queue\" = ? AND \"status\" = 'ready'";
         $parameters = [$scoped];
      }

      $result = $this->execute($SQL, $parameters);
      $total = $result['rows'][0]['total'] ?? 0;

      // :
      return is_scalar($total) ? (int) $total : 0;
   }

   /**
    * Remove every job (ready, reserved and failed) for a queue.
    *
    * @param string $queue Queue to clear.
    */
   public function clear (string $queue): bool
   {
      $scoped = $this->scope($queue);
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "DELETE FROM {$table} WHERE \"queue\" = \$1";
         $parameters = [$scoped];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "DELETE FROM {$table} WHERE `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY)";
         $parameters = [$scoped, $scoped];
      }
      else {
         $SQL = "DELETE FROM {$table} WHERE \"queue\" = ?";
         $parameters = [$scoped];
      }

      $this->execute($SQL, $parameters);

      // @ Drop local claim tokens belonging to the cleared queue
      $stale = [];
      foreach ($this->Claims as $Job => $claim) {
         if ($claim['queue'] === $scoped) {
            $stale[] = $Job;
         }
      }
      foreach ($stale as $Job) {
         unset($this->Claims[$Job]);
      }

      // :
      return true;
   }

   /**
    * Enumerate distinct queue names stored in the database table, scoped by `Config::$prefix`.
    *
    * @return list<string>
    */
   public function list (): array
   {
      $table = $this->table;
      $prefix = $this->Config->prefix;
      $parameters = [];

      if ($prefix === '') {
         if ($this->dialect === 'mysql') {
            $SQL = "SELECT DISTINCT CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) AS `queue` FROM {$table} ORDER BY `queue` ASC";
         }
         else {
            $SQL = "SELECT DISTINCT \"queue\" FROM {$table} ORDER BY \"queue\" ASC";
         }
      }
      else {
         $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix) . '%';
         if ($this->dialect === 'pgsql') {
            $SQL = "SELECT DISTINCT \"queue\" FROM {$table} WHERE \"queue\" LIKE \$1 ESCAPE '!' ORDER BY \"queue\" ASC";
            $parameters = [$escaped];
         }
         else if ($this->dialect === 'mysql') {
            $SQL = "SELECT DISTINCT CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) AS `queue` FROM {$table} WHERE `queue` LIKE ? ESCAPE '!' AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) LIKE CAST(CONVERT(? USING utf8mb4) AS BINARY) ESCAPE '!' ORDER BY `queue` ASC";
            $parameters = [$escaped, $escaped];
         }
         else {
            $SQL = "SELECT DISTINCT \"queue\" FROM {$table} WHERE \"queue\" LIKE ? ESCAPE '!' ORDER BY \"queue\" ASC";
            $parameters = [$escaped];
         }
      }

      $result = $this->execute($SQL, $parameters);
      $prefixLength = strlen($prefix);
      $names = [];

      foreach ($result['rows'] as $row) {
         $raw = $row['queue'] ?? null;
         if (is_string($raw) === false) {
            continue;
         }
         if ($prefix !== '' && str_starts_with($raw, $prefix) === false) {
            continue;
         }
         $names[] = $prefix === '' ? $raw : substr($raw, $prefixLength);
      }

      sort($names);

      // :
      return $names;
   }

   // ---

   /**
    * Dialect-specific atomic row claim with bounded contention retries.
    *
    * On MySQL and SQLite, once the claim `UPDATE` succeeds with `$token`, the
    * follow-up `SELECT` retries transient lock/busy errors using the SAME
    * `$token` (never issuing a second `UPDATE` claim); if the read still fails
    * after exhausting retries, the claimed row is best-effort reset to `ready`
    * fenced by `$token`.
    *
    * @return null|array{id:int|string,payload:string,token:string}
    */
   private function claim (string $scoped, int $now, int $until): null|array
   {
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table}"
            . " SET \"status\" = 'reserved', \"reserved_at\" = \$1, \"reserved_until\" = \$2, \"claim_token\" = \$3"
            . " WHERE \"id\" = ("
            . "SELECT \"id\" FROM {$table}"
            . " WHERE \"queue\" = \$4 AND \"status\" = 'ready' AND \"available_at\" <= \$5"
            . ' ORDER BY "available_at" ASC, "id" ASC'
            . ' FOR UPDATE SKIP LOCKED LIMIT 1'
            . ') RETURNING "id", "payload", "claim_token"';

         for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
            $token = bin2hex(random_bytes(16));
            try {
               $result = ($this->Runner)($SQL, [$now, $until, $token, $scoped, $now]);
               $row = $result['rows'][0] ?? null;

               return $row === null ? null : $this->extract($row, $token);
            }
            catch (Throwable $Throwable) {
               if ($this->detect($Throwable) === false) {
                  throw $Throwable;
               }
               if ($attempt >= self::RETRIES) {
                  return null;
               }

               usleep(random_int(1_000, 10_000) * $attempt);
            }
         }

         // @phpstan-ignore deadCode.unreachable
         return null;
      }

      if ($this->dialect === 'mysql') {
         $update = "UPDATE {$table}"
            . " SET `status` = 'reserved', `reserved_at` = ?, `reserved_until` = ?, `claim_token` = ?"
            . " WHERE `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'ready' AND `available_at` <= ?"
            . ' ORDER BY `available_at` ASC, `id` ASC'
            . ' LIMIT 1';
         $select = "SELECT `id`, `payload`, `claim_token` FROM {$table}"
            . " WHERE `claim_token` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved'"
            . ' LIMIT 1';
      }
      else {
         // # SQLite (never RETURNING — ext-sqlite3 steps RETURNING twice)
         $update = "UPDATE {$table}"
            . " SET \"status\" = 'reserved', \"reserved_at\" = ?, \"reserved_until\" = ?, \"claim_token\" = ?"
            . " WHERE \"id\" = ("
            . "SELECT \"id\" FROM {$table}"
            . " WHERE \"queue\" = ? AND \"status\" = 'ready' AND \"available_at\" <= ?"
            . ' ORDER BY "available_at" ASC, "id" ASC'
            . ' LIMIT 1'
            . ") AND \"status\" = 'ready'";
         $select = "SELECT \"id\", \"payload\", \"claim_token\" FROM {$table}"
            . " WHERE \"claim_token\" = ? AND \"queue\" = ? AND \"status\" = 'reserved'"
            . ' LIMIT 1';
      }

      // @@ Step 1: atomically mark one ready row with a fresh claim token
      $token = null;
      for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
         $candidate = bin2hex(random_bytes(16));
         $updateParameters = $this->dialect === 'mysql'
            ? [$now, $until, $candidate, $scoped, $scoped, $now]
            : [$now, $until, $candidate, $scoped, $now];

         try {
            $marked = ($this->Runner)($update, $updateParameters);
            if ($marked['affected'] <= 0) {
               return null;
            }

            $token = $candidate;

            break;
         }
         catch (Throwable $Throwable) {
            if ($this->detect($Throwable) === false) {
               throw $Throwable;
            }
            if ($attempt >= self::RETRIES) {
               return null;
            }

            usleep(random_int(1_000, 10_000) * $attempt);
         }
      }

      if ($token === null) {
         return null;
      }

      // @ Step 2: fetch the claimed row by the SAME token (never re-issuing UPDATE)
      $selectParameters = $this->dialect === 'mysql'
         ? [$token, $scoped, $scoped]
         : [$token, $scoped];

      try {
         $fetched = $this->execute($select, $selectParameters);
      }
      catch (Throwable $Throwable) {
         try {
            $this->abandon($scoped, $token);
         }
         catch (Throwable) {
            // @ Best-effort release so the row is not stranded if the connection stays usable
         }

         if ($this->detect($Throwable) === true) {
            return null;
         }

         throw $Throwable;
      }

      $row = $fetched['rows'][0] ?? null;

      // :
      return $row === null ? null : $this->extract($row, $token);
   }

   /**
    * Best-effort reset of a freshly marked row back to `ready` fenced by `$token`
    * when its post-`UPDATE` `SELECT` could not complete.
    */
   private function abandon (string $scoped, string $token): void
   {
      $table = $this->table;

      if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `status` = 'ready', `reserved_at` = NULL, `reserved_until` = NULL, `claim_token` = NULL WHERE `claim_token` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `status` = 'reserved'";
         $parameters = [$token, $scoped, $scoped];
      }
      else {
         $SQL = "UPDATE {$table} SET \"status\" = 'ready', \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"claim_token\" = ? AND \"queue\" = ? AND \"status\" = 'reserved'";
         $parameters = [$token, $scoped];
      }

      $this->execute($SQL, $parameters);
   }

   /**
    * Normalize a claimed database row into typed fields.
    *
    * @param array<string,mixed> $row
    *
    * @return array{id:int|string,payload:string,token:string}
    */
   private function extract (array $row, string $fallbackToken): array
   {
      $rawId = $row['id'] ?? null;
      $id = is_int($rawId) || is_string($rawId) ? $rawId : (is_scalar($rawId) ? (string) $rawId : '');
      $payload = is_string($row['payload'] ?? null) ? $row['payload'] : '';
      $token = is_string($row['claim_token'] ?? null) && $row['claim_token'] !== ''
         ? $row['claim_token']
         : $fallbackToken;

      // :
      return [
         'id' => $id,
         'payload' => $payload,
         'token' => $token,
      ];
   }

   /**
    * Move a corrupt claimed row into `failed` so it never blocks the queue.
    */
   private function quarantine (int|string $id, string $scoped, string $token): void
   {
      $table = $this->table;

      if ($this->dialect === 'pgsql') {
         $SQL = "UPDATE {$table} SET \"status\" = 'failed', \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = \$1 AND \"queue\" = \$2 AND \"claim_token\" = \$3";
         $parameters = [$id, $scoped, $token];
      }
      else if ($this->dialect === 'mysql') {
         $SQL = "UPDATE {$table} SET `status` = 'failed', `reserved_at` = NULL, `reserved_until` = NULL, `claim_token` = NULL WHERE `id` = ? AND `queue` = ? AND CAST(CONVERT(`queue` USING utf8mb4) AS BINARY) = CAST(CONVERT(? USING utf8mb4) AS BINARY) AND `claim_token` = ?";
         $parameters = [$id, $scoped, $scoped, $token];
      }
      else {
         $SQL = "UPDATE {$table} SET \"status\" = 'failed', \"reserved_at\" = NULL, \"reserved_until\" = NULL, \"claim_token\" = NULL WHERE \"id\" = ? AND \"queue\" = ? AND \"claim_token\" = ?";
         $parameters = [$id, $scoped, $token];
      }

      $this->execute($SQL, $parameters);
   }

   /**
    * Run a query through the injected runner with bounded retry on transient
    * deadlock, lock-wait or SQLite busy contention.
    *
    * @param array<int,mixed> $parameters
    *
    * @return array{rows:array<int,array<string,mixed>>,affected:int}
    */
   private function execute (string $SQL, array $parameters = []): array
   {
      for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
         try {
            return ($this->Runner)($SQL, $parameters);
         }
         catch (Throwable $Throwable) {
            if ($attempt >= self::RETRIES || $this->detect($Throwable) === false) {
               throw $Throwable;
            }

            usleep(random_int(1_000, 10_000) * $attempt);
         }
      }

      // @phpstan-ignore deadCode.unreachable
      return ['rows' => [], 'affected' => 0];
   }

   /**
    * Whether an exception represents transient database lock/deadlock/busy contention.
    */
   private function detect (Throwable $Throwable): bool
   {
      $code = (string) $Throwable->getCode();
      if (in_array($code, ['40P01', '40001', '55P03', '1213', '1205', '5', '6', '517', '261'], true)) {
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
    * Apply `Config::$prefix` to a queue name and enforce the indexed column limit.
    */
   private function scope (string $queue): string
   {
      $scoped = "{$this->Config->prefix}{$queue}";
      if (strlen($scoped) > self::QUEUE_LIMIT) {
         throw new InvalidArgumentException(
            'Scoped queue name exceeds ' . self::QUEUE_LIMIT . ' bytes.'
         );
      }

      // :
      return $scoped;
   }

   /**
    * Validate and dialect-quote a table (or `schema.table`) identifier.
    */
   private function quote (string $table): string
   {
      if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $table) !== 1) {
         throw new InvalidArgumentException("Invalid database queue table identifier: {$table}.");
      }

      $quote = $this->dialect === 'mysql' ? '`' : '"';
      $parts = array_map(
         static fn (string $part): string => "{$quote}{$part}{$quote}",
         explode('.', $table)
      );

      // :
      return implode('.', $parts);
   }
}
