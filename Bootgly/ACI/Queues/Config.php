<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use function defined;
use function is_bool;
use function is_scalar;
use function rtrim;
use function sys_get_temp_dir;
use Closure;
use SensitiveParameter;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ACI\Queues\Backoffs;


/**
 * Queue configuration.
 *
 * Array-driven and constant-defaulted, matching the shape used across Bootgly
 * (mirrors `ABI\Resources\Cache\Config`). A queue can be built from a plain
 * config array or a prepared Config value.
 *
 * The Redis password stays out of debug output: a dump (`var_dump`,
 * `print_r`, `Dumper`) masks it, and a stack trace never shows the config
 * array the constructor receives.
 */
class Config
{
   use Redactable;


   public const string DEFAULT_DRIVER = 'file';
   public const string DEFAULT_DIALECT = 'pgsql';
   public const string DEFAULT_TABLE = 'bootgly_jobs';
   public const string DEFAULT_PREFIX = '';
   public const int DEFAULT_ATTEMPTS = 3;
   public const int DEFAULT_BASE = 10;
   public const int DEFAULT_VISIBILITY = 60;
   public const string DEFAULT_HOST = '127.0.0.1';
   public const int DEFAULT_PORT = 6379;
   public const string DEFAULT_PASSWORD = '';
   public const int DEFAULT_DATABASE = 0;
   public const float DEFAULT_TIMEOUT = 5.0;
   public const bool DEFAULT_SECURE = false;
   public const bool DEFAULT_PERSISTENT = false;
   public const bool DEFAULT_DURABLE = false;

   // * Config
   public string $driver;
   /**
    * SQL dialect used by the Database driver (`pgsql`, `mysql`, `sqlite`).
    */
   public string $dialect;
   /**
    * Table name used by the Database driver.
    */
   public string $table;
   public string $prefix;
   /**
    * Base directory used by the File driver.
    */
   public string $path;
   /**
    * Whether the File driver fsyncs job files and parent directories on write (`true` = crash-durable).
    */
   public private(set) bool $durable;
   /**
    * Maximum attempts before a job is buried (dead-lettered).
    */
   public int $attempts;
   /**
    * Retry backoff policy.
    */
   public Backoffs $backoff;
   /**
    * Backoff base delay in seconds.
    */
   public int $base;
   /**
    * Reserved-job visibility timeout in seconds (reaper releases stale claims).
    */
   public int $visibility;
   /**
    * Redis server host.
    */
   public string $host;
   /**
    * Redis server port.
    */
   public int $port;
   /**
    * Redis AUTH password ('' disables AUTH; masked in debug dumps).
    */
   #[Secret]
   public string $password;
   /**
    * Redis logical database index.
    */
   public int $database;
   /**
    * Redis connect/read timeout in seconds.
    */
   public float $timeout;
   /**
    * Whether the Redis connection uses TLS.
    */
   public bool $secure;
   /**
    * Whether the Redis connection is persistent across requests/processes.
    */
   public bool $persistent;
   /**
    * Query runner used by the Database driver:
    * `Closure(string $SQL, array<int,mixed> $parameters): array{rows: array<int,array<string,mixed>>, affected: int}`.
    *
    * @var null|Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int}
    */
   public null|Closure $Runner;
   /**
    * The clock job timestamps are read from — the `clock` option (a `Clock`,
    * such as the test double `Bootgly\ACI\Tests\Doubles\Fake\Clock`), or the
    * system Clock. Drivers read its `$time` (whole Unix seconds).
    *
    * Assigning a Clock clears the legacy `$clock`: it no longer describes
    * what the drivers read.
    */
   public Clock $Clock {
      set {
         $this->Clock = $value;
         $this->Closure = null;
      }
   }
   /**
    * The legacy closure given as the `clock` option (or assigned here), or
    * null once `$Clock` is assigned. Assigning one (or null) still replaces
    * `$Clock` (an adapter of it, or the system Clock).
    *
    * @deprecated 1.1.0 Use `$Clock`; a closure is wrapped into it. Removed in
    *    2.0.0.
    */
   public null|Closure $clock {
      get => $this->Closure;
      set {
         // ! `$Clock` first: assigning it clears the closure kept below
         $this->Clock = $value === null ? new Clock : Clock::adapt($value);
         $this->Closure = $value;
      }
   }

   // * Data
   /**
    * The legacy closure `$clock` reads: kept apart so assigning `$Clock`
    * can clear it.
    */
   private null|Closure $Closure = null;


   /**
    * @param array<string,mixed> $config The options (`password` included) — never shown in a stack trace.
    */
   public function __construct (#[SensitiveParameter] array $config = [])
   {
      $defaultPrefix = Context::qualify(self::DEFAULT_PREFIX);
      $driver = $config['driver'] ?? self::DEFAULT_DRIVER;
      $dialect = $config['dialect'] ?? self::DEFAULT_DIALECT;
      $table = $config['table'] ?? self::DEFAULT_TABLE;
      $prefix = $config['prefix'] ?? $defaultPrefix;
      $path = $config['path'] ?? self::locate();
      $durable = $config['durable'] ?? self::DEFAULT_DURABLE;
      $attempts = $config['attempts'] ?? self::DEFAULT_ATTEMPTS;
      $backoff = $config['backoff'] ?? Backoffs::Exponential;
      $base = $config['base'] ?? self::DEFAULT_BASE;
      $visibility = $config['visibility'] ?? self::DEFAULT_VISIBILITY;
      $host = $config['host'] ?? self::DEFAULT_HOST;
      $port = $config['port'] ?? self::DEFAULT_PORT;
      $password = $config['password'] ?? self::DEFAULT_PASSWORD;
      $database = $config['database'] ?? self::DEFAULT_DATABASE;
      $timeout = $config['timeout'] ?? self::DEFAULT_TIMEOUT;
      $secure = $config['secure'] ?? self::DEFAULT_SECURE;
      $persistent = $config['persistent'] ?? self::DEFAULT_PERSISTENT;
      $Runner = $config['runner'] ?? null;
      $clock = $config['clock'] ?? null;

      // * Config
      $this->driver = is_scalar($driver) ? (string) $driver : self::DEFAULT_DRIVER;
      $this->dialect = is_scalar($dialect) ? (string) $dialect : self::DEFAULT_DIALECT;
      $this->table = is_scalar($table) ? (string) $table : self::DEFAULT_TABLE;
      $this->prefix = is_scalar($prefix) ? (string) $prefix : $defaultPrefix;
      $this->path = rtrim(is_scalar($path) ? (string) $path : self::locate(), '/');
      $this->durable = is_bool($durable) ? $durable : self::DEFAULT_DURABLE;
      $this->attempts = is_scalar($attempts) ? (int) $attempts : self::DEFAULT_ATTEMPTS;
      $this->backoff = $backoff instanceof Backoffs ? $backoff : Backoffs::Exponential;
      $this->base = is_scalar($base) ? (int) $base : self::DEFAULT_BASE;
      $this->visibility = is_scalar($visibility) ? (int) $visibility : self::DEFAULT_VISIBILITY;
      $this->host = is_scalar($host) ? (string) $host : self::DEFAULT_HOST;
      $this->port = is_scalar($port) ? (int) $port : self::DEFAULT_PORT;
      $this->password = is_scalar($password) ? (string) $password : self::DEFAULT_PASSWORD;
      $this->database = is_scalar($database) ? (int) $database : self::DEFAULT_DATABASE;
      $this->timeout = is_scalar($timeout) ? (float) $timeout : self::DEFAULT_TIMEOUT;
      $this->secure = is_bool($secure) ? $secure : self::DEFAULT_SECURE;
      $this->persistent = is_bool($persistent) ? $persistent : self::DEFAULT_PERSISTENT;
      /** @var null|Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int} $Runner */
      $this->Runner = $Runner instanceof Closure ? $Runner : null;
      // ! The `clock` option: a Clock, or (deprecated since 1.1.0, removed in
      //   2.0.0) a closure returning a Unix timestamp, read through `Clock::adapt()`
      //   as `(int) $clock()` — the reading it always had
      $this->clock = $clock instanceof Closure ? $clock : null;
      if ($clock instanceof Clock) {
         $this->Clock = $clock;
      }
   }

   /**
    * Locate the default queue directory, isolated per mounted project when applicable.
    */
   private static function locate (): string
   {
      // ?: Inside a booted Bootgly working dir
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         return rtrim(Context::locate('queues'), '/');
      }

      // :
      $temp = rtrim(sys_get_temp_dir(), '/');
      $project = Context::$project;

      return $project !== ''
         ? "{$temp}/bootgly-queues/{$project}"
         : "{$temp}/bootgly-queues";
   }
}
