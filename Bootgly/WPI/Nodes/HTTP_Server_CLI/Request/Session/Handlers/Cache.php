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


use function bin2hex;
use function function_exists;
use function hash_equals;
use function hash_hmac;
use function is_array;
use function is_scalar;
use function is_string;
use function lstat;
use function mkdir;
use function posix_geteuid;
use function random_bytes;
use function str_contains;
use function substr;
use function umask;
use function unpack;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Cache as CacheResource;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Committing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Envelope;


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
   // * Data
   private CacheResource $Cache;
   private Envelope $Envelope;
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

      // * Data
      $this->Envelope = new Envelope($material);
      $this->context = $this->Envelope->context;

      if ($config instanceof CacheResource) {
         $this->Cache = $config;
         return;
      }

      $cache = $config;
      unset($cache['secret'], $cache['secret_path']);
      // ! `file`, not `shared`. Both are shared across workers and hand their
      //   bytes to the allow-list before anything is built, but the shared
      //   segment has a fixed size — a full one refuses new sessions — and it
      //   does not outlive the host. A deployment that wants the shared-memory
      //   speed can ask for it explicitly.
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
            $segmentInput = "bootgly.session.segment\0" . Context::identify();
            $bytes = hash_hmac('sha256', $segmentInput, $material, true);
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
      //   concurrent logout/downgrade cannot be rolled back by a stale reader.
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
      // :
      return $this->Envelope->pack($sessionData, $sessionId, $revision);
   }

   /** Decode one versioned record, retaining compatibility with legacy ciphertext. */
   private function open (
      mixed $record,
      #[SensitiveParameter] string $sessionId,
      null|string &$revision = null,
   ): string|false
   {
      // :
      return $this->Envelope->unpack($record, $sessionId, $revision);
   }

   /**
    * Validate the session ID shape (mirrors the File handler guard).
    *
    * Keys reach shared backends verbatim after the prefix, so the same hex
    * hygiene prevents key-namespace injection via attacker-supplied IDs.
    */
   private static function validate (#[SensitiveParameter] string $sessionId): bool
   {
      // :
      return Envelope::validate($sessionId);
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
         return Envelope::derive($secret, 'Session Cache');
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
      //   is a regular file by then.
      $state = @lstat($path);
      // ?: No key yet — create it (a worker that loses the publication race
      //    imports the winner's)
      if ($state === false) {
         return Envelope::create($path, 'Session Cache');
      }
      $type = (int) $state['mode'] & 0170000;
      if ($type === 0120000) {
         throw new RuntimeException('Session Cache key path must not be a symbolic link.');
      }
      if ($type !== 0100000) {
         throw new RuntimeException('Session Cache key path must be a regular file.');
      }

      // :
      return Envelope::import($path, 'Session Cache');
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
         Envelope::inspect($path, label: 'Session Cache');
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
    * Refuse a session store directory that is not this process's own — with
    * the reason and its remedy.
    *
    * @param string $path The directory.
    * @param bool $rooted Whether root may own it too.
    */
   private static function vet (string $path, bool $rooted): void
   {
      // ? Refuse symlinked or non-directory intermediate ancestors under kit storage
      Envelope::inspect($path, existing: true, label: 'Session Cache');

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

   /** Validate the key directory without mutating a caller-owned directory. */
   // @phpstan-ignore method.unused (invoked via Reflection by Security test 71.01)
   private static function secure (string $directory, bool $created = false): void
   {
      Envelope::secure($directory, $created, 'Session Cache');
   }
}
