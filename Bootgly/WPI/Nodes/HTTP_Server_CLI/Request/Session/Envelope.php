<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;


use const BOOTGLY_STORAGE_DIR;
use const DIRECTORY_SEPARATOR;
use function array_pop;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function fflush;
use function fopen;
use function fstat;
use function fsync;
use function function_exists;
use function fwrite;
use function getcwd;
use function hash;
use function hash_hmac;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_string;
use function link;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function preg_match;
use function random_bytes;
use function rtrim;
use function str_contains;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function substr;
use function trim;
use function umask;
use function unlink;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Context;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\API\Security\Encrypter;


/**
 * Authenticated session payload sealing and key material loader.
 *
 * Shared by session handlers that protect stored payloads with AES-256-GCM
 * (`Handlers\Cache`, and optionally `Handlers\Database`). Each envelope binds
 * the ciphertext to both the session ID and a per-application context derived
 * from `Context::identify()` and the key material, preventing cross-session
 * and cross-project ciphertext replay.
 */
final class Envelope
{
   use Redactable;


   public const int RECORD_VERSION = 1;

   // * Config
   // ...

   // * Data
   private Encrypter $Encrypter;

   // * Metadata
   public private(set) string $context;


   /**
    * Create a session payload envelope from raw 32-byte key material.
    *
    * When `$scope` is non-empty (e.g. `database:bootgly_sessions`), it is
    * mixed into the derived HMAC context for handler and table domain
    * separation. Leaving `$scope` empty preserves the exact `Handlers\Cache`
    * v1.5 context derivation for backwards-compatible wire format.
    */
   public function __construct (#[SensitiveParameter] string $material, string $scope = '')
   {
      $identity = Context::identify();
      $contextInput = $scope !== ''
         ? "bootgly.session\0{$identity}\0{$scope}"
         : "bootgly.session\0{$identity}";
      $digest = hash_hmac('sha256', $contextInput, $material);

      // * Data
      $this->Encrypter = new Encrypter($material);

      // * Metadata
      $this->context = substr($digest, 0, 32);
   }

   /**
    * Seal one session payload into a portable authenticated `v1.<kid>.<blob>` string.
    */
   public function seal (
      #[SensitiveParameter] string $sessionData,
      #[SensitiveParameter] string $sessionId,
   ): string
   {
      // :
      return $this->Encrypter->encrypt(
         $sessionData,
         "{$this->context}:{$sessionId}",
      );
   }

   /**
    * Open and authenticate one sealed session payload string.
    */
   public function open (
      #[SensitiveParameter] string $sealed,
      #[SensitiveParameter] string $sessionId,
   ): string|false
   {
      $data = $this->Encrypter->decrypt(
         $sealed,
         "{$this->context}:{$sessionId}",
      );

      // :
      return is_string($data) ? $data : false;
   }

   /**
    * Pack one revisioned sealed record for cache-backed session stores.
    *
    * @return array{version:int,revision:string,sealed:string}
    */
   public function pack (
      #[SensitiveParameter] string $sessionData,
      #[SensitiveParameter] string $sessionId,
      string $revision,
   ): array
   {
      // :
      return [
         'version' => self::RECORD_VERSION,
         'revision' => $revision,
         'sealed' => $this->seal($sessionData, $sessionId),
      ];
   }

   /**
    * Unpack one versioned cache session record, retaining legacy ciphertext compatibility.
    */
   public function unpack (
      #[SensitiveParameter] mixed $record,
      #[SensitiveParameter] string $sessionId,
      null|string &$revision = null,
   ): string|false
   {
      $revision = null;
      if (is_string($record)) {
         $sealed = $record;
         $digest = hash('sha256', $sealed);
         $revision = "legacy:{$digest}";
      }
      elseif (
         is_array($record)
         && count($record) === 3
         && ($record['version'] ?? null) === self::RECORD_VERSION
         && is_string($record['revision'] ?? null)
         && preg_match('/^[a-f0-9]{64}$/D', $record['revision']) === 1
         && is_string($record['sealed'] ?? null)
      ) {
         $revision = $record['revision'];
         $sealed = $record['sealed'];
      }
      else {
         return false;
      }

      $data = $this->open($sealed, $sessionId);
      if ($data === false) {
         $revision = null;

         return false;
      }

      // :
      return $data;
   }

   // ---

   /**
    * Validate the canonical lowercase hexadecimal session ID format.
    */
   public static function validate (#[SensitiveParameter] string $sessionId): bool
   {
      // :
      return preg_match('/^[a-f0-9]{32,64}$/D', $sessionId) === 1;
   }

   /**
    * Derive 32-byte key material from an explicit secret string (>= 32 bytes).
    *
    * @throws InvalidArgumentException When the secret is not a string of at least 32 bytes.
    */
   public static function derive (
      #[SensitiveParameter] mixed $secret,
      string $label = 'Session',
   ): string
   {
      // ?
      if (is_string($secret) === false || strlen($secret) < 32) {
         throw new InvalidArgumentException(
            "{$label} secrets must contain at least 32 bytes."
         );
      }

      // :
      return hash('sha256', $secret, true);
   }

   /**
    * Load or atomically create a 32-byte key file using a single `lstat()` check.
    *
    * @throws InvalidArgumentException When the path is empty or contains a NUL byte.
    * @throws RuntimeException When the path, file or any ancestor fails ownership/mode checks.
    */
   public static function load (string $path, string $label = 'Session'): string
   {
      // ?
      if ($path === '' || str_contains($path, "\0")) {
         throw new InvalidArgumentException(
            "{$label} key paths must be non-empty and contain no NUL bytes."
         );
      }

      // ! One look at the path: two checks (a file? then: anything?) let a
      //   concurrent worker publish the key between them, refusing a key that
      //   is a regular file by then.
      $state = @lstat($path);
      // ?: No key yet — create it (a worker that loses the publication race
      //    imports the winner's)
      if ($state === false) {
         return self::create($path, $label);
      }
      $type = (int) $state['mode'] & 0170000;
      if ($type === 0120000) {
         throw new RuntimeException("{$label} key path must not be a symbolic link.");
      }
      if ($type !== 0100000) {
         throw new RuntimeException("{$label} key path must be a regular file.");
      }

      // :
      return self::import($path, $label);
   }

   /**
    * Atomically create a 32-byte owner-only key file without exposing partial contents.
    */
   public static function create (string $path, string $label = 'Session'): string
   {
      self::establish(dirname($path), $label);

      $material = random_bytes(32);
      $encoded = base64_encode($material);
      $suffix = bin2hex(random_bytes(16));
      $temporary = "{$path}.tmp.{$suffix}";
      $mask = umask(0077);
      try {
         $Handle = @fopen($temporary, 'x+b');
      }
      finally {
         umask($mask);
      }
      if ($Handle === false) {
         throw new RuntimeException("Failed to create a temporary {$label} key.");
      }

      $persisted = false;
      try {
         $persisted = @chmod($temporary, 0600) === true
            && @fwrite($Handle, $encoded) === strlen($encoded)
            && @fflush($Handle) === true
            && (function_exists('fsync') === false || @fsync($Handle) === true);
      }
      finally {
         @fclose($Handle);
      }
      if ($persisted === false) {
         @unlink($temporary);
         throw new RuntimeException("Failed to persist the {$label} key.");
      }

      // ! link() publishes a complete inode only when the destination is
      //   absent. Concurrent workers that lose this race import the winner.
      $published = @link($temporary, $path);
      @unlink($temporary);
      if ($published === false && is_file($path) === false) {
         throw new RuntimeException("Failed to publish the {$label} key atomically.");
      }

      // :
      return self::import($path, $label);
   }

   /**
    * Import a complete owner-only key file and reject unsafe metadata.
    */
   public static function import (string $path, string $label = 'Session'): string
   {
      clearstatcache(true, $path);
      if (is_link($path)) {
         throw new RuntimeException("{$label} key path must not be a symbolic link.");
      }
      if (Context::prepare(dirname($path), create: false) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("{$label} key path ancestor is unsafe: {$reason}");
      }
      self::inspect(dirname($path), existing: true, ancestors: true, label: $label);
      self::secure(dirname($path), created: false, label: $label);

      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;
      // ! Pre-open lstat refuses FIFOs, symlinks, devices and hardlinks BEFORE
      //   open(O_RDONLY) so a named pipe at `$path` can never block the worker.
      $before = @lstat($path);
      if (
         is_array($before) === false
         || ((int) $before['mode'] & 0170000) !== 0100000
         || (int) $before['nlink'] !== 1
         || ((int) $before['mode'] & 0777) !== 0600
         || ($EUID !== null && (int) $before['uid'] !== $EUID)
      ) {
         throw new RuntimeException("{$label} key file has unsafe metadata.");
      }

      $Handle = @fopen($path, 'rb');
      if ($Handle === false) {
         throw new RuntimeException("{$label} key file is invalid.");
      }

      try {
         $state = @fstat($Handle);
         if (
            is_array($state) === false
            || ((int) $state['mode'] & 0170000) !== 0100000
            || (int) $state['nlink'] !== 1
            || ((int) $state['mode'] & 0777) !== 0600
            || ($EUID !== null && (int) $state['uid'] !== $EUID)
            || (int) $state['dev'] !== (int) $before['dev']
            || (int) $state['ino'] !== (int) $before['ino']
         ) {
            throw new RuntimeException("{$label} key file has unsafe metadata.");
         }

         $encoded = @stream_get_contents($Handle, 128);
      }
      finally {
         @fclose($Handle);
      }

      if (is_string($encoded) === false || strlen($encoded) >= 128) {
         throw new RuntimeException("{$label} key file is invalid.");
      }
      $material = base64_decode(trim($encoded), true);
      if (is_string($material) === false || strlen($material) !== 32) {
         throw new RuntimeException("{$label} key file is invalid.");
      }

      // :
      return $material;
   }

   /**
    * Create the owner-only key directory when absent, and validate it and its
    * ancestors for this process — never through a link.
    */
   public static function establish (string $directory, string $label = 'Session'): void
   {
      if (is_link($directory)) {
         throw new RuntimeException("{$label} key directory must not be a symbolic link.");
      }
      if (Context::prepare($directory, create: false) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("Failed to prepare the {$label} key directory: {$reason}");
      }
      // ? Refuse symlinked, non-directory or replaceable existing ancestors
      //   BEFORE creating any project or key directories so unsafe ancestors
      //   above kit storage or custom parents fail closed without mutating disk.
      $directory = self::inspect($directory, ancestors: true, label: $label);
      if (Context::prepare($directory) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("Failed to prepare the {$label} key directory: {$reason}");
      }
      $created = false;
      if (is_dir($directory) === false) {
         $mask = umask(0077);
         try {
            $created = @mkdir($directory, 0700, true);
         }
         finally {
            umask($mask);
         }
         if ($created === false && is_dir($directory) === false) {
            throw new RuntimeException("Failed to create the {$label} key directory.");
         }
      }
      self::secure($directory, $created, $label);
   }

   /**
    * Refuse symlinked or non-directory intermediate ancestors under kit storage,
    * and (when `$ancestors` is `true`) refuse symlinked, non-directory or
    * replaceable existing ancestors anywhere along the normalized target path
    * (including any directory popped by `..`), returning the normalized path.
    */
   public static function inspect (
      string $path,
      bool $existing = false,
      bool $ancestors = false,
      string $label = 'Session',
   ): string
   {
      // ! Resolve relative paths against cwd and canonicalize kit storage
      $candidate = $path;
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            throw new RuntimeException("{$label} store directory `{$path}` could not be resolved.");
         }
         $trimmedCwd = rtrim($cwd, DIRECTORY_SEPARATOR);
         $candidate = "{$trimmedCwd}" . DIRECTORY_SEPARATOR . $candidate;
      }

      $storage = '';
      $prefix = '';
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         [$storage] = self::normalize(BOOTGLY_STORAGE_DIR);
         if ($storage !== '') {
            $prefix = $storage === DIRECTORY_SEPARATOR
               ? DIRECTORY_SEPARATOR
               : "{$storage}" . DIRECTORY_SEPARATOR;
         }
      }

      [$normalized, $traversed, $touchedStorage, $popped] = self::normalize(
         $candidate,
         $storage,
         $prefix
      );
      if ($normalized === '' || ($traversed === true && $touchedStorage === true)) {
         throw new RuntimeException("{$label} store directory `{$path}` contains an invalid path component.");
      }

      $EUID = null;
      $rootUID = 0;
      if ($ancestors === true) {
         $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;
         $rootState = @lstat(DIRECTORY_SEPARATOR);
         $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;
      }

      // ? A `..` segment over a symlink, non-directory or replaceable directory
      //   changes kernel resolution relative to lexical normalization — refuse
      //   before creating any directory or importing a key.
      foreach ($popped as $traversedPrefix) {
         $traversedState = @lstat($traversedPrefix);
         if (is_array($traversedState) === false) {
            throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$traversedPrefix}`.");
         }
         $traversedMode = (int) $traversedState['mode'];
         $traversedType = $traversedMode & 0170000;
         if ($traversedType === 0120000) {
            throw new RuntimeException("{$label} store directory `{$path}` has a symbolic link ancestor `{$traversedPrefix}`.");
         }
         if ($traversedType !== 0040000) {
            throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$traversedPrefix}`.");
         }
         if ($ancestors === true) {
            $traversedOwner = (int) $traversedState['uid'];
            if (
               ($EUID !== null && $traversedOwner !== 0 && $traversedOwner !== $rootUID && $traversedOwner !== $EUID)
               || (($traversedMode & 0022) !== 0 && ($traversedMode & 01000) === 0)
            ) {
               throw new RuntimeException("{$label} key path ancestor is replaceable.");
            }
         }
      }

      // @ Kit storage root and intermediate segments beneath it
      if (
         $storage !== ''
         && ($normalized === $storage || str_starts_with($normalized, $prefix) === true)
      ) {
         if ($storage !== DIRECTORY_SEPARATOR) {
            $storageState = @lstat($storage);
            if (is_array($storageState) === true) {
               $storageType = (int) $storageState['mode'] & 0170000;
               if ($storageType === 0120000) {
                  throw new RuntimeException("{$label} store directory `{$path}` has a symbolic link ancestor `{$storage}`.");
               }
               if ($storageType !== 0040000) {
                  throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$storage}`.");
               }
            }
            elseif ($existing === true) {
               throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$storage}`.");
            }
         }

         if ($normalized !== $storage) {
            $relative = substr($normalized, strlen($prefix));
            $segments = explode(DIRECTORY_SEPARATOR, $relative);
            array_pop($segments);
            $walk = $storage === DIRECTORY_SEPARATOR ? '' : $storage;
            foreach ($segments as $segment) {
               $walk = "{$walk}" . DIRECTORY_SEPARATOR . $segment;
               $ancestorState = @lstat($walk);
               if (is_array($ancestorState) === false) {
                  if ($existing === true) {
                     throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$walk}`.");
                  }
                  continue;
               }
               $ancestorType = (int) $ancestorState['mode'] & 0170000;
               if ($ancestorType === 0120000) {
                  throw new RuntimeException("{$label} store directory `{$path}` has a symbolic link ancestor `{$walk}`.");
               }
               if ($ancestorType !== 0040000) {
                  throw new RuntimeException("{$label} store directory `{$path}` has an unsafe ancestor `{$walk}`.");
               }
            }
         }
      }

      // ?: For key-directory creation and import, also validate every existing
      //    ancestor along the normalized path BEFORE `mkdir()`.
      if ($ancestors === false) {
         return $normalized;
      }

      $cursor = $normalized;
      while (true) {
         $state = @lstat($cursor);
         if (is_array($state) === false) {
            if ($existing === true) {
               throw new RuntimeException("{$label} key path ancestor is unsafe.");
            }
         }
         else {
            $mode = (int) $state['mode'];
            $type = $mode & 0170000;
            if ($cursor === $normalized) {
               if ($type === 0120000) {
                  throw new RuntimeException("{$label} key directory must not be a symbolic link.");
               }
               if ($type !== 0040000) {
                  throw new RuntimeException("{$label} key directory has unsafe metadata.");
               }
            }
            else {
               if ($type === 0120000) {
                  throw new RuntimeException("{$label} key directory `{$path}` has a symbolic link ancestor `{$cursor}`.");
               }
               if ($type !== 0040000) {
                  throw new RuntimeException("{$label} key path ancestor is unsafe.");
               }

               $owner = (int) $state['uid'];
               if (
                  ($EUID !== null && $owner !== 0 && $owner !== $rootUID && $owner !== $EUID)
                  || (($mode & 0022) !== 0 && ($mode & 01000) === 0)
               ) {
                  throw new RuntimeException("{$label} key path ancestor is replaceable.");
               }
            }
         }

         if ($cursor === DIRECTORY_SEPARATOR) {
            break;
         }

         $parent = dirname($cursor);
         if ($parent === $cursor) {
            break;
         }

         $cursor = $parent;
      }

      // :
      return $normalized;
   }

   /**
    * Validate the key directory and its ancestor chain without mutating a
    * caller-owned directory.
    */
   public static function secure (
      string $directory,
      bool $created = false,
      string $label = 'Session',
   ): void
   {
      if (is_link($directory)) {
         throw new RuntimeException("{$label} key directory must not be a symbolic link.");
      }

      // ! Resolve relative paths against cwd and normalize before walking
      //   ancestors so relative key paths always inspect every ancestor up to `/`.
      $candidate = $directory;
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            throw new RuntimeException("{$label} key path ancestor is unsafe.");
         }
         $trimmedCwd = rtrim($cwd, DIRECTORY_SEPARATOR);
         $candidate = "{$trimmedCwd}" . DIRECTORY_SEPARATOR . $candidate;
      }
      [$normalized, , , $popped] = self::normalize($candidate);
      if ($normalized === '') {
         throw new RuntimeException("{$label} key directory has unsafe metadata.");
      }

      if (is_link($normalized)) {
         throw new RuntimeException("{$label} key directory must not be a symbolic link.");
      }
      if ($created && @chmod($normalized, 0700) === false) {
         throw new RuntimeException("Failed to protect the {$label} key directory.");
      }

      $state = @lstat($normalized);
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;
      if (
         is_array($state) === false
         || ((int) $state['mode'] & 0170000) !== 0040000
         || ((int) $state['mode'] & 0022) !== 0
         || (
            $EUID !== null
            && (int) $state['uid'] !== $EUID
            && (int) $state['uid'] !== 0
         )
      ) {
         throw new RuntimeException("{$label} key directory has unsafe metadata.");
      }

      // ---

      // @ Walk the ancestors too. Key creation and import perform separate
      //   pathname-based lstat/link/read operations, so a replaceable ancestor
      //   lets another local UID swap a component between them.
      $rootState = @lstat(DIRECTORY_SEPARATOR);
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;

      // ? Also validate any absolute prefix popped by `..` in `$directory`
      foreach ($popped as $traversedPrefix) {
         $traversedState = @lstat($traversedPrefix);
         if (
            is_array($traversedState) === false
            || ((int) $traversedState['mode'] & 0170000) !== 0040000
         ) {
            throw new RuntimeException("{$label} key path ancestor is unsafe.");
         }

         $traversedMode = (int) $traversedState['mode'];
         $traversedOwner = (int) $traversedState['uid'];
         if (
            ($EUID !== null && $traversedOwner !== 0 && $traversedOwner !== $rootUID && $traversedOwner !== $EUID)
            || (($traversedMode & 0022) !== 0 && ($traversedMode & 01000) === 0)
         ) {
            throw new RuntimeException("{$label} key path ancestor is replaceable.");
         }
      }

      if ($normalized === DIRECTORY_SEPARATOR) {
         return;
      }

      $ancestor = dirname($normalized);
      while (true) {
         $state = @lstat($ancestor);
         if (
            is_array($state) === false
            || ((int) $state['mode'] & 0170000) !== 0040000
         ) {
            throw new RuntimeException("{$label} key path ancestor is unsafe.");
         }

         $mode = (int) $state['mode'];
         $owner = (int) $state['uid'];
         if (
            ($EUID !== null && $owner !== 0 && $owner !== $rootUID && $owner !== $EUID)
            || (($mode & 0022) !== 0 && ($mode & 01000) === 0)
         ) {
            throw new RuntimeException("{$label} key path ancestor is replaceable.");
         }

         if ($ancestor === DIRECTORY_SEPARATOR) {
            break;
         }

         $parent = dirname($ancestor);
         if ($parent === $ancestor) {
            break;
         }

         $ancestor = $parent;
      }
   }

   /**
    * Lexically normalize a POSIX path without touching the filesystem,
    * collapsing repeated `/` and `.` segments, resolving `..`, tracking
    * whether any prefix touched `$storage`, and recording any absolute prefix
    * popped by `..`.
    *
    * @return array{0:string,1:bool,2:bool,3:array<int,string>}
    */
   private static function normalize (
      string $path,
      string $storage = '',
      string $storagePrefix = ''
   ): array
   {
      if ($path === '') {
         return ['', false, false, []];
      }

      $absolute = str_starts_with($path, DIRECTORY_SEPARATOR);
      $parts = [];
      $popped = [];
      $traversed = false;
      $touchedStorage = $storage === DIRECTORY_SEPARATOR && $absolute === true;

      $matchesStorage = static function () use (
         &$parts,
         $absolute,
         $storage,
         $storagePrefix
      ): bool {
         if ($storage === '') {
            return false;
         }
         $joined = implode(DIRECTORY_SEPARATOR, $parts);
         $current = ($absolute ? DIRECTORY_SEPARATOR : '') . $joined;
         if ($absolute && $current === '') {
            $current = DIRECTORY_SEPARATOR;
         }

         return $current === $storage
            || str_starts_with($current . DIRECTORY_SEPARATOR, $storagePrefix) === true;
      };

      foreach (explode(DIRECTORY_SEPARATOR, $path) as $segment) {
         if ($segment === '' || $segment === '.') {
            continue;
         }
         if ($segment === '..') {
            $traversed = true;
            if ($touchedStorage === false && $matchesStorage() === true) {
               $touchedStorage = true;
            }
            if ($parts !== [] && $parts[count($parts) - 1] !== '..') {
               if ($absolute === true) {
                  $popped[] = DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $parts);
               }
               array_pop($parts);
            }
            elseif ($absolute === false) {
               $parts[] = '..';
            }
            if ($touchedStorage === false && $matchesStorage() === true) {
               $touchedStorage = true;
            }

            continue;
         }
         $parts[] = $segment;
         if ($touchedStorage === false && $matchesStorage() === true) {
            $touchedStorage = true;
         }
      }

      $joined = implode(DIRECTORY_SEPARATOR, $parts);
      $normalized = ($absolute ? DIRECTORY_SEPARATOR : '') . $joined;
      if ($absolute && $normalized === '') {
         $normalized = DIRECTORY_SEPARATOR;
      }
      if ($touchedStorage === false && $matchesStorage() === true) {
         $touchedStorage = true;
      }

      // :
      return [$normalized, $traversed, $touchedStorage, $popped];
   }
}
