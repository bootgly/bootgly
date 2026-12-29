<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Locks;


use function defined;
use function function_exists;
use function is_scalar;
use function posix_geteuid;
use function rtrim;
use function sys_get_temp_dir;
use Closure;
use SensitiveParameter;

use Bootgly\ABI\Context;


/**
 * Named-lock configuration.
 *
 * Array-driven and constant-defaulted, mirroring `ACI\Queues\Config`:
 * - `driver`: `'file'` (default) or `'database'`.
 * - `path`: base directory used by the File driver (project-scoped by default).
 * - `prefix`: namespace prefix used by the Database driver (project-scoped by default).
 * - `dialect`: database dialect for the Database driver (`'pgsql'` or `'mysql'`).
 * - `runner`: statement runner Closure pinned to a dedicated primary session:
 *   `Closure(string $SQL, array<int,mixed> $parameters): array{rows: array<int,array<string,mixed>>, affected: int}`.
 */
class Config
{
   public const string DEFAULT_DRIVER = 'file';
   public const string DEFAULT_PREFIX = '';
   public const string DEFAULT_DIALECT = 'pgsql';

   // * Config
   public string $driver;
   public string $prefix;
   /**
    * Base directory used by the File driver.
    */
   public string $path;
   /**
    * SQL dialect used by the Database driver (`'pgsql'` or `'mysql'`).
    */
   public string $dialect;
   /**
    * Primary-pinned statement runner used by the Database driver.
    *
    * @var null|Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int}
    */
   public null|Closure $Runner;


   /**
    * @param array<string,mixed> $config
    */
   public function __construct (#[SensitiveParameter] array $config = [])
   {
      $defaultPrefix = Context::qualify(self::DEFAULT_PREFIX);
      $driver = $config['driver'] ?? self::DEFAULT_DRIVER;
      $prefix = $config['prefix'] ?? $defaultPrefix;
      $path = $config['path'] ?? self::locate();
      $dialect = $config['dialect'] ?? self::DEFAULT_DIALECT;
      $Runner = $config['runner'] ?? null;

      // * Config
      $this->driver = is_scalar($driver) ? (string) $driver : self::DEFAULT_DRIVER;
      $this->prefix = is_scalar($prefix) ? (string) $prefix : $defaultPrefix;
      $this->path = rtrim(is_scalar($path) ? (string) $path : self::locate(), '/');
      $this->dialect = is_scalar($dialect) ? (string) $dialect : self::DEFAULT_DIALECT;
      /** @var null|Closure(string,array<int,mixed>):array{rows:array<int,array<string,mixed>>,affected:int} $Runner */
      $this->Runner = $Runner instanceof Closure ? $Runner : null;
   }

   /**
    * Locate the default locks directory, isolated per mounted project when applicable.
    */
   private static function locate (): string
   {
      // ?: Inside a booted Bootgly working dir
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         return rtrim(Context::locate('locks'), '/');
      }

      // :
      $temp = rtrim(sys_get_temp_dir(), '/');
      $uid = function_exists('posix_geteuid') === true ? '-' . posix_geteuid() : '';
      $project = Context::$project;

      return $project !== ''
         ? "{$temp}/bootgly-locks{$uid}/{$project}"
         : "{$temp}/bootgly-locks{$uid}";
   }
}
