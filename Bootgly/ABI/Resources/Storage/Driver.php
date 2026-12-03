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


use function rtrim;
use Closure;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * Storage driver contract.
 *
 * Concrete drivers (Local, Memory, ...) implement one backend each. Every path
 * arriving here is disk-relative; the driver resolves it against its own root
 * and is responsible for keeping access jailed inside that root.
 */
abstract class Driver
{
   use Redactable;


   // * Config
   public private(set) string $root;

   // * Data
   /**
    * The disk options — a debug dump shows every `secret` and `token` one masked.
    *
    * @var array<string,mixed>
    */
   #[Secret(['secret', 'token'])]
   protected array $options;

   // * Metadata
   /**
    * Human-readable reason for the last failed operation (valid right after a `false`
    * return, or an empty list from `list()`). A path a driver cannot name — one carrying
    * a NUL byte, say — fails through the same channel. Exposed so a higher layer can log
    * it — ABI drivers cannot depend on the ACI logger (forward-only layering), so
    * failures are surfaced here instead.
    *
    * One per disk: every Fiber that uses the disk writes the same `$error`, so code that shares
    * a disk across Fibers reads the outcome of its own call from the return value, or from a
    * driver's per-Fiber failure where it has one (`$Failure` on S3).
    */
   public protected(set) string $error = '';


   /**
    * Build a driver bound to one disk root.
    *
    * @param array<string,mixed> $options Sensitive: a remote disk's credentials.
    */
   public function __construct (string $root, #[SensitiveParameter] array $options = [])
   {
      // * Config
      // ? Normalize a trailing slash so drivers build clean paths (keep bare "/")
      $this->root = $root === '/' ? '/' : rtrim($root, '/');

      // * Data
      $this->options = $options;
   }

   /**
    * Upload to a path from a readable stream, creating parent directories as needed.
    *
    * @param resource $source
    * @param array<string,mixed> $options Driver-specific write options (e.g. S3 `type`, `meta`).
    */
   abstract public function write (string $path, $source, array $options = []): bool;
   /**
    * Download a path into a writable stream; false when it is missing or unreadable.
    *
    * @param resource $sink
    */
   abstract public function read (string $path, $sink): bool;
   /**
    * Remove one file; returns true when the path no longer exists (false, with the reason
    * on `$error`, for a path the driver refuses).
    */
   abstract public function delete (string $path): bool;
   /**
    * Whether a file or directory exists at the path.
    */
   abstract public function check (string $path): bool;
   /**
    * List file paths (disk-relative) under a directory.
    *
    * @return array<int,string>
    */
   abstract public function list (string $path = '', bool $recursive = false): array;
   /**
    * Copy a file from one path to another within the disk.
    */
   abstract public function copy (string $from, string $to): bool;
   /**
    * Move (rename) a file from one path to another within the disk.
    */
   abstract public function move (string $from, string $to): bool;
   /**
    * File size in bytes; false when the path is missing.
    */
   abstract public function measure (string $path): int|false;
   /**
    * File metadata (`size` in bytes, `modified` Unix mtime); false when missing. A driver
    * that knows more about the object adds it: S3 gives its `type` (Content-Type), `etag` and
    * `meta` (`x-amz-meta-*` map).
    *
    * @return array{size:int,modified:int,type?:string,etag?:string,meta?:array<array-key,string>}|false
    */
   abstract public function inspect (string $path): array|false;
   /**
    * Create a directory (recursively); returns true when it exists inside the disk
    * afterwards.
    */
   abstract public function make (string $path): bool;
   /**
    * Remove every entry under a directory, keeping the directory itself.
    */
   abstract public function clear (string $path = ''): bool;

   /**
    * Run `$Work` — code that may call this disk again, such as the listeners of a Storage event —
    * and give the disk back the outcome of the call made before it: `$error` reads after `$Work`
    * what it read before, whatever the calls inside `$Work` left. The calls inside `$Work` read
    * their own outcome while it runs.
    *
    * `$error` is shared by every Fiber on the disk: when `$Work` suspends its Fiber and another
    * Fiber fails a call meanwhile, the restore puts back the earlier text over it — the return
    * value and a per-Fiber failure (`$Failure` on S3) stay each Fiber's own.
    *
    * @param Closure(): mixed $Work
    */
   public function preserve (Closure $Work): void
   {
      $error = $this->error;

      // @
      try {
         $Work();
      }
      finally {
         $this->error = $error;
      }
   }

   /**
    * Record the reason for a failed operation and return the bool failure value, so a
    * caller can read `$error` (and a higher layer log it) right after a `false` return.
    */
   protected function fail (string $message): false
   {
      $this->error = $message;

      // :
      return false;
   }
}
