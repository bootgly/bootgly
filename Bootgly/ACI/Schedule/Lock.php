<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Schedule;


use function rtrim;
use RuntimeException;

use Bootgly\ABI\Context;
use Bootgly\ACI\Locks\Config;
use Bootgly\ACI\Locks\Drivers\File;
use Bootgly\ACI\Locks\Lock as NamedLock;


/**
 * Per-job advisory file lock for overlap prevention.
 *
 * Delegates to `ACI\Locks\Drivers\File` over `Context::locate('schedule/')`
 * keeping the exact `schedule/<safe-id>.lock` filename mapping and inode
 * identity so v1.5 and v1.6 processes exclude each other during rolling upgrades.
 */
final class Lock
{
   // * Data
   /**
    * The lock file path.
    */
   public private(set) string $file;

   // * Metadata
   private NamedLock $Lock;


   /**
    * @throws RuntimeException When the schedule directory cannot be resolved,
    *    fails ancestor/symlink validation, or cannot be created.
    */
   public function __construct (string $id)
   {
      $dir = Context::locate('schedule/');
      if ($dir === '') {
         throw new RuntimeException('Failed to resolve schedule directory: storage directory is not configured.');
      }

      $Config = new Config([
         'driver' => 'file',
         'path' => rtrim($dir, '/'),
         'prefix' => '',
      ]);
      $Driver = new File($Config);
      $Driver->prepare();

      // * Data
      $this->file = $Driver->locate($id);

      // * Metadata
      $this->Lock = new NamedLock($id, $Driver);
   }

   /**
    * Try to acquire an exclusive, non-blocking lock.
    *
    * Returns false when another holder already owns it (overlap).
    *
    * @throws RuntimeException When storage ancestors, schedule directory, or lock file fail validation or cannot be opened.
    */
   public function acquire (): bool
   {
      // :
      return $this->Lock->acquire();
   }

   /**
    * Release the lock, leaving the lock inode in place.
    */
   public function release (): void
   {
      $this->Lock->release();
   }

   /**
    * Check whether this handle currently holds the lock.
    */
   public function check (): bool
   {
      // :
      return $this->Lock->check();
   }
}
