<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers;


use function array_diff;
use function array_key_exists;
use function array_keys;
use function array_map;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function explode;
use function getmypid;
use function hash;
use function implode;
use function in_array;
use function is_finite;
use function is_float;
use function is_int;
use function is_string;
use function microtime;
use function min;
use function preg_match;
use function random_bytes;
use function random_int;
use function reset;
use function str_contains;
use function strtolower;
use function usleep;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ADI\Databases\SQL;
use Bootgly\ADI\Databases\SQL\Config as SQLConfig;
use Bootgly\ADI\Databases\SQL\Operation;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Committing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Envelope;


/**
 * SQL database-backed session handler (`pgsql`, `mysql`, `sqlite`).
 *
 * Owns its own isolated, lazily opened, single-connection primary `SQL` handle
 * (`replicas: []`, `pool: ['min' => 0, 'max' => 1]`) with a short dedicated
 * timeout so application pool exhaustion or open transactions never block
 * session reads or commits. The handle is created lazily on first use in each
 * process and automatically rebuilt if the PID changes across `pcntl_fork()`.
 *
 * Session IDs are stored only as SHA-256 hex digests (`id`), paired with a
 * 256-bit random hex `revision` checked atomically in the same SQL statement
 * that updates or revokes a row. Payloads are stored as base64 text by default
 * or as authenticated AES-256-GCM envelopes via `Session\Envelope` when
 * `secret` or `secret_path` is configured.
 *
 * Each operation executes one short blocking round trip against the primary
 * database; `touch()` and `purge()` never throw.
 */
class Database implements Committing
{
   use Redactable;


   public const string DEFAULT_TABLE = 'bootgly_sessions';
   public const float DEFAULT_TIMEOUT = 3.0;
   public const int DEFAULT_TOUCH_INTERVAL = 60;

   /**
    * Every option `__construct()` accepts — anything else is refused by name.
    *
    * `replicas` and `pool` are admitted so an existing database config array can
    * be passed directly, but they are always overridden to `replicas: []` and
    * `pool: ['min' => 0, 'max' => 1]` to preserve primary-only pool isolation.
    *
    * @var array<int,string>
    */
   public const array OPTIONS = [
      'config',
      'driver',
      'host',
      'port',
      'database',
      'username',
      'password',
      'timeout',
      'secure',
      'statements',
      'parameters',
      'pool',
      'replicas',
      'routing',
      'migrations',
      'datetime',
      'table',
      'secret',
      'secret_path',
      'touchInterval',
      'clock',
   ];

   /** @var list<string> */
   private const array DIALECTS = ['pgsql', 'mysql', 'sqlite'];
   /**
    * Machine error codes for duplicate-key violations across drivers:
    * MySQL errno 1062, PostgreSQL SQLSTATE 23505, SQLite extended 2067/1555.
    *
    * @var list<string>
    */
   private const array DUPLICATE_CODES = ['1062', '23505', '2067', '1555'];
   /**
    * Transient lock/deadlock/busy error codes retried within `$this->timeout`.
    *
    * @var list<string>
    */
   private const array TRANSIENT_CODES = ['40P01', '40001', '55P03', '1213', '1205', '5', '6', '517', '261'];
   private const int RETRIES = 6;

   // * Config
   public private(set) string $table;
   public private(set) int $touchInterval;
   public private(set) float $timeout;
   public private(set) Clock $Clock;

   // * Data
   private SQLConfig $SQLConfig;
   private null|Envelope $Envelope = null;

   // * Metadata
   private string $dialect;
   private string $quoted;
   private null|SQL $SQL = null;
   private null|int $ownerPID = null;


   /**
    * @param array<string,mixed>|SQLConfig $config Database configuration array
    *        or an `ADI\Databases\SQL\Config` value (never an `SQL` facade).
    *        Handler options: `table` (default `bootgly_sessions`), `secret`
    *        (>= 32 bytes), `secret_path`, `touchInterval` (default `60` s, `0`
    *        disables throttling), `timeout` (default `3.0` s), `clock`.
    *
    * @throws InvalidArgumentException On unknown options, unsupported driver, invalid table/timeout/touchInterval/clock, or invalid secret configuration.
    * @throws RuntimeException When `secret_path` fails filesystem safety checks or OpenSSL is unavailable.
    */
   public function __construct (#[SensitiveParameter] array|SQLConfig $config = [])
   {
      if ($config instanceof SQLConfig) {
         $settings = ['config' => $config];
      }
      else {
         // ? Unknown option — refuse typos instead of silently taking defaults
         $unknown = array_diff(array_keys($config), self::OPTIONS);
         if ($unknown !== []) {
            $option = (string) reset($unknown);
            $valid = implode(', ', self::OPTIONS);
            throw new InvalidArgumentException(
               "Unknown session database option '{$option}'. Valid options: {$valid}."
            );
         }

         $settings = $config;
      }

      // ! Base SQL\Config (optional — primary connection fields only)
      $Base = $settings['config'] ?? null;
      if ($Base !== null && $Base instanceof SQLConfig === false) {
         throw new InvalidArgumentException(
            'Session Database option `config` must be an instance of Bootgly\\ADI\\Databases\\SQL\\Config.'
         );
      }

      // ! Table identifier
      $rawTable = array_key_exists('table', $settings) ? $settings['table'] : self::DEFAULT_TABLE;
      if (is_string($rawTable) === false) {
         throw new InvalidArgumentException('Session Database option `table` must be a string.');
      }
      if (preg_match('/\A[A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z_][A-Za-z0-9_]*)?\z/', $rawTable) !== 1) {
         throw new InvalidArgumentException("Invalid session database table identifier: {$rawTable}.");
      }
      $table = $rawTable;

      // ! Throttle interval for touch()
      $touchInterval = array_key_exists('touchInterval', $settings)
         ? $settings['touchInterval']
         : self::DEFAULT_TOUCH_INTERVAL;
      if (is_int($touchInterval) === false || $touchInterval < 0) {
         throw new InvalidArgumentException(
            'Session Database option `touchInterval` must be a non-negative integer.'
         );
      }

      // ! Short dedicated timeout
      if (array_key_exists('timeout', $settings)) {
         $rawTimeout = $settings['timeout'];
         if (
            (is_int($rawTimeout) === false && is_float($rawTimeout) === false)
            || is_finite((float) $rawTimeout) === false
            || (float) $rawTimeout <= 0.0
         ) {
            throw new InvalidArgumentException(
               'Session Database option `timeout` must be a positive finite number.'
            );
         }
         $timeout = (float) $rawTimeout;
      }
      elseif ($Base !== null) {
         $timeout = $Base->timeout > 0.0 && is_finite($Base->timeout)
            ? min($Base->timeout, self::DEFAULT_TIMEOUT)
            : self::DEFAULT_TIMEOUT;
      }
      else {
         $timeout = self::DEFAULT_TIMEOUT;
      }

      // ! Clock (injectable for deterministic tests)
      $rawClock = $settings['clock'] ?? null;
      if ($rawClock instanceof Clock) {
         $Clock = $rawClock;
      }
      elseif ($rawClock instanceof Closure) {
         $Clock = Clock::adapt($rawClock);
      }
      elseif ($rawClock === null) {
         $Clock = new Clock;
      }
      else {
         throw new InvalidArgumentException(
            'Session Database option `clock` must be a Bootgly\\ABI\\Clock instance or Closure.'
         );
      }

      // ! Optional AEAD sealing (shared with Handlers\Cache via Session\Envelope)
      $hasSecret = array_key_exists('secret', $settings) && $settings['secret'] !== null;
      $hasSecretPath = array_key_exists('secret_path', $settings) && $settings['secret_path'] !== null;
      if ($hasSecret && $hasSecretPath) {
         throw new InvalidArgumentException(
            'Session Database handler accepts either `secret` or `secret_path`, not both.'
         );
      }
      $Envelope = null;
      if ($hasSecret) {
         $material = Envelope::derive($settings['secret'], 'Session Database');
         $Envelope = new Envelope($material, "database:{$table}");
      }
      elseif ($hasSecretPath) {
         if (is_string($settings['secret_path']) === false) {
            throw new InvalidArgumentException(
               'Session Database key paths must be non-empty and contain no NUL bytes.'
            );
         }
         $material = Envelope::load($settings['secret_path'], 'Session Database');
         $Envelope = new Envelope($material, "database:{$table}");
      }

      // ! Assemble isolated primary-only SQLConfig (always replicas: [], pool: 0..1)
      $sqlSettings = [];
      if ($Base !== null) {
         $sqlSettings = [
            'driver' => $Base->driver,
            'host' => $Base->host,
            'port' => $Base->port,
            'database' => $Base->database,
            'username' => $Base->username,
            'password' => $Base->password,
            'secure' => $Base->secure,
            'statements' => $Base->statements,
            'parameters' => $Base->parameters,
            'migrations' => $Base->migrations,
            'datetime' => $Base->datetime,
            'routing' => $Base->routing,
         ];
      }
      foreach ([
         'driver',
         'host',
         'port',
         'database',
         'username',
         'password',
         'secure',
         'statements',
         'parameters',
         'migrations',
         'datetime',
         'routing',
      ] as $key) {
         if (array_key_exists($key, $settings)) {
            $sqlSettings[$key] = $settings[$key];
         }
      }

      $rawDriver = $sqlSettings['driver'] ?? SQLConfig::DEFAULT_DRIVER;
      if (is_string($rawDriver) === false) {
         throw new InvalidArgumentException('Session Database option `driver` must be a string.');
      }
      $dialect = strtolower($rawDriver);
      if (in_array($dialect, self::DIALECTS, true) === false) {
         throw new InvalidArgumentException(
            "Unsupported session database driver: {$rawDriver}. Expected one of: pgsql, mysql, sqlite."
         );
      }
      $sqlSettings['driver'] = $dialect;
      if ($dialect === 'mysql' && ($sqlSettings['port'] ?? null) === null) {
         $sqlSettings['port'] = 3306;
      }
      $sqlSettings['timeout'] = $timeout;
      $sqlSettings['replicas'] = [];
      $sqlSettings['pool'] = ['min' => 0, 'max' => 1];

      // * Config
      $this->table = $table;
      $this->touchInterval = $touchInterval;
      $this->timeout = $timeout;
      $this->Clock = $Clock;

      // * Data
      $this->SQLConfig = new SQLConfig($sqlSettings);
      $this->Envelope = $Envelope;

      // * Metadata
      $this->dialect = $dialect;
      $this->quoted = $this->quote($table);
   }

   public function read (#[SensitiveParameter] string $sessionId): string|false
   {
      $revision = null;

      // :
      return $this->fetch($sessionId, $revision);
   }

   public function fetch (
      #[SensitiveParameter] string $sessionId,
      null|string &$revision = null,
   ): string|false
   {
      $revision = null;
      // ?
      if (Envelope::validate($sessionId) === false) {
         return false;
      }

      $key = hash('sha256', $sessionId);
      $now = $this->Clock->time;
      $table = $this->quoted;

      if ($this->dialect === 'pgsql') {
         $statement = "SELECT \"payload\", \"revision\" FROM {$table} WHERE \"id\" = \$1 AND \"expires_at\" > \$2 LIMIT 1";
      }
      elseif ($this->dialect === 'mysql') {
         $statement = "SELECT `payload`, `revision` FROM {$table} WHERE `id` = ? AND `expires_at` > ? LIMIT 1";
      }
      else {
         $statement = "SELECT \"payload\", \"revision\" FROM {$table} WHERE \"id\" = ? AND \"expires_at\" > ? LIMIT 1";
      }

      $result = $this->execute($statement, [$key, $now]);
      $row = $result['rows'][0] ?? null;
      if ($row === null) {
         return false;
      }

      $storedPayload = $row['payload'] ?? null;
      $storedRevision = $row['revision'] ?? null;
      if (
         is_string($storedPayload) === false
         || is_string($storedRevision) === false
         || preg_match('/^[a-f0-9]{64}$/D', $storedRevision) !== 1
      ) {
         return false;
      }

      $decoded = $this->decode($storedPayload, $sessionId);
      if ($decoded === false) {
         return false;
      }

      $revision = $storedRevision;

      // :
      return $decoded;
   }

   public function write (
      #[SensitiveParameter] string $sessionId,
      #[SensitiveParameter] string $sessionData,
   ): bool
   {
      // ?
      if (Envelope::validate($sessionId) === false) {
         return false;
      }

      $lifetime = self::lease();
      $key = hash('sha256', $sessionId);
      $now = $this->Clock->time;
      $expiresAt = $now + $lifetime;
      $revision = bin2hex(random_bytes(32));
      $payload = $this->encode($sessionData, $sessionId);
      $table = $this->quoted;

      if ($this->dialect === 'pgsql') {
         $statement = "INSERT INTO {$table} (\"id\", \"revision\", \"payload\", \"expires_at\", \"updated_at\")"
            . ' VALUES ($1, $2, $3, $4, $5)'
            . ' ON CONFLICT ("id") DO UPDATE'
            . ' SET "revision" = EXCLUDED."revision",'
            . ' "payload" = EXCLUDED."payload",'
            . ' "expires_at" = EXCLUDED."expires_at",'
            . ' "updated_at" = EXCLUDED."updated_at"';
         $parameters = [$key, $revision, $payload, $expiresAt, $now];
      }
      elseif ($this->dialect === 'mysql') {
         $statement = "INSERT INTO {$table} (`id`, `revision`, `payload`, `expires_at`, `updated_at`)"
            . ' VALUES (?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE'
            . ' `revision` = ?, `payload` = ?, `expires_at` = ?, `updated_at` = ?';
         $parameters = [$key, $revision, $payload, $expiresAt, $now, $revision, $payload, $expiresAt, $now];
      }
      else {
         $statement = "INSERT INTO {$table} (\"id\", \"revision\", \"payload\", \"expires_at\", \"updated_at\")"
            . ' VALUES (?, ?, ?, ?, ?)'
            . ' ON CONFLICT ("id") DO UPDATE'
            . ' SET "revision" = excluded."revision",'
            . ' "payload" = excluded."payload",'
            . ' "expires_at" = excluded."expires_at",'
            . ' "updated_at" = excluded."updated_at"';
         $parameters = [$key, $revision, $payload, $expiresAt, $now];
      }

      $result = $this->execute($statement, $parameters);

      // :
      return $result['affected'] > 0;
   }

   public function commit (
      #[SensitiveParameter] string $sessionId,
      #[SensitiveParameter] string $sessionData,
      null|string &$revision,
   ): bool
   {
      // ?
      if (Envelope::validate($sessionId) === false) {
         return false;
      }

      $lifetime = self::lease();
      $key = hash('sha256', $sessionId);
      $now = $this->Clock->time;
      $expiresAt = $now + $lifetime;
      $table = $this->quoted;

      // ! Fresh 256-bit revision guaranteed distinct from `$revision` so MySQL
      //   changed-row counts always report 1 when an UPDATE matches.
      do {
         $nextRevision = bin2hex(random_bytes(32));
      }
      while ($nextRevision === $revision);

      $payload = $this->encode($sessionData, $sessionId);

      // ?: Create — only over an absent or expired row
      if ($revision === null) {
         if ($this->dialect === 'pgsql') {
            $statement = "INSERT INTO {$table} AS \"s\" (\"id\", \"revision\", \"payload\", \"expires_at\", \"updated_at\")"
               . ' VALUES ($1, $2, $3, $4, $5)'
               . ' ON CONFLICT ("id") DO UPDATE'
               . ' SET "revision" = EXCLUDED."revision",'
               . ' "payload" = EXCLUDED."payload",'
               . ' "expires_at" = EXCLUDED."expires_at",'
               . ' "updated_at" = EXCLUDED."updated_at"'
               . ' WHERE "s"."expires_at" <= $6';
            $result = $this->execute($statement, [$key, $nextRevision, $payload, $expiresAt, $now, $now]);
         }
         elseif ($this->dialect === 'mysql') {
            // ! MySQL has no conditional ON DUPLICATE KEY UPDATE WHERE clause:
            //   clear an expired row first, then rely on PK uniqueness on INSERT,
            //   sharing one deadline across both statements.
            $deadline = microtime(true) + $this->timeout;
            $delete = "DELETE FROM {$table} WHERE `id` = ? AND `expires_at` <= ?";
            $this->execute($delete, [$key, $now], deadline: $deadline);

            $insert = "INSERT INTO {$table} (`id`, `revision`, `payload`, `expires_at`, `updated_at`) VALUES (?, ?, ?, ?, ?)";
            $result = $this->execute($insert, [$key, $nextRevision, $payload, $expiresAt, $now], duplicate: true, deadline: $deadline);
         }
         else {
            $statement = "INSERT INTO {$table} AS \"s\" (\"id\", \"revision\", \"payload\", \"expires_at\", \"updated_at\")"
               . ' VALUES (?, ?, ?, ?, ?)'
               . ' ON CONFLICT ("id") DO UPDATE'
               . ' SET "revision" = excluded."revision",'
               . ' "payload" = excluded."payload",'
               . ' "expires_at" = excluded."expires_at",'
               . ' "updated_at" = excluded."updated_at"'
               . ' WHERE "s"."expires_at" <= ?';
            $result = $this->execute($statement, [$key, $nextRevision, $payload, $expiresAt, $now, $now]);
         }

         if ($result['affected'] === 1) {
            $revision = $nextRevision;

            return true;
         }

         return false;
      }

      // ? Update — validate incoming revision shape before hitting the database
      if (preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1) {
         return false;
      }

      if ($this->dialect === 'pgsql') {
         $statement = "UPDATE {$table}"
            . ' SET "payload" = $1, "revision" = $2, "expires_at" = $3, "updated_at" = $4'
            . ' WHERE "id" = $5 AND "revision" = $6 AND "expires_at" > $7';
      }
      elseif ($this->dialect === 'mysql') {
         $statement = "UPDATE {$table}"
            . ' SET `payload` = ?, `revision` = ?, `expires_at` = ?, `updated_at` = ?'
            . ' WHERE `id` = ? AND `revision` = ? AND `expires_at` > ?';
      }
      else {
         $statement = "UPDATE {$table}"
            . ' SET "payload" = ?, "revision" = ?, "expires_at" = ?, "updated_at" = ?'
            . ' WHERE "id" = ? AND "revision" = ? AND "expires_at" > ?';
      }

      $result = $this->execute($statement, [$payload, $nextRevision, $expiresAt, $now, $key, $revision, $now]);
      if ($result['affected'] === 1) {
         $revision = $nextRevision;

         return true;
      }

      // :
      return false;
   }

   public function revoke (#[SensitiveParameter] string $sessionId, string $revision): bool
   {
      // ?
      if (
         Envelope::validate($sessionId) === false
         || preg_match('/^[a-f0-9]{64}$/D', $revision) !== 1
      ) {
         return false;
      }

      $key = hash('sha256', $sessionId);
      $now = $this->Clock->time;
      $table = $this->quoted;

      if ($this->dialect === 'pgsql') {
         $statement = "DELETE FROM {$table} WHERE \"id\" = \$1 AND \"revision\" = \$2 AND \"expires_at\" > \$3";
      }
      elseif ($this->dialect === 'mysql') {
         $statement = "DELETE FROM {$table} WHERE `id` = ? AND `revision` = ? AND `expires_at` > ?";
      }
      else {
         $statement = "DELETE FROM {$table} WHERE \"id\" = ? AND \"revision\" = ? AND \"expires_at\" > ?";
      }

      $result = $this->execute($statement, [$key, $revision, $now]);

      // :
      return $result['affected'] === 1;
   }

   public function touch (#[SensitiveParameter] string $sessionId): bool
   {
      // ?
      if (Envelope::validate($sessionId) === false) {
         return false;
      }

      $lifetime = Session::$lifetime;
      if ($lifetime < 1) {
         return false;
      }

      try {
         $key = hash('sha256', $sessionId);
         $now = $this->Clock->time;
         $expiresAt = $now + $lifetime;
         $table = $this->quoted;

         if ($this->touchInterval > 0) {
            $threshold = $now - $this->touchInterval;

            if ($this->dialect === 'pgsql') {
               $statement = "UPDATE {$table} SET \"expires_at\" = \$1, \"updated_at\" = \$2 WHERE \"id\" = \$3 AND \"expires_at\" > \$4 AND \"updated_at\" <= \$5";
            }
            elseif ($this->dialect === 'mysql') {
               $statement = "UPDATE {$table} SET `expires_at` = ?, `updated_at` = ? WHERE `id` = ? AND `expires_at` > ? AND `updated_at` <= ?";
            }
            else {
               $statement = "UPDATE {$table} SET \"expires_at\" = ?, \"updated_at\" = ? WHERE \"id\" = ? AND \"expires_at\" > ? AND \"updated_at\" <= ?";
            }

            $result = $this->execute($statement, [$expiresAt, $now, $key, $now, $threshold]);

            return $result['affected'] > 0;
         }

         // # Unthrottled touch (touchInterval === 0)
         if ($this->dialect === 'pgsql') {
            $statement = "UPDATE {$table} SET \"expires_at\" = \$1, \"updated_at\" = \$2 WHERE \"id\" = \$3 AND \"expires_at\" > \$4";
         }
         elseif ($this->dialect === 'mysql') {
            $statement = "UPDATE {$table} SET `expires_at` = ?, `updated_at` = ? WHERE `id` = ? AND `expires_at` > ?";
         }
         else {
            $statement = "UPDATE {$table} SET \"expires_at\" = ?, \"updated_at\" = ? WHERE \"id\" = ? AND \"expires_at\" > ?";
         }

         $result = $this->execute($statement, [$expiresAt, $now, $key, $now]);
         if ($result['affected'] > 0) {
            return true;
         }

         // ? MySQL counts changed rows only: confirm live row on same-second touch
         if ($this->dialect === 'mysql') {
            $probe = "SELECT 1 AS alive FROM {$table} WHERE `id` = ? AND `expires_at` > ? LIMIT 1";
            $check = $this->execute($probe, [$key, $now]);

            return $check['rows'] !== [];
         }

         return false;
      }
      catch (Throwable) {
         // ! touch() runs from Session::__destruct() and must never throw
         return false;
      }
   }

   public function destroy (#[SensitiveParameter] string $sessionId): bool
   {
      // ? Invalid ID — nothing to destroy
      if (Envelope::validate($sessionId) === false) {
         return true;
      }

      $key = hash('sha256', $sessionId);
      $table = $this->quoted;

      if ($this->dialect === 'pgsql') {
         $statement = "DELETE FROM {$table} WHERE \"id\" = \$1";
      }
      elseif ($this->dialect === 'mysql') {
         $statement = "DELETE FROM {$table} WHERE `id` = ?";
      }
      else {
         $statement = "DELETE FROM {$table} WHERE \"id\" = ?";
      }

      $this->execute($statement, [$key]);

      // :
      return true;
   }

   public function purge (int $maxLifetime): bool
   {
      try {
         $now = $this->Clock->time;
         $table = $this->quoted;

         if ($this->dialect === 'pgsql') {
            $statement = "DELETE FROM {$table} WHERE \"expires_at\" <= \$1";
         }
         elseif ($this->dialect === 'mysql') {
            $statement = "DELETE FROM {$table} WHERE `expires_at` <= ?";
         }
         else {
            $statement = "DELETE FROM {$table} WHERE \"expires_at\" <= ?";
         }

         $this->execute($statement, [$now]);

         return true;
      }
      catch (Throwable) {
         // ! purge() runs from Session::__destruct() and must never throw
         return false;
      }
   }

   // ---

   /**
    * Resolve this process's own isolated primary `SQL` handle lazily.
    *
    * Built on first use inside the worker (never pre-fork) and rebuilt if the
    * current PID differs from the owner PID after a `pcntl_fork()`.
    */
   private function connect (): SQL
   {
      $PID = getmypid();
      $current = $PID === false ? 0 : $PID;

      if ($this->SQL === null || $this->ownerPID !== $current) {
         $this->SQL = new SQL($this->SQLConfig);
         $this->ownerPID = $current;
      }

      // :
      return $this->SQL;
   }

   /**
    * Execute one primary-pinned SQL statement with bounded transient-lock
    * retry and per-attempt timeout clamped to the shared `$deadline`.
    *
    * @param array<int,mixed> $parameters
    *
    * @return array{rows:array<int,array<string,mixed>>,affected:int}
    */
   private function execute (
      string $statement,
      #[SensitiveParameter] array $parameters = [],
      bool $duplicate = false,
      null|float $deadline = null,
   ): array
   {
      $SQL = $this->connect();
      $deadline ??= microtime(true) + $this->timeout;

      for ($attempt = 1; $attempt <= self::RETRIES; $attempt++) {
         $remaining = $deadline - microtime(true);
         if ($remaining <= 0.0) {
            throw new RuntimeException("Database operation timed out after {$this->timeout} seconds.");
         }

         $attemptTimeout = min($this->timeout, $remaining);
         $Operation = new Operation(null, $statement, $parameters, $attemptTimeout);
         $Operation->sensitive = true;

         try {
            $SQL->Pool->assign($Operation);
            $SQL->await($Operation);

            $Result = $Operation->Result;
            $rows = $Result !== null ? $Result->rows : [];
            $affected = $Result !== null ? $Result->affected : 0;

            return [
               'rows' => $rows,
               'affected' => $affected,
            ];
         }
         catch (RuntimeException $Exception) {
            if ($duplicate && $this->collide($Operation)) {
               return ['rows' => [], 'affected' => 0];
            }

            $remaining = $deadline - microtime(true);
            if ($attempt >= self::RETRIES || $remaining <= 0.0 || $this->detect($Operation, $Exception) === false) {
               throw $Exception;
            }

            $delay = min(random_int(1_000, 10_000) * $attempt, (int) ($remaining * 1_000_000));
            if ($delay > 0) {
               usleep($delay);
            }

            continue;
         }
         finally {
            if ($Operation->finished === false) {
               $SQL->Pool->withdraw($Operation);
            }
            $Operation->parameters = [];
            $Operation->rows = [];
            if ($Operation->Result !== null) {
               $Operation->Result->rows = [];
            }
            $Operation->Connection = null;
            $Operation->Pool = null;
            $Operation->FallbackPool = null;
            $Operation->Protocol = null;
         }
      }

      // @phpstan-ignore deadCode.unreachable
      return ['rows' => [], 'affected' => 0];
   }

   /**
    * Encode session payload as pure ASCII text (AEAD envelope when sealing is
    * enabled, otherwise standard base64).
    */
   private function encode (
      #[SensitiveParameter] string $sessionData,
      #[SensitiveParameter] string $sessionId,
   ): string
   {
      if ($this->Envelope !== null) {
         return $this->Envelope->seal($sessionData, $sessionId);
      }

      // :
      return base64_encode($sessionData);
   }

   /**
    * Decode stored session payload (opens and verifies AEAD envelope when
    * sealing is enabled, otherwise strict base64 decoding).
    */
   private function decode (
      #[SensitiveParameter] string $stored,
      #[SensitiveParameter] string $sessionId,
   ): string|false
   {
      if ($this->Envelope !== null) {
         return $this->Envelope->open($stored, $sessionId);
      }

      // :
      return base64_decode($stored, true);
   }

   /**
    * Quote a validated `[schema.]table` identifier for the active dialect.
    */
   private function quote (string $table): string
   {
      $quote = $this->dialect === 'mysql' ? '`' : '"';
      $parts = explode('.', $table);
      $quoted = array_map(
         static fn (string $segment): string => "{$quote}{$segment}{$quote}",
         $parts
      );

      // :
      return implode('.', $quoted);
   }

   /**
    * Resolve and validate `Session::$lifetime` (>= 1 second).
    *
    * @throws InvalidArgumentException When `Session::$lifetime` is below 1.
    */
   private static function lease (): int
   {
      $lifetime = Session::$lifetime;
      if ($lifetime < 1) {
         throw new InvalidArgumentException(
            "Session: the Database handler needs Session::\$lifetime of at least 1 second ({$lifetime} given)."
         );
      }

      // :
      return $lifetime;
   }

   /**
    * Whether an operation failure is a duplicate-key constraint violation.
    */
   private function collide (Operation $Operation): bool
   {
      // :
      return $Operation->code !== null
         && in_array($Operation->code, self::DUPLICATE_CODES, true);
   }

   /**
    * Whether an operation failure is transient lock/deadlock/busy contention.
    */
   private function detect (Operation $Operation, Throwable $Throwable): bool
   {
      if ($Operation->code !== null && in_array($Operation->code, self::TRANSIENT_CODES, true)) {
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
         || str_contains($message, 'database table is locked');
   }
}
