<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks\Drivers;


use const PHP_INT_SIZE;
use function hash;
use function hexdec;
use function is_string;
use function sprintf;
use function strlen;
use function strtolower;
use function substr;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use WeakMap;

use Bootgly\ACI\Locks\Config;
use Bootgly\ACI\Locks\Driver;


/**
 * Session-scoped SQL advisory lock driver (`PostgreSQL` and `MySQL`).
 *
 * Runs through an injected statement runner
 * `Closure(string $SQL, array<int,mixed> $parameters): array{rows: array<int,array<string,mixed>>, affected: int}`
 * pinned to one dedicated connection on the primary (preserving `ACI → ADI`
 * layer isolation). Locks are automatically released by the database server
 * when the session disconnects or crashes.
 *
 * Because database advisory locks are re-entrant inside a single session,
 * held names are tracked per runner closure in a process-local `WeakMap`:
 * a second `acquire()` of a held name in the same process returns `false`,
 * and only the acquiring owner may release it.
 */
class Database extends Driver
{
   // * Metadata
   /**
    * Held lock owners keyed by runner closure, then by lock key string.
    *
    * @var null|WeakMap<Closure,array<string,string>>
    */
   private static null|WeakMap $Held = null;
   /**
    * Validated SQL dialect (`'pgsql'` or `'mysql'`).
    */
   private string $dialect;
   /**
    * Primary-pinned statement runner.
    *
    * @var Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int}
    */
   private Closure $Runner;


   public function __construct (Config $Config)
   {
      parent::__construct($Config);

      $dialect = strtolower($Config->dialect);
      // ? SQLite has no session advisory lock primitive; refuse explicitly by name
      if ($dialect === 'sqlite') {
         throw new InvalidArgumentException(
            'Database lock driver does not support dialect "sqlite": SQLite has no session advisory locks; use the file driver instead.'
         );
      }

      if ($dialect !== 'pgsql' && $dialect !== 'mysql') {
         throw new InvalidArgumentException(
            "Unsupported database lock dialect \"{$Config->dialect}\": expected \"pgsql\" or \"mysql\"."
         );
      }

      if ($Config->Runner === null) {
         throw new InvalidArgumentException(
            'Database lock driver requires a primary-pinned statement runner Closure.'
         );
      }

      // * Metadata
      $this->dialect = $dialect;
      $this->Runner = $Config->Runner;
      self::$Held ??= new WeakMap();
   }

   /**
    * Try to acquire a non-blocking session advisory lock.
    *
    * Returns `false` immediately when another `Lock` in this process already
    * holds the same name on this session (blocking re-entrancy) or when
    * another database session holds it.
    */
   public function acquire (string $name, string $owner = ''): bool
   {
      $key = $this->derive($name);
      $id = (string) $key;

      // ? Block session re-entrancy in-process; if a local entry exists, confirm with
      //   the server so a dropped/reconnected session clears stale ownership automatically
      $Held = self::$Held ??= new WeakMap();
      $held = $Held[$this->Runner] ?? [];
      if (isset($held[$id])) {
         if ($this->inspect($key) === true) {
            return false;
         }

         unset($held[$id]);
         $Held[$this->Runner] = $held;
      }

      // @ Ask the database server for a non-blocking session advisory lock
      if ($this->dialect === 'pgsql') {
         $result = ($this->Runner)('SELECT pg_try_advisory_lock($1) AS locked', [$key]);
      }
      else {
         $result = ($this->Runner)('SELECT GET_LOCK(?, 0) AS locked', [$key]);
      }

      $locked = $this->parse($result['rows'][0]['locked'] ?? false);
      if ($locked === false) {
         return false;
      }

      $held = $Held[$this->Runner] ?? [];
      $held[$id] = $owner;
      $Held[$this->Runner] = $held;

      // :
      return true;
   }

   /**
    * Release the session advisory lock only when owned by `$owner`.
    */
   public function release (string $name, string $owner = ''): bool
   {
      $key = $this->derive($name);
      $id = (string) $key;

      // ? Only the acquiring owner may release a held lock
      $Held = self::$Held ??= new WeakMap();
      $held = $Held[$this->Runner] ?? [];
      if (isset($held[$id]) === false || $held[$id] !== $owner) {
         return false;
      }

      if ($this->dialect === 'pgsql') {
         $result = ($this->Runner)('SELECT pg_advisory_unlock($1) AS unlocked', [$key]);
      }
      else {
         $result = ($this->Runner)('SELECT RELEASE_LOCK(?) AS unlocked', [$key]);
      }

      // ! Clear local ownership only once the unlock query completed without throwing
      $held = $Held[$this->Runner] ?? [];
      if (($held[$id] ?? null) === $owner) {
         unset($held[$id]);
         $Held[$this->Runner] = $held;
      }

      // :
      return $this->parse($result['rows'][0]['unlocked'] ?? false);
   }

   /**
    * Confirm with the database server whether this session still holds the lock
    * owned by `$owner`.
    */
   public function check (string $name, string $owner = ''): bool
   {
      $key = $this->derive($name);
      $id = (string) $key;

      // ? Not owned by this handle in-process
      $Held = self::$Held ??= new WeakMap();
      $held = $Held[$this->Runner] ?? [];
      if (isset($held[$id]) === false || $held[$id] !== $owner) {
         return false;
      }

      $active = $this->inspect($key);

      // ? If the server session dropped the lock (e.g. reconnect), clear stale local ownership
      if ($active === false) {
         $held = $Held[$this->Runner];
         if (($held[$id] ?? null) === $owner) {
            unset($held[$id]);
            $Held[$this->Runner] = $held;
         }
      }

      // :
      return $active;
   }

   /**
    * Probe the database server to check whether the current session holds `$key`.
    */
   private function inspect (int|string $key): bool
   {
      if ($this->dialect === 'pgsql') {
         $SQL = 'SELECT EXISTS ('
            . 'SELECT 1 FROM pg_locks '
            . "WHERE pid = pg_backend_pid() AND locktype = 'advisory' AND granted = true AND objsubid = 1 "
            . 'AND ((classid::bigint << 32) | objid::bigint) = $1::bigint'
            . ') AS held';
         $result = ($this->Runner)($SQL, [$key]);
      }
      else {
         $result = ($this->Runner)(
            'SELECT COALESCE(IS_USED_LOCK(?) = CONNECTION_ID(), 0) AS held',
            [$key]
         );
      }

      // :
      return $this->parse($result['rows'][0]['held'] ?? false);
   }

   /**
    * Derive the dialect-specific project-scoped advisory lock key.
    */
   private function derive (string $name): int|string
   {
      $prefix = $this->Config->prefix;
      $digest = hash(
         'sha256',
         sprintf('bootgly:lock:%d:%s:%d:%s', strlen($prefix), $prefix, strlen($name), $name)
      );

      if ($this->dialect === 'pgsql') {
         if (PHP_INT_SIZE < 8) {
            throw new RuntimeException('PostgreSQL advisory lock hashing requires 64-bit PHP.');
         }

         return (int) hexdec(substr($digest, 0, 15));
      }

      // ! MySQL GET_LOCK enforces a 64-character maximum name length (61 ASCII chars here)
      return 'bootgly:lock:' . substr($digest, 0, 48);
   }

   /**
    * Normalize database boolean result values across PostgreSQL and MySQL drivers.
    */
   private function parse (mixed $value): bool
   {
      if ($value === true || $value === 1) {
         return true;
      }

      if (is_string($value) === false) {
         return false;
      }

      $normalized = strtolower($value);

      return $normalized === '1' || $normalized === 't' || $normalized === 'true';
   }
}
