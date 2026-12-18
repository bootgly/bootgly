<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Storage;


use const BOOTGLY_STORAGE_DIR;
use function defined;
use function is_array;
use function is_string;
use function rtrim;
use function sys_get_temp_dir;
use SensitiveParameter;

use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * ABI-native storage configuration.
 *
 * Mirrors the array-driven, constant-defaulted shape used across Bootgly. A
 * storage layer is built from named disks; each disk names a driver type plus
 * its options (e.g. the filesystem root used by the local driver).
 */
class Config
{
   use Redactable;


   public const string DEFAULT_DISK = 'local';

   // * Config
   /**
    * Name of the disk used when no disk is named.
    */
   public string $default;
   /**
    * Disk definitions keyed by disk name; each is `['driver' => type, ...options]`.
    * A debug dump shows every `secret` and `token` option masked.
    *
    * @var array<string,array<string,mixed>>
    */
   #[Secret(['secret', 'token'])]
   public array $disks;


   /**
    * Create a configuration value.
    *
    * @param array<string,mixed> $config
    */
   public function __construct (#[SensitiveParameter] array $config = [])
   {
      $default = $config['default'] ?? self::DEFAULT_DISK;
      /** @var array<string,array<string,mixed>> $disks */
      $disks = isset($config['disks']) && is_array($config['disks'])
         ? $config['disks']
         : [
            'local' => ['driver' => 'local', 'root' => self::locate()],
            'memory' => ['driver' => 'memory'],
         ];

      // * Config
      $this->default = is_string($default) ? $default : self::DEFAULT_DISK;
      $this->disks = $disks;
   }

   /**
    * Locate the default local-disk root directory.
    */
   private static function locate (): string
   {
      $project = Context::$project;

      // ?: Project-local storage root takes precedence over BOOTGLY_STORAGE_DIR
      if ($project !== '' && Context::$root !== '') {
         return rtrim(Context::locate('files'), '/');
      }

      // ?: Inside a booted Bootgly working dir
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         return $project !== ''
            ? rtrim(Context::locate('files'), '/')
            : rtrim(BOOTGLY_STORAGE_DIR, '/');
      }

      // :
      $temporary = sys_get_temp_dir();

      return $project !== ''
         ? "{$temporary}/bootgly-storage/projects/{$project}/files"
         : "{$temporary}/bootgly-storage";
   }
}
