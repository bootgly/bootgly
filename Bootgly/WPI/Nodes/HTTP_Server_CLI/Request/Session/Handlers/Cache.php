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


use const BOOTGLY_STORAGE_DIR;
use const DIRECTORY_SEPARATOR;
use function array_pop;
use function base64_decode;
use function base64_encode;
use function bin2hex;
use function chmod;
use function count;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function fflush;
use function file_get_contents;
use function fopen;
use function fsync;
use function function_exists;
use function fwrite;
use function getcwd;
use function hash;
use function hash_equals;
use function hash_hmac;
use function implode;
use function is_array;
use function is_dir;
use function is_file;
use function is_link;
use function is_scalar;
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
use function strlen;
use function substr;
use function trim;
use function umask;
use function unlink;
use function unpack;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache as CacheResource;
use Bootgly\API\Security\Encrypter;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Committing;


/**
 * Cache-backed session handler.
 *
 * Stores sessions in any `ABI\Resources\Cache` backend: `file` (default),
 * for single-host multi-worker servers, `redis` for multi-host fleets, or
 * `apcu`/`file` where their scopes fit. Expiry is native — every write sets
 * the entry TTL to `Session::$lifetime`, so reads never return stale data
 * and purge() is only a storage-reclaim pass.
 *
 * Every payload is encrypted and authenticated before reaching the backend.
 * The session ID and per-application context are Additional Authenticated
 * Data, preventing ciphertext replay under another chosen ID. Default key
 * material is generated once under the protected sessions directory. Redis
 * fleets spanning multiple hosts must provision the same explicit `secret`
 * on every host.
 */
class Cache implements Committing
{
   private const int RECORD_VERSION = 1;

   // * Data
   private CacheResource $Cache;
   private Encrypter $Encrypter;
   private string $context;


   /**
    * @param array<string,mixed>|CacheResource $config Cache config array or
    *        a prepared Cache instance. Array-only security options:
    *        `secret` (at least 32 bytes) and `secret_path`. Every other key
    *        must be a `Cache\Config` option: the array reaches it with those
    *        two removed (the `shared` driver also forces `permissions` to
    *        0600), and an unknown key is refused by name.
    */
   public function __construct (#[SensitiveParameter] array|CacheResource $config = [])
   {
      $settings = is_array($config) ? $config : [];
      $material = self::load($settings);
      $digest = hash_hmac(
         'sha256',
         "bootgly.session\0" . Context::identify(),
         $material
      );

      // * Data
      $this->Encrypter = new Encrypter($material);
      $this->context = substr($digest, 0, 32);

      if ($config instanceof CacheResource) {
         $this->Cache = $config;
         return;
      }

      $cache = $config;
      unset($cache['secret'], $cache['secret_path']);
      // ! `file`, not `shared`. Both are shared across workers, but ext-sysvshm
      //   deserializes a record inside `shm_get_var()` before any Bootgly code
      //   can refuse it, so a process able to write the segment can fire a
      //   planted destructor in the session worker. The File driver hands its
      //   bytes to the allow-list first, so nothing is built until the record
      //   has been accepted. A deployment that wants the shared-memory speed
      //   can still ask for it explicitly.
      $cache['driver'] = is_string($cache['driver'] ?? null)
         ? $cache['driver']
         : 'file';
      $cache['prefix'] = is_string($cache['prefix'] ?? null)
         ? $cache['prefix']
         : "session:{$this->context}:";
      // ! The records live beside the key, under `storage/sessions`: the one
      //   directory a root launch hands to the runtime identity the workers run
      //   as. Never the shared `storage/cache`, which root-run code reads too.
      //   Checked like the key directory, whatever the key source: a process
      //   that does not own the tree (root, over a runtime-owned one) refuses
      //   it instead of following what its owner planted there.
      if ($cache['driver'] === 'file' && is_string($cache['path'] ?? null) === false) {
         $cache['path'] = self::store(Context::locate('sessions'));
      }

      if ($cache['driver'] === 'shared') {
         // ! Session IPC is always owner-only. An explicit prepared
         //   CacheResource remains possible for advanced deployments, while
         //   authenticated encryption still protects its payloads.
         $cache['permissions'] = 0600;

         $configuredSegment = $cache['segment'] ?? 0;
         if (
            is_scalar($configuredSegment) === false
            || (int) $configuredSegment === 0
         ) {
            $bytes = hash_hmac(
               'sha256',
               "bootgly.session.segment\0" . Context::identify(),
               $material,
               true
            );
            $parts = unpack('Nsegment', substr($bytes, 0, 4));
            $segment = is_array($parts)
               ? ((int) $parts['segment'] & 0x7fffffff)
               : 0;
            $cache['segment'] = $segment > 0 ? $segment : 1;
         }
      }

      $this->Cache = new CacheResource($cache);
   }

   public function read (#[SensitiveParameter] string $sessionId): string|false
   {
      $revision = null;

      return $this->fetch($sessionId, $revision);
   }

   public function fetch (
      #[SensitiveParameter] string $sessionId,
      null|string &$revision = null,
   ): string|false
   {
      $revision = null;
      // ?
      if (self::validate($sessionId) === false) {
         return false;
      }

      $record = $this->Cache->fetch($sessionId);

      // : Expired entries vanish natively (TTL set on write)
      return $this->open($record, $sessionId, $revision);
   }

   public function write (
      #[SensitiveParameter] string $sessionId,
      #[SensitiveParameter] string $sessionData
   ): bool
   {
      // ?
      if (self::validate($sessionId) === false) {
         return false;
      }

      $revision = bin2hex(random_bytes(32));
      $record = $this->seal($sessionData, $sessionId, $revision);

      // @ TTL = session lifetime — the backend expires the entry natively
      return $this->Cache->store($sessionId, $record, self::lease());
   }

   public function commit (
      #[SensitiveParameter] string $sessionId,
      #[SensitiveParameter] string $sessionData,
      null|string &$revision,
   ): bool
   {
      if (self::validate($sessionId) === false) {
         return false;
      }

      $nextRevision = bin2hex(random_bytes(32));
      $next = $this->seal($sessionData, $sessionId, $nextRevision);
      if ($revision === null) {
         $committed = $this->Cache->create(
            $sessionId,
            $next,
            self::lease(),
         );
         if ($committed) {
            $revision = $nextRevision;

            return true;
         }

         if ($this->Cache->fetch($sessionId) !== null) {
            return false;
         }

         throw new RuntimeException('The Cache driver failed its atomic Session create.');
      }

      $current = $this->Cache->fetch($sessionId);
      $currentRevision = null;
      if (
         $this->open($current, $sessionId, $currentRevision) === false
         || is_string($currentRevision) === false
         || hash_equals($revision, $currentRevision) === false
      ) {
         return false;
      }

      $committed = $this->Cache->swap(
         $sessionId,
         $current,
         $next,
         self::lease(),
      );
      if ($committed) {
         $revision = $nextRevision;

         return true;
      }

      $latest = $this->Cache->fetch($sessionId);
      $latestRevision = null;
      if (
         $this->open($latest, $sessionId, $latestRevision) === false
         || is_string($latestRevision) === false
         || hash_equals($revision, $latestRevision) === false
      ) {
         return false;
      }

      throw new RuntimeException('The Cache driver failed its atomic Session commit.');
   }

   public function revoke (#[SensitiveParameter] string $sessionId, string $revision): bool
   {
      if (self::validate($sessionId) === false) {
         return false;
      }

      $current = $this->Cache->fetch($sessionId);
      $currentRevision = null;
      if (
         $this->open($current, $sessionId, $currentRevision) === false
         || is_string($currentRevision) === false
         || hash_equals($revision, $currentRevision) === false
      ) {
         return false;
      }

      if ($this->Cache->evict($sessionId, $current)) {
         return true;
      }

      $latest = $this->Cache->fetch($sessionId);
      $latestRevision = null;
      if (
         $this->open($latest, $sessionId, $latestRevision) === false
         || is_string($latestRevision) === false
         || hash_equals($revision, $latestRevision) === false
      ) {
         return false;
      }

      throw new RuntimeException('The Cache driver failed its atomic Session revocation.');
   }

   public function touch (#[SensitiveParameter] string $sessionId): bool
   {
      // ?
      if (self::validate($sessionId) === false) {
         return false;
      }

      $record = $this->Cache->fetch($sessionId);
      $revision = null;
      if ($this->open($record, $sessionId, $revision) === false) {
         return false;
      }

      // @ Backend-native TTL renewal never writes the fetched snapshot, so a
      // concurrent logout/downgrade cannot be rolled back by a stale reader.
      return $this->Cache->renew($sessionId, self::lease());
   }

   public function destroy (#[SensitiveParameter] string $sessionId): bool
   {
      // ? Invalid ID — nothing to destroy
      if (self::validate($sessionId) === false) {
         return true;
      }

      return $this->Cache->delete($sessionId);
   }

   public function purge (int $maxLifetime): bool
   {
      // @ Entries expire natively via per-write TTL; this pass only reclaims
      //   storage on drivers that keep expired records around (File, Shared).
      $this->Cache->purge();

      return true;
   }

   // ---

   /**
    * Resolve the entry TTL of every write: `Session::$lifetime`, which must be
    * at least 1 second — a Cache TTL of 0 never expires, so a lifetime below 1
    * would store sessions that live forever (or be refused by the Cache).
    *
    * @throws InvalidArgumentException When `Session::$lifetime` is below 1.
    */
   private static function lease (): int
   {
      // !
      $lifetime = Session::$lifetime;

      // ?
      if ($lifetime < 1) {
         throw new InvalidArgumentException(
            "Session: the Cache handler needs Session::\$lifetime of at least 1 second ({$lifetime} given)."
         );
      }

      // :
      return $lifetime;
   }

   /** @return array{version:int,revision:string,sealed:string} */
   private function seal (
      #[SensitiveParameter] string $sessionData,
      #[SensitiveParameter] string $sessionId,
      string $revision,
   ): array
   {
      return [
         'version' => self::RECORD_VERSION,
         'revision' => $revision,
         'sealed' => $this->Encrypter->encrypt(
            $sessionData,
            "{$this->context}:{$sessionId}",
         ),
      ];
   }

   /** Decode one versioned record, retaining compatibility with legacy ciphertext. */
   private function open (
      mixed $record,
      #[SensitiveParameter] string $sessionId,
      null|string &$revision = null,
   ): string|false
   {
      $revision = null;
      if (is_string($record)) {
         $sealed = $record;
         $revision = 'legacy:' . hash('sha256', $sealed);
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

      $data = $this->Encrypter->decrypt(
         $sealed,
         "{$this->context}:{$sessionId}",
      );
      if (is_string($data) === false) {
         $revision = null;

         return false;
      }

      return $data;
   }

   /**
    * Validate the session ID shape (mirrors the File handler guard).
    *
    * Keys reach shared backends verbatim after the prefix, so the same hex
    * hygiene prevents key-namespace injection via attacker-supplied IDs.
    */
   private static function validate (#[SensitiveParameter] string $sessionId): bool
   {
      return preg_match('/^[a-f0-9]{32,64}$/', $sessionId) === 1;
   }

   /**
    * Load managed or explicitly configured 256-bit session key material.
    *
    * @param array<string,mixed> $config
    */
   private static function load (#[SensitiveParameter] array $config): string
   {
      $secret = $config['secret'] ?? null;
      if ($secret !== null) {
         if (is_string($secret) === false || strlen($secret) < 32) {
            throw new InvalidArgumentException(
               'Session Cache secrets must contain at least 32 bytes.'
            );
         }

         return hash('sha256', $secret, true);
      }

      $path = is_string($config['secret_path'] ?? null)
         ? $config['secret_path']
         : Context::locate('sessions/.cache.key');
      if ($path === '' || str_contains($path, "\0")) {
         throw new InvalidArgumentException(
            'Session Cache key paths must be non-empty and contain no NUL bytes.'
         );
      }

      // ! One look at the path: two checks (a file? then: anything?) let a
      //   concurrent worker publish the key between them, refusing a key that
      //   is a regular file by then
      $state = @lstat($path);
      // ?: No key yet — create it (a worker that loses the publication race
      //   imports the winner's)
      if ($state === false) {
         return self::create($path);
      }
      $type = (int) $state['mode'] & 0170000;
      if ($type === 0120000) {
         throw new RuntimeException('Session Cache key path must not be a symbolic link.');
      }
      if ($type !== 0100000) {
         throw new RuntimeException('Session Cache key path must be a regular file.');
      }

      // :
      return self::import($path);
   }

   /**
    * Create the owner-only sessions directory when absent, and validate it and
    * its ancestors for this process — never through a link.
    */
   private static function establish (string $directory): void
   {
      if (is_link($directory)) {
         throw new RuntimeException('Session Cache key directory must not be a symbolic link.');
      }
      if (Context::prepare($directory, create: false) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("Failed to prepare the Session Cache key directory: {$reason}");
      }
      // ? Refuse symlinked, non-directory or replaceable existing ancestors
      //   BEFORE creating any project or key directories so unsafe ancestors
      //   above kit storage or custom parents fail closed without mutating disk.
      $directory = self::inspect($directory, ancestors: true);
      if (Context::prepare($directory) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("Failed to prepare the Session Cache key directory: {$reason}");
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
            throw new RuntimeException('Failed to create the Session Cache key directory.');
         }
      }
      self::secure($directory, $created);
   }

   /**
    * Prepare the default records directory inside the sessions directory and
    * return it.
    *
    * Both directories are checked for what they are, never through their
    * ancestors (that walk guards the key's multi-step creation, and an
    * explicit `secret` creates no key): each must be a plain directory, not a
    * link, writable by its owner only, and owned by this process — the
    * sessions directory may also be root's. A process that does not own the
    * tree (root, over the directory a root launch handed to the workers)
    * refuses it instead of reading or writing through what its owner put there.
    */
   private static function store (string $directory): string
   {
      if ($directory === '') {
         throw new RuntimeException('Session Cache store directory `` could not be created.');
      }

      $records = "{$directory}/cache";
      foreach ([$directory => true, $records => false] as $path => $rooted) {
         if (Context::prepare($path) === false) {
            $reason = Context::$reason;
            throw new RuntimeException("Session Cache store directory `{$path}` could not be prepared safely: {$reason}");
         }
         // ? Refuse symlinked or non-directory kit-storage ancestors BEFORE
         //   mkdir() so an unmounted symlinked BOOTGLY_STORAGE_DIR fails closed
         //   without creating directories outside storage.
         self::inspect($path);
         // ! Created owner-only here, not 0775 by the File driver on first write
         if (@lstat($path) === false) {
            $mask = umask(0077);
            try {
               @mkdir($path, 0700, true);
            }
            finally {
               umask($mask);
            }
         }

         self::vet($path, $rooted);
      }

      // :
      return $records;
   }

   /**
    * Refuse symlinked or non-directory intermediate ancestors under kit storage,
    * and (when `$ancestors` is `true`) refuse symlinked, non-directory or
    * replaceable existing ancestors anywhere along the normalized target path
    * (including any directory popped by `..`), returning the normalized path.
    *
    * When `$existing` is `false` (pre-mkdir check), absent ancestors are
    * allowed so a fresh kit or custom key directory can still be created, while
    * any existing unsafe ancestor fails closed before `mkdir()`.
    */
   private static function inspect (
      string $path,
      bool $existing = false,
      bool $ancestors = false
   ): string
   {
      // ! Resolve relative paths against cwd and canonicalize kit storage
      $candidate = $path;
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            throw new RuntimeException("Session Cache store directory `{$path}` could not be resolved.");
         }
         $candidate = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $candidate;
      }

      $storage = '';
      $prefix = '';
      if (defined('BOOTGLY_STORAGE_DIR') === true) {
         [$storage] = self::normalize(BOOTGLY_STORAGE_DIR);
         if ($storage !== '') {
            $prefix = $storage === DIRECTORY_SEPARATOR
               ? DIRECTORY_SEPARATOR
               : $storage . DIRECTORY_SEPARATOR;
         }
      }

      [$normalized, $traversed, $touchedStorage, $popped] = self::normalize(
         $candidate,
         $storage,
         $prefix
      );
      if ($normalized === '' || ($traversed === true && $touchedStorage === true)) {
         throw new RuntimeException("Session Cache store directory `{$path}` contains an invalid path component.");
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
            throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$traversedPrefix}`.");
         }
         $traversedMode = (int) $traversedState['mode'];
         $traversedType = $traversedMode & 0170000;
         if ($traversedType === 0120000) {
            throw new RuntimeException("Session Cache store directory `{$path}` has a symbolic link ancestor `{$traversedPrefix}`.");
         }
         if ($traversedType !== 0040000) {
            throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$traversedPrefix}`.");
         }
         if ($ancestors === true) {
            $traversedOwner = (int) $traversedState['uid'];
            if (
               ($EUID !== null && $traversedOwner !== 0 && $traversedOwner !== $rootUID && $traversedOwner !== $EUID)
               || (($traversedMode & 0022) !== 0 && ($traversedMode & 01000) === 0)
            ) {
               throw new RuntimeException('Session Cache key path ancestor is replaceable.');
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
                  throw new RuntimeException("Session Cache store directory `{$path}` has a symbolic link ancestor `{$storage}`.");
               }
               if ($storageType !== 0040000) {
                  throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$storage}`.");
               }
            }
            elseif ($existing === true) {
               throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$storage}`.");
            }
         }

         if ($normalized !== $storage) {
            $relative = substr($normalized, strlen($prefix));
            $segments = explode(DIRECTORY_SEPARATOR, $relative);
            array_pop($segments);
            $walk = $storage === DIRECTORY_SEPARATOR ? '' : $storage;
            foreach ($segments as $segment) {
               $walk .= DIRECTORY_SEPARATOR . $segment;
               $ancestorState = @lstat($walk);
               if (is_array($ancestorState) === false) {
                  if ($existing === true) {
                     throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$walk}`.");
                  }
                  continue;
               }
               $ancestorType = (int) $ancestorState['mode'] & 0170000;
               if ($ancestorType === 0120000) {
                  throw new RuntimeException("Session Cache store directory `{$path}` has a symbolic link ancestor `{$walk}`.");
               }
               if ($ancestorType !== 0040000) {
                  throw new RuntimeException("Session Cache store directory `{$path}` has an unsafe ancestor `{$walk}`.");
               }
            }
         }
      }

      // ?: For key-directory creation and import, also validate every existing
      //   ancestor along the normalized path (mirroring `secure()`) BEFORE
      //   `mkdir()` so symlinked or replaceable parents fail closed.
      if ($ancestors === false) {
         return $normalized;
      }

      $cursor = $normalized;
      while (true) {
         $state = @lstat($cursor);
         if (is_array($state) === false) {
            if ($existing === true) {
               throw new RuntimeException('Session Cache key path ancestor is unsafe.');
            }
         }
         else {
            $mode = (int) $state['mode'];
            $type = $mode & 0170000;
            if ($cursor === $normalized) {
               if ($type === 0120000) {
                  throw new RuntimeException('Session Cache key directory must not be a symbolic link.');
               }
               if ($type !== 0040000) {
                  throw new RuntimeException('Session Cache key directory has unsafe metadata.');
               }
            }
            else {
               if ($type === 0120000) {
                  throw new RuntimeException("Session Cache key directory `{$path}` has a symbolic link ancestor `{$cursor}`.");
               }
               if ($type !== 0040000) {
                  throw new RuntimeException('Session Cache key path ancestor is unsafe.');
               }

               $owner = (int) $state['uid'];
               if (
                  ($EUID !== null && $owner !== 0 && $owner !== $rootUID && $owner !== $EUID)
                  || (($mode & 0022) !== 0 && ($mode & 01000) === 0)
               ) {
                  throw new RuntimeException('Session Cache key path ancestor is replaceable.');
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
         $current = ($absolute ? DIRECTORY_SEPARATOR : '') . implode(DIRECTORY_SEPARATOR, $parts);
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

      $normalized = ($absolute ? DIRECTORY_SEPARATOR : '') . implode(DIRECTORY_SEPARATOR, $parts);
      if ($absolute && $normalized === '') {
         $normalized = DIRECTORY_SEPARATOR;
      }
      if ($touchedStorage === false && $matchesStorage() === true) {
         $touchedStorage = true;
      }

      // :
      return [$normalized, $traversed, $touchedStorage, $popped];
   }

   /**
    * Refuse a session store directory that is not this process's own — with
    * the reason and its remedy.
    *
    * @param string $path The directory.
    * @param bool $rooted Whether root may own it too.
    */
   private static function vet (string $path, bool $rooted): void
   {
      // ? Refuse symlinked or non-directory intermediate ancestors under kit storage
      self::inspect($path, existing: true);

      $state = @lstat($path);
      if (is_array($state) === false) {
         throw new RuntimeException("Session Cache store directory `{$path}` could not be created.");
      }
      $type = (int) $state['mode'] & 0170000;
      if ($type === 0120000) {
         throw new RuntimeException("Session Cache store directory `{$path}` must be a plain directory, not a link.");
      }
      if ($type !== 0040000) {
         throw new RuntimeException("Session Cache store directory `{$path}` must be a directory.");
      }

      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;
      $owner = (int) $state['uid'];
      if ($EUID !== null && $owner !== $EUID && ($rooted === false || $owner !== 0)) {
         throw new RuntimeException("Session Cache store directory `{$path}` must be owned by the current user (uid {$EUID}), not uid {$owner}.");
      }
      if (((int) $state['mode'] & 0022) !== 0) {
         throw new RuntimeException("Session Cache store directory `{$path}` must not be group- or world-writable: `chmod 700 {$path}`.");
      }
   }

   /** Atomically create the default key without exposing partial contents. */
   private static function create (string $path): string
   {
      self::establish(dirname($path));

      $material = random_bytes(32);
      $encoded = base64_encode($material);
      $temporary = "{$path}.tmp." . bin2hex(random_bytes(16));
      $mask = umask(0077);
      try {
         $Handle = @fopen($temporary, 'x+b');
      }
      finally {
         umask($mask);
      }
      if ($Handle === false) {
         throw new RuntimeException('Failed to create a temporary Session Cache key.');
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
         throw new RuntimeException('Failed to persist the Session Cache key.');
      }

      // ! link() publishes a complete inode only when the destination is
      //   absent. Concurrent workers that lose this race import the winner.
      $published = @link($temporary, $path);
      @unlink($temporary);
      if ($published === false && is_file($path) === false) {
         throw new RuntimeException('Failed to publish the Session Cache key atomically.');
      }

      return self::import($path);
   }

   /** Import a complete owner-only key file and reject unsafe metadata. */
   private static function import (string $path): string
   {
      if (is_link($path)) {
         throw new RuntimeException('Session Cache key path must not be a symbolic link.');
      }
      if (Context::prepare(dirname($path), create: false) === false) {
         $reason = Context::$reason;
         throw new RuntimeException("Session Cache key path ancestor is unsafe: {$reason}");
      }
      self::inspect(dirname($path), existing: true, ancestors: true);
      self::secure(dirname($path));

      $state = @lstat($path);
      $EUID = function_exists('posix_geteuid') ? posix_geteuid() : null;
      if (
         is_array($state) === false
         || ((int) $state['mode'] & 0170000) !== 0100000
         || ((int) $state['mode'] & 0777) !== 0600
         || ($EUID !== null && (int) $state['uid'] !== $EUID)
      ) {
         throw new RuntimeException('Session Cache key file has unsafe metadata.');
      }

      $encoded = @file_get_contents($path);
      $material = is_string($encoded)
         ? base64_decode(trim($encoded), true)
         : false;
      if (is_string($material) === false || strlen($material) !== 32) {
         throw new RuntimeException('Session Cache key file is invalid.');
      }

      return $material;
   }

   /** Validate the key directory without mutating a caller-owned directory. */
   private static function secure (string $directory, bool $created = false): void
   {
      if (is_link($directory)) {
         throw new RuntimeException('Session Cache key directory must not be a symbolic link.');
      }

      // ! Resolve relative paths against cwd and normalize before walking
      //   ancestors so relative key paths always inspect every ancestor up to `/`.
      $candidate = $directory;
      if (str_starts_with($candidate, DIRECTORY_SEPARATOR) === false) {
         $cwd = getcwd();
         if (is_string($cwd) === false) {
            throw new RuntimeException('Session Cache key path ancestor is unsafe.');
         }
         $candidate = rtrim($cwd, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $candidate;
      }
      [$normalized, , , $popped] = self::normalize($candidate);
      if ($normalized === '') {
         throw new RuntimeException('Session Cache key directory has unsafe metadata.');
      }

      if (is_link($normalized)) {
         throw new RuntimeException('Session Cache key directory must not be a symbolic link.');
      }
      if ($created && @chmod($normalized, 0700) === false) {
         throw new RuntimeException('Failed to protect the Session Cache key directory.');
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
         throw new RuntimeException('Session Cache key directory has unsafe metadata.');
      }

      // ---

      // @ Walk the ancestors too. Key creation and import
      //   perform separate pathname-based lstat/link/read operations, so a
      //   replaceable ancestor lets another local UID swap a component between
      //   them — validating only the immediate directory leaves that window
      //   open. An ancestor is acceptable only while it is a directory owned by
      //   root or by this process, and is not world/group-writable without the
      //   sticky bit. Mirrors the File handler, which already walks its chain.
      // ! Root is uid 0 — and whoever owns `/` (a user namespace shows the
      //   host's root as an overflow uid). `Demotable::inspect()` applies the
      //   same rule at a root launch, to warn before any worker runs into it.
      $rootState = @lstat(DIRECTORY_SEPARATOR);
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;

      // ? Also validate any absolute prefix popped by `..` in `$directory`
      foreach ($popped as $traversedPrefix) {
         $traversedState = @lstat($traversedPrefix);
         if (
            is_array($traversedState) === false
            || ((int) $traversedState['mode'] & 0170000) !== 0040000
         ) {
            throw new RuntimeException('Session Cache key path ancestor is unsafe.');
         }

         $traversedMode = (int) $traversedState['mode'];
         $traversedOwner = (int) $traversedState['uid'];
         if (
            ($EUID !== null && $traversedOwner !== 0 && $traversedOwner !== $rootUID && $traversedOwner !== $EUID)
            || (($traversedMode & 0022) !== 0 && ($traversedMode & 01000) === 0)
         ) {
            throw new RuntimeException('Session Cache key path ancestor is replaceable.');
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
            throw new RuntimeException('Session Cache key path ancestor is unsafe.');
         }

         $mode = (int) $state['mode'];
         $owner = (int) $state['uid'];
         if (
            ($EUID !== null && $owner !== 0 && $owner !== $rootUID && $owner !== $EUID)
            || (($mode & 0022) !== 0 && ($mode & 01000) === 0)
         ) {
            throw new RuntimeException('Session Cache key path ancestor is replaceable.');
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
}
