<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Process;


use const BOOTGLY_STORAGE_DIR;
use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const LOCK_UN;
use function bin2hex;
use function chdir;
use function chmod;
use function clearstatcache;
use function closedir;
use function ctype_digit;
use function decoct;
use function dirname;
use function fclose;
use function fflush;
use function file_exists;
use function file_get_contents;
use function filemtime;
use function flock;
use function fopen;
use function fstat;
use function fsync;
use function ftell;
use function ftruncate;
use function function_exists;
use function fwrite;
use function getcwd;
use function hrtime;
use function in_array;
use function is_array;
use function is_file;
use function is_link;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function lchgrp;
use function lchown;
use function lstat;
use function max;
use function min;
use function mkdir;
use function opendir;
use function posix_geteuid;
use function posix_getpid;
use function preg_match;
use function random_bytes;
use function readdir;
use function realpath;
use function rename;
use function rewind;
use function rewinddir;
use function rtrim;
use function stat;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strlen;
use function strrpos;
use function substr;
use function time;
use function umask;
use function unlink;
use function usleep;
use RuntimeException;
use Throwable;
use WeakReference;

use Bootgly\ABI\Context;


class State
{
   // * Config
   /**
    * Age (seconds) past which an unheld state inode is treated as abandoned
    * by `sweep()`. Must comfortably exceed the window between creating a lock
    * file and acquiring its lock, so a process still starting is never swept.
    */
   public const int ORPHAN_TTL = 300;
   // ...

   // * Data
   private string $id;
   public string $pidFile;
   public string $pidLockFile;
   public string $commandFile;
   /** Per-instance live-log tap socket pathname (bound by WPI server masters). */
   public string $tapFile;

   // * Metadata
   private string $project;
   private bool $discover;
   private string $pidsDir;
   private string $prepareReason = '';
   /** @var resource|null */
   private mixed $lockHandle = null;
   /** The local handle represents an acquired instance lock. */
   private bool $locked = false;
   /** PID that acquired or adopted the local lock descriptor. */
   private null|int $ownerPID = null;
   /** Whether an in-place `rewrite()` dirtied the state file and its rollback also failed. */
   private bool $torn = false;
   /**
    * The instance locks this process acquired or adopted, by lock file: the
    * State holding each one. A forked child inherits the map, never the
    * claim — `$held` checks the holder's PID and its live descriptor.
    *
    * @var array<string,WeakReference<State>>
    */
   private static array $holders = [];
   /**
    * This process holds this instance's lock — through this State or any
    * other over the same lock file: a live holder, owned by this PID, whose
    * descriptor is still the inode at the lock path. It proves a
    * same-process holder without procfs (Darwin has none); a foreign holder
    * is `authenticate()`'s.
    */
   public bool $held {
      get {
         $Holder = (self::$holders[$this->pidLockFile] ?? null)?->get();

         // :
         return $Holder !== null
            && $Holder->locked
            && $Holder->ownerPID === posix_getpid()
            && $Holder->pidLockFile === $this->pidLockFile
            && $Holder->lockHandle !== null
            && $Holder->verify($Holder->lockHandle);
      }
   }


   public function __construct (
      string $id,
      null|string $instance = null,
      null|string $project = null
   )
   {
      $this->discover = $project !== null;
      if ($project === null) {
         $this->project = '';
         $this->pidsDir = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/pids/';
      }
      else {
         if (
            $project !== ''
            && (
               strlen($project) > 255
               || preg_match('/^(?:[A-Za-z0-9._~-]|%[0-9A-Fa-f]{2})+$/D', $project) !== 1
               || preg_match('/^\.+$/D', $project) === 1
            )
         ) {
            throw new RuntimeException("Unsafe process state project slug: {$project}");
         }
         $this->project = $project;
         $storage = rtrim(BOOTGLY_STORAGE_DIR, '/') . '/';
         $this->pidsDir = $project !== ''
            ? "{$storage}projects/{$project}/pids/"
            : "{$storage}pids/";
      }

      if ($this->discover === false) {
         $this->prepare();
      }
      // ! Upgrade repair: an older release delegated the shared directory to
      //   the configured runtime UID. A privileged launch reclaims that exact
      //   inode for the trusted storage administrator before any per-instance
      //   pathname is opened; otherwise the old owner could still replace
      //   another service's lock/state during boot.
      $refusal = $this->protect();
      if ($refusal !== null) {
         $detail = $this->prepareReason !== '' ? " ({$this->prepareReason})" : '';
         throw new RuntimeException("Unsafe process state directory at {$this->pidsDir}: {$refusal}{$detail}");
      }

      // @ Extract short class name from FQCN (e.g. Bootgly\WPI\Nodes\HTTP_Server_CLI → HTTP_Server_CLI)
      $pos = strrpos($id, '\\');
      if ($pos !== false) {
         $id = substr($id, $pos + 1);
      }

      $this->id = $id;

      $this->qualify($instance);
   }

   /**
    * Qualify the state file names with an instance qualifier.
    * Rebuilds the PID, lock and command file paths from the base id
    * (e.g. instance `8080` → `<id>.8080.json`). Servers call this once the
    * bound port is known — before any lock or save.
    *
    * @param null|string $instance The instance qualifier (null = unqualified).
    *
    * @return void
    */
   public function qualify (null|string $instance): void
   {
      $id = $this->id;

      // @ Append instance qualifier (e.g. HTTP_Server_CLI.8080)
      if ($instance !== null) {
         $id .= ".$instance";
      }

      $this->pidFile     = "{$this->pidsDir}$id.json";
      $this->pidLockFile = "{$this->pidsDir}$id.lock";
      $this->commandFile = "{$this->pidsDir}$id.command";
      $this->tapFile     = "{$this->pidsDir}$id.logs.sock";
      $this->torn        = false;
   }

   /**
    * Lock the process to prevent multiple instances.
    *
    * @param int<0,7> $flag The lock flag (default: LOCK_EX).
    *
    * @return bool false when the lock is held by another process (LOCK_NB).
    */
   public function lock (int $flag = LOCK_EX): bool
   {
      $file = $this->pidLockFile;
      $currentPID = posix_getpid();

      if (($flag & ~LOCK_NB) === LOCK_UN) {
         if ($this->lockHandle === null) {
            $this->locked = false;
            $this->ownerPID = null;
            $this->torn = false;
            return true;
         }
         // ! A worker inherits the master's open-file-description. It may
         //   close its duplicate through detach(), but must never unlock the
         //   shared kernel lock or claim cleanup authority from that handle.
         if ($this->ownerPID !== $currentPID) {
            return false;
         }
         flock($this->lockHandle, LOCK_UN);
         fclose($this->lockHandle);
         $this->lockHandle = null;
         $this->locked = false;
         $this->ownerPID = null;
         $this->torn = false;
         // ? The claim goes with this descriptor
         if ((self::$holders[$file] ?? null)?->get() === $this) {
            unset(self::$holders[$file]);
         }

         return true;
      }

      if ($this->lockHandle !== null && $this->ownerPID !== $currentPID) {
         return false;
      }
      if ($this->lockHandle !== null) {
         if ($this->guard() === false) {
            return false;
         }
         if ($this->discover === true && $this->protect(true) !== null) {
            return false;
         }
      }

      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $attempts = $this->lockHandle === null ? 4 : 1;
      for ($attempt = 0; $attempt < $attempts; $attempt++) {
         $fresh = $this->lockHandle === null;
         if ($fresh) {
            if ($this->guard() === false) {
               return false;
            }
            if ($this->discover === true && $this->protect(true) !== null) {
               return false;
            }
            $reclaimed = $this->reclaim($file, $flag);
            if ($reclaimed === false) {
               return false;
            }
            if (is_resource($reclaimed)) {
               $this->lockHandle = $reclaimed;
               $this->locked = true;
               $this->ownerPID = $currentPID;
               $this->torn = false;
               self::$holders[$file] = WeakReference::create($this);

               return true;
            }

            $this->lockHandle = $this->open($file);
         }

         // ! Lock file unavailable/unsafe: fail closed. Proceeding unguarded
         //   would permit two SO_REUSEPORT masters for one instance identity.
         if ($this->lockHandle === null) {
            if ($EUID === 0 && ($flag & ~LOCK_NB) === LOCK_EX && $attempt + 1 < $attempts) {
               clearstatcache(true, $file);
               $cur = @lstat($file);
               if (
                  is_array($cur)
                  && ((int) $cur['mode'] & 0170000) === 0100000
                  && ((int) $cur['uid'] !== 0 || (int) $cur['nlink'] === 1)
               ) {
                  continue;
               }
            }

            return false;
         }

         // ! `open()` applies its mask only when it CREATES the inode, so a lock
         //   restored from a backup, pre-created by a deploy or left behind by
         //   another UID arrives with whatever mode it had. `authenticate()`
         //   demands exactly 0600, so serving on such an inode would publish an
         //   instance no control command could ever verify — it would start,
         //   bind and answer while `stop`/`show`/`reload` all report it absent.
         //   Repair it here; fail closed when the repair is impossible.
         if ($this->seal($this->lockHandle) === false) {
            fclose($this->lockHandle);

            $this->lockHandle = null;
            $this->locked = false;
            $this->ownerPID = null;
            if ((self::$holders[$file] ?? null)?->get() === $this) {
               unset(self::$holders[$file]);
            }

            if ($fresh && $EUID === 0 && ($flag & ~LOCK_NB) === LOCK_EX && $attempt + 1 < $attempts) {
               clearstatcache(true, $file);
               $cur = @lstat($file);
               if (
                  is_array($cur)
                  && ((int) $cur['mode'] & 0170000) === 0100000
                  && ((int) $cur['uid'] !== 0 || (int) $cur['nlink'] === 1)
               ) {
                  continue;
               }
            }

            return false;
         }

         $locked = flock($this->lockHandle, $flag);

         // ? Lock held by another process (LOCK_NB): release the handle
         if ($locked === false) {
            fclose($this->lockHandle);

            $this->lockHandle = null;
            $this->locked = false;
            $this->ownerPID = null;
            if ((self::$holders[$file] ?? null)?->get() === $this) {
               unset(self::$holders[$file]);
            }

            return false;
         }

         // ! Re-verify after flock(): a concurrent root restart may have
         //   rotated or delegated the inode while we opened or waited in flock().
         $st = @fstat($this->lockHandle);
         if (
            $this->verify($this->lockHandle) === false
            || is_array($st) === false
            || (int) $st['nlink'] !== 1
            || ($EUID >= 0 && (int) $st['uid'] !== $EUID)
            || ((int) $st['mode'] & 0777) !== 0600
         ) {
            flock($this->lockHandle, LOCK_UN);
            fclose($this->lockHandle);

            $this->lockHandle = null;
            $this->locked = false;
            $this->ownerPID = null;
            if ((self::$holders[$file] ?? null)?->get() === $this) {
               unset(self::$holders[$file]);
            }

            if ($fresh) {
               continue;
            }

            return false;
         }

         // ! Only the exclusive instance lock is eligible for exec handoff; a
         //   shared/read lock must never be promoted into serving authority.
         $this->locked = ($flag & ~LOCK_NB) === LOCK_EX;
         $this->ownerPID = $currentPID;
         $this->torn = false;
         // @ Claim the instance lock for this process
         if ($this->locked) {
            self::$holders[$file] = WeakReference::create($this);
         }
         else if ((self::$holders[$file] ?? null)?->get() === $this) {
            unset(self::$holders[$file]);
         }

         // :
         return true;
      }

      // :
      return false;
   }

   /**
    * Close only this process's inherited lock descriptor.
    *
    * Long-running forked auxiliaries that do not represent the serving process
    * must not retain the master instance lock. They also must not call LOCK_UN:
    * flock state is shared by the inherited open-file description and an
    * explicit unlock would release the master's lock too. Workers deliberately
    * retain their descriptor until their parent watchdog stops them.
    */
   public function detach (): void
   {
      if ($this->lockHandle !== null) {
         fclose($this->lockHandle);
         $this->lockHandle = null;
      }
      // ? The holder's own descriptor is gone: so is its claim
      if ((self::$holders[$this->pidLockFile] ?? null)?->get() === $this) {
         unset(self::$holders[$this->pidLockFile]);
      }
      $this->locked = false;
      $this->ownerPID = null;
      $this->torn = false;
   }

   /**
    * Return the exact acquired lock descriptor for an internal exec handoff.
    *
    * The caller must transfer this descriptor without closing or unlocking the
    * final live duplicate. Returning null fails closed if qualification changed,
    * the pathname was replaced, or this State never acquired the lock.
    *
    * @return resource|null
    */
   public function export (): mixed
   {
      if (
         $this->locked === false
         || $this->lockHandle === null
         || $this->ownerPID !== posix_getpid()
         || $this->verify($this->lockHandle) === false
      ) {
         return null;
      }

      return $this->lockHandle;
   }

   /**
    * Adopt a transferred lock descriptor for the already-qualified instance.
    *
    * SCM_RIGHTS preserves the sender's open-file description, and therefore
    * its flock. The non-blocking flock below is also an atomic fail-closed
    * check: a descriptor that did not carry the lock can only be adopted if no
    * competing master acquired the exact stable inode first.
    *
    * @param resource $Handle
    */
   public function adopt (mixed $Handle): bool
   {
      if (
         $this->lockHandle !== null
         || is_resource($Handle) === false
         || $this->verify($Handle) === false
         || flock($Handle, LOCK_EX | LOCK_NB) === false
      ) {
         return false;
      }
      // @phpstan-ignore identical.alwaysFalse (intentional post-flock pathname race recheck)
      if ($this->verify($Handle) === false) {
         return false;
      }

      $this->lockHandle = $Handle;
      $this->locked = true;
      $this->ownerPID = posix_getpid();
      $this->torn = false;
      self::$holders[$this->pidLockFile] = WeakReference::create($this);

      return true;
   }

   /**
    * Save process state data to the PID file.
    *
    * @param array<string,mixed> $data
    *
    * @return void
    */
   public function save (array $data): void
   {
      clearstatcache(true, $this->pidFile);
      $JSON = json_encode($data);
      if ($JSON === false || $this->guard() === false || is_link($this->pidFile)) {
         throw new RuntimeException("Can not save process state to {$this->pidFile}");
      }
      if ($this->discover === true) {
         $refusal = $this->protect(true);
         if ($refusal !== null) {
            throw new RuntimeException("Can not save process state to {$this->pidFile}: {$refusal}");
         }
      }

      $temporary = "{$this->pidFile}." . bin2hex(random_bytes(8)) . '.tmp';
      $previousMask = umask(0022);
      try {
         $Handle = @fopen($temporary, 'x+b');
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         if ($this->rewrite($this->pidFile, $JSON, track: true)) {
            return;
         }
         throw new RuntimeException("Can not safely update process state at {$this->pidFile}");
      }

      $written = false;
      $renamed = false;
      try {
         try {
            $length = strlen($JSON);
            $offset = 0;
            while ($offset < $length) {
               $bytes = @fwrite($Handle, substr($JSON, $offset));
               if ($bytes === false || $bytes === 0) {
                  break;
               }
               $offset += $bytes;
            }
            $written = $offset === $length
               && @fflush($Handle)
               && (!function_exists('fsync') || @fsync($Handle));
         }
         finally {
            fclose($Handle);
         }

         if ($written) {
            clearstatcache(true, $this->pidFile);
            if ($this->guard() && is_link($this->pidFile) === false) {
               $renamed = @rename($temporary, $this->pidFile);
            }
         }
      }
      finally {
         if ($renamed === false) {
            @unlink($temporary);
         }
      }

      if ($renamed) {
         $this->torn = false;
         return;
      }

      if ($written && $this->rewrite($this->pidFile, $JSON, track: true)) {
         return;
      }
      throw new RuntimeException("Can not commit process state to {$this->pidFile}");
   }

   /**
    * Read process state data from the PID file.
    *
    * @return array<string,mixed>|null
    */
   public function read (): null|array
   {
      if (is_link($this->pidFile) || is_file($this->pidFile) === false) {
         return null;
      }

      $before = @lstat($this->pidFile);
      $Handle = @fopen($this->pidFile, 'rb');
      if ($Handle === false || flock($Handle, LOCK_SH) === false) {
         is_resource($Handle) && fclose($Handle);
         return null;
      }

      try {
         $opened = fstat($Handle);
         $after = @lstat($this->pidFile);
         if (
            is_array($before) === false || is_array($opened) === false || is_array($after) === false
            || $before['dev'] !== $opened['dev']
            || $before['ino'] !== $opened['ino']
            || $after['dev'] !== $opened['dev']
            || $after['ino'] !== $opened['ino']
         ) {
            return null;
         }
         $contents = stream_get_contents($Handle, 65537);
      }
      finally {
         flock($Handle, LOCK_UN);
         fclose($Handle);
      }

      if (is_string($contents) === false || strlen($contents) > 65536) {
         return null;
      }

      $data = json_decode($contents, true);
      if (is_array($data) === false) {
         return null;
      }
      foreach ($data as $key => $_) {
         if (is_string($key) === false) {
            return null;
         }
      }
      /** @var array<string,mixed> $data */

      return $data;
   }

   /**
    * Check whether the PID file contains valid process state.
    *
    * @return bool
    */
   public function check (): bool
   {
      // ? A clean state intentionally keeps the per-instance inode in place:
      //   a demoted process may own the file but cannot unlink it from the
      //   protected, storage-admin-owned `pids/` directory. Empty/invalid
      //   content is the tombstone, so pathname existence alone must never
      //   advertise a live process.
      if ($this->read() !== null) {
         return true;
      }

      // ? A torn in-place rewrite whose rollback also failed left partial
      //   bytes on disk rather than a tombstone from `clean()`: while this
      //   process still holds the instance lock, keep `check()` true so
      //   guarded republishes retry until a save lands.
      return $this->torn && $this->held;
   }

   /**
    * Authenticate a process against this exact qualified instance lock.
    *
    * The PID document is deliberately runtime-writable and is discovery data,
    * never an identity authority. A serving master and its forked workers keep
    * the acquired lock's open-file-description for their complete lifetime.
    * Linux exposes that kernel-held relationship through `/proc/<pid>/fd` and
    * `fdinfo`; an unrelated or PID-reused process cannot satisfy it merely by
    * copying fields into the mutable JSON document.
    *
    * When the kernel hides those two directories — every Bootgly server is
    * non-dumpable once the documented `setcap cap_net_bind_service=+ep` is
    * applied to the PHP binary — the proof falls back to `confirm()`, which
    * reads the same bookkeeping from the system-wide `/proc/locks` table.
    *
    * @param int $PID Process to authenticate.
    * @param null|int $parent Required direct parent PID for worker checks.
    */
   public function authenticate (
      int $PID,
      null|int $parent = null
   ): bool
   {
      if (
         $PID <= 0
         || ($parent !== null && $parent <= 0)
         || is_link($this->pidLockFile)
      ) {
         return false;
      }

      $before = @lstat($this->pidLockFile);
      if (
         is_array($before) === false
         || ((int) $before['mode'] & 0170000) !== 0100000
         || ((int) $before['mode'] & 0777) !== 0600
      ) {
         return false;
      }

      $status = @file_get_contents("/proc/{$PID}/status");
      if (
         is_string($status) === false
         || preg_match(
            '/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/m',
            $status,
            $UIDs,
         ) !== 1
         || (int) $UIDs[1] !== (int) $UIDs[2]
         || (int) $UIDs[2] !== (int) $UIDs[3]
         || (int) $UIDs[3] !== (int) $UIDs[4]
      ) {
         return false;
      }
      if ($parent === null) {
         if ((int) $UIDs[1] !== (int) $before['uid']) {
            return false;
         }
      }
      else {
         $parentStatus = @file_get_contents("/proc/{$parent}/status");
         if (
            preg_match('/^PPid:\s+(\d+)\s*$/m', $status, $parents) !== 1
            || (int) $parents[1] !== $parent
            || is_string($parentStatus) === false
            || preg_match(
               '/^Uid:\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*$/m',
               $parentStatus,
               $parentUIDs,
            ) !== 1
            || (int) $parentUIDs[1] !== (int) $before['uid']
            || (int) $parentUIDs[2] !== (int) $before['uid']
            || (int) $parentUIDs[3] !== (int) $before['uid']
            || (int) $parentUIDs[4] !== (int) $before['uid']
         ) {
            return false;
         }
      }

      $bound = false;

      // ---

      // @ Per-descriptor evidence: the strongest proof, because it shows THIS
      //   process holds the locked open-file-description.
      $Directory = @opendir("/proc/{$PID}/fd");

      // ? Gaining privileges at exec marks a process non-dumpable, so the
      //   kernel hands its `fd/` and `fdinfo/` to root and even its own owner
      //   cannot enumerate them. Bootgly documents
      //   `setcap cap_net_bind_service=+ep` on the PHP binary to bind :80/:443
      //   without root, which puts every server on that path.
      if ($Directory === false) {
         $bound = $this->confirm($parent ?? $PID, (int) $before['ino']);
      }
      else {
         $inspected = 0;
         try {
            while (($descriptor = readdir($Directory)) !== false) {
               if (ctype_digit($descriptor) === false) {
                  continue;
               }
               if (++$inspected > 65536) {
                  break;
               }

               $FD = "/proc/{$PID}/fd/{$descriptor}";
               $opened = @stat($FD);
               if (
                  is_array($opened) === false
                  || $opened['dev'] !== $before['dev']
                  || $opened['ino'] !== $before['ino']
                  || ((int) $opened['mode'] & 0170000) !== 0100000
               ) {
                  continue;
               }

               $info = @file_get_contents("/proc/{$PID}/fdinfo/{$descriptor}");
               $confirmed = @stat($FD);
               if (
                  is_string($info)
                  && preg_match(
                     '/^lock:\s+\d+:\s+FLOCK\s+ADVISORY\s+WRITE\s+(\d+)\s+[0-9a-f]+:[0-9a-f]+:'
                        . (string) $before['ino'] . '\s+0\s+EOF\s*$/mi',
                     $info,
                     $locks,
                  ) === 1
                  && (int) $locks[1] === ($parent ?? $PID)
                  // @phpstan-ignore function.alreadyNarrowedType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  && is_array($confirmed)
                  && $confirmed['dev'] === $before['dev']
                  && $confirmed['ino'] === $before['ino']
               ) {
                  $bound = true;
                  break;
               }
            }
         }
         finally {
            closedir($Directory);
         }
      }

      $after = @lstat($this->pidLockFile);

      return $bound
         // @phpstan-ignore function.alreadyNarrowedType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
         && is_array($after)
         && $after['dev'] === $before['dev']
         && $after['ino'] === $before['ino']
         && ((int) $after['mode'] & 0170000) === 0100000
         && ((int) $after['mode'] & 0777) === 0600
         && $after['uid'] === $before['uid'];
   }

   /**
    * Confirm through the kernel's system-wide lock table that a PID holds the
    * exclusive `flock` covering an inode.
    *
    * This is the fallback for `authenticate()` when `/proc/<pid>/fd` is
    * unreadable. `/proc/locks` publishes the same kernel bookkeeping as
    * `fdinfo` without the dumpability restriction, so a non-dumpable server
    * stays verifiable — and therefore stoppable — by its own owner.
    *
    * It proves the lock exists and names its holder, but cannot prove the
    * inspected PID inherited the descriptor. Workers are consequently only ever
    * accepted alongside the caller's `PPid`/UID checks, which already bind them
    * to the very master named here.
    *
    * The device columns are deliberately not compared: filesystems such as
    * btrfs report anonymous devices that never match `stat()`, which is why the
    * per-descriptor path re-verifies identity through `stat()` instead.
    *
    * @param int $holder PID that must hold the lock.
    * @param int $inode Inode the lock must cover.
    */
   private function confirm (int $holder, int $inode): bool
   {
      $locks = @file_get_contents('/proc/locks');
      if (is_string($locks) === false) {
         return false;
      }

      // : Blocked waiters are printed as `<id>: -> FLOCK ...`, so requiring
      //   `FLOCK` immediately after the entry id never counts a pending lock.
      return preg_match(
         '/^\d+:\s+FLOCK\s+ADVISORY\s+WRITE\s+' . $holder
            . '\s+[0-9a-f]+:[0-9a-f]+:' . $inode . '\s+0\s+EOF\s*$/mi',
         $locks,
      ) === 1;
   }

   /**
    * Transfer ownership of this instance's state files to the given user/group.
    * Must be called while the process still has privileges (e.g. root)
    * before demoting, so the demoted user can later rewrite/tombstone them.
    *
    * The shared `pids/` directory deliberately belongs to the trusted storage
    * administrator. Handing it to one runtime UID would let that identity
    * replace or remove every other service's state and lock pathnames. clean()
    * therefore clears owned PID/command inodes in place instead of requiring
    * directory writes.
    *
    * @param int $UID
    * @param int $GID
    *
    * @return bool Whether every existing regular state file was handed off.
    */
   public function own (int $UID, int $GID): bool
   {
      // ? Re-run immediately before handoff as a final identity/mode check and
      //   to repair a legacy runtime-owned directory on an upgraded root boot.
      if ($this->guard() === false || $this->protect($this->discover) !== null) {
         return false;
      }
      $pids = rtrim($this->pidsDir, '/');
      $directory = @lstat($pids);
      if (
         is_array($directory) === false
         || ((int) $directory['mode'] & 0170000) !== 0040000
      ) {
         return false;
      }

      foreach ([$this->pidFile, $this->pidLockFile, $this->commandFile] as $file) {
         $before = @lstat($file);
         // ? A state file may not exist yet (workers can demote before the
         //   final master publishes its PID document). The master performs its
         //   own handoff after save(), so absence here is valid.
         if ($before === false) {
            continue;
         }
         if (
            ((int) $before['mode'] & 0170000) !== 0100000
            || @lchown($file, $UID) === false
            || @lchgrp($file, $GID) === false
         ) {
            return false;
         }
         $after = @lstat($file);
         if (
            // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
            is_array($after) === false
            || $before['dev'] !== $after['dev']
            || $before['ino'] !== $after['ino']
            || ((int) $after['mode'] & 0170000) !== 0100000
            || (int) $after['uid'] !== $UID
            || (int) $after['gid'] !== $GID
         ) {
            return false;
         }
      }

      $after = @lstat($pids);

      // ! The directory itself must remain the exact same inode, owner and
      //   group throughout the handoff. Only the per-instance regular files
      //   are delegated to the runtime identity.
      // @phpstan-ignore function.alreadyNarrowedType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
      return is_array($after)
         && $directory['dev'] === $after['dev']
         && $directory['ino'] === $after['ino']
         && $directory['uid'] === $after['uid']
         && $directory['gid'] === $after['gid']
         && ((int) $after['mode'] & 0170000) === 0040000;
   }

   /**
    * Clean the replaceable per-project state (PID and command).
    *
    * The lock inode deliberately remains in place. Unlinking a flock file after
    * unlock lets a concurrent opener retain the old inode while a third process
    * creates and locks a new inode under the same path, defeating exclusivity.
    * PID and command inodes normally remain too: after privilege demotion their
    * owner can truncate them, but cannot safely receive write permission on the
    * shared parent directory merely to unlink them. The trusted storage admin
    * may remove a foreign-owned state inode after a hard kill. An empty PID file
    * is a tombstone; check()/read() therefore report it as absent.
    *
    * Only the PID that acquired or adopted the exact exclusive lock may clean
    * state. Forked workers inherit the descriptor, but not cleanup authority.
    *
    * @return bool true when state was cleaned and the lock was released.
    */
   /**
    * Reclaim state inodes that no live process still holds.
    *
    * `clean()` tombstones the PID/command inodes but never removes the lock:
    * a demoted runtime UID owns the file yet cannot unlink from the shared
    * directory. Every distinct instance qualifier therefore leaves one lock
    * behind forever — one per client PID, one per server port — and nothing
    * ever reclaimed them. Left unbounded the directory reached 1,879 entries
    * here, which pushed new listener descriptors past `FD_SETSIZE`; there
    * `stream_select()` fails, the listener admission probe refuses, and the
    * server will not start at all.
    *
    * Liveness is decided by a non-blocking exclusive `flock`, never by parsing
    * the qualifier: that qualifier is as often a port as a PID, and the lock
    * is the only authority on whether an owner is still running. An entry
    * whose lock is free and whose mtime is older than `$minAge` is gone.
    *
    * @param int $minAge Seconds an entry must be untouched before it is swept.
    *
    * @return int Number of reclaimed entries.
    */
   public function sweep (int $minAge = self::ORPHAN_TTL): int
   {
      if ($this->guard() === false) {
         return 0;
      }
      if ($this->discover === true && $this->protect(true) !== null) {
         return 0;
      }

      // ? The same contract `tombstone()` enforces: a real, contained,
      //   non-symlinked directory this process administers.
      $pids = rtrim($this->pidsDir, '/');
      $directory = @lstat($pids);
      if (
         is_link($pids)
         || is_array($directory) === false
         || ((int) $directory['mode'] & 0170000) !== 0040000
         || (int) $directory['uid'] !== posix_geteuid()
         || ((int) $directory['mode'] & 0022) !== 0
      ) {
         return 0;
      }

      $handle = @opendir($this->pidsDir);
      if ($handle === false) {
         return 0;
      }

      // !
      $cutoff = time() - $minAge;
      $swept = 0;

      // @@
      while (($entry = readdir($handle)) !== false) {
         // ? `.`/`..` and any dotfile placeholder
         if ($entry[0] === '.' || str_ends_with($entry, '.lock') === false) {
            continue;
         }

         $lock = $this->pidsDir . $entry;

         // ? Never our own instance, and never a symlink
         if ($lock === $this->pidLockFile || is_link($lock) || is_file($lock) === false) {
            continue;
         }
         if ((int) @filemtime($lock) > $cutoff) {
            continue;
         }

         $probe = @fopen($lock, 'r+b');
         if ($probe === false) {
            continue;
         }

         // ? A live owner still holds it — leave everything alone.
         $free = @flock($probe, LOCK_EX | LOCK_NB);
         if ($free) {
            @flock($probe, LOCK_UN);
         }
         @fclose($probe);

         if ($free === false) {
            continue;
         }

         // @ One instance owns five inodes: the lock, its PID and command
         //   files, the downloads counter and the live-log tap socket keyed
         //   to the same identity.
         $id = substr($entry, 0, -5);
         @unlink($lock);
         @unlink("{$this->pidsDir}{$id}.json");
         @unlink("{$this->pidsDir}{$id}.command");
         @unlink("{$this->pidsDir}{$id}.lock.downloads");
         @unlink("{$this->pidsDir}{$id}.logs.sock");
         $swept++;
      }

      rewinddir($handle);

      // @@ A previous sweep (or an administrator) may have removed the lock
      //    while leaving its siblings behind. Without this they would never be
      //    reclaimed, because the pass above is keyed on the lock.
      while (($entry = readdir($handle)) !== false) {
         if ($entry[0] === '.') {
            continue;
         }

         $suffix = strrpos($entry, '.');
         if ($suffix === false) {
            continue;
         }

         $extension = substr($entry, $suffix + 1);
         if (
            str_starts_with($extension, 'reclaim-')
            && $suffix > 5
            && str_ends_with(substr($entry, 0, $suffix), '.lock')
         ) {
            $file = "{$this->pidsDir}{$entry}";
            clearstatcache(true, $file);
            $pre = @lstat($file);
            if (
               is_array($pre) === false
               || ((int) $pre['mode'] & 0170000) !== 0100000
               || (int) $pre['mtime'] > $cutoff
            ) {
               continue;
            }
            $probe = @fopen($file, 'r+b');
            if ($probe === false) {
               continue;
            }
            $free = @flock($probe, LOCK_EX | LOCK_NB);
            if ($free) {
               clearstatcache(true, $file);
               $opened = @fstat($probe);
               $current = @lstat($file);
               if (
                  is_array($opened)
                  && is_array($current)
                  && ((int) $current['mode'] & 0170000) === 0100000
                  && $opened['dev'] === $current['dev']
                  && $opened['ino'] === $current['ino']
                  && (int) $opened['mtime'] <= $cutoff
               ) {
                  if (@unlink($file)) {
                     $swept++;
                  }
               }
               @flock($probe, LOCK_UN);
            }
            @fclose($probe);
            continue;
         }
         if (
            $extension !== 'json' && $extension !== 'command'
            && $extension !== 'downloads' && $extension !== 'sock'
         ) {
            continue;
         }

         $id = match ($extension) {
            'downloads' => substr($entry, 0, -15),
            'sock'      => substr($entry, 0, -10),
            default     => substr($entry, 0, $suffix)
         };
         if ($id === '' || is_file("{$this->pidsDir}{$id}.lock")) {
            continue;
         }

         $file = $this->pidsDir . $entry;
         if (
            is_link($file)
            // ? A tap socket is not a regular file — probe it by existence
            || ($extension === 'sock' ? file_exists($file) === false : is_file($file) === false)
            || (int) @filemtime($file) > $cutoff
         ) {
            continue;
         }

         @unlink($file);
         $swept++;
      }

      closedir($handle);

      // :
      return $swept;
   }

   public function clean (): bool
   {
      $Handle = $this->lockHandle;
      if (
         $this->locked === false
         || $Handle === null
         || $this->ownerPID !== posix_getpid()
         || $this->guard() === false
         || ($this->discover === true && $this->protect(true) !== null)
         || $this->verify($Handle) === false
      ) {
         return false;
      }

      $this->torn = false;

      $command = $this->tombstone($this->commandFile);
      $PID = $this->tombstone($this->pidFile);
      $unlocked = $this->lock(LOCK_UN);

      return $command && $PID && $unlocked;
   }

   /** Clear an existing owned state inode without requiring parent-directory writes. */
   private function tombstone (string $file): bool
   {
      if (is_link($file)) {
         return false;
      }
      if (is_file($file) === false) {
         return true;
      }
      if ($this->rewrite($file, '')) {
         return true;
      }

      // ? A project/storage administrator can own the protected directory but
      //   not a state file delegated to another runtime UID (e.g. cleanup after
      //   SIGKILL). It already has pathname authority by contract, so allow it
      //   to remove only a still-regular, contained PID/command inode when an
      //   in-place tombstone is impossible. The lock file never takes this path.
      $root = $this->project !== ''
         ? rtrim(BOOTGLY_STORAGE_DIR, '/') . "/projects/{$this->project}"
         : rtrim(BOOTGLY_STORAGE_DIR, '/');
      $storage = @lstat($root);
      $directory = @lstat(rtrim($this->pidsDir, '/'));
      $state = @lstat($file);
      if (
         str_starts_with($file, $this->pidsDir) === false
         || is_array($storage) === false
         || is_array($directory) === false
         || is_array($state) === false
         || ((int) $state['mode'] & 0170000) !== 0100000
         || $directory['uid'] !== $storage['uid']
         || (int) $directory['uid'] !== posix_geteuid()
         || ((int) $directory['mode'] & 0022) !== 0
      ) {
         return false;
      }

      return @unlink($file);
   }

   /**
    * Create the process state directory (and project subtree when mounted)
    * without leaving group-write bits behind under a permissive umask or
    * stripping a shared POSIX group ACL mask, and never traversing a symlink.
    */
   private function prepare (): void
   {
      $this->prepareReason = '';
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $pids = rtrim($this->pidsDir, '/');
      $EUID = posix_geteuid();
      $rootState = @lstat('/');
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;
      $trustedOwners = $EUID === 0 ? [0, $rootUID] : [0, $rootUID, $EUID];

      // ?: Unmounted / legacy kit-level `storage/pids/`
      if ($this->project === '') {
         if (is_link($storage) || is_link($pids)) {
            return;
         }
         $storageState = @lstat($storage);
         if (is_array($storageState)) {
            $storageMode = (int) $storageState['mode'];
            if (
               ($storageMode & 0170000) !== 0040000
               || ($storageMode & 0002) !== 0
               || (($storageMode & 0020) !== 0 && ($storageMode & 01000) === 0)
               || in_array((int) $storageState['uid'], $trustedOwners, true) === false
            ) {
               return;
            }
         }
         if (@lstat($pids) === false) {
            $previousMask = umask(0022);
            try {
               @mkdir($pids, 0755, true);
            }
            finally {
               umask($previousMask);
            }
         }

         return;
      }

      // !
      $projects = "{$storage}/projects";
      $projectRoot = "{$projects}/{$this->project}";

      // ? Never create inside a symlinked ancestor or pids leaf (protect() reports it)
      if (
         is_link($storage)
         || is_link($projects)
         || is_link($projectRoot)
         || is_link($pids)
      ) {
         return;
      }

      // ? Validate pre-existing kit storage/ and storage/projects/ — when storage/
      //   is missing on a fresh kit, let Context::prepare() create it safely
      foreach ([$storage, $projects] as $ancestor) {
         $state = @lstat($ancestor);
         if (is_array($state) === false) {
            continue;
         }
         $modeBits = (int) $state['mode'];
         if (
            ($modeBits & 0170000) !== 0040000
            || ($modeBits & 0002) !== 0
            || (($modeBits & 0020) !== 0 && ($modeBits & 01000) === 0)
            || in_array((int) $state['uid'], $trustedOwners, true) === false
         ) {
            return;
         }
      }

      $projectState = @lstat($projectRoot);
      if (is_array($projectState)) {
         if (
            ((int) $projectState['mode'] & 0170000) !== 0040000
            || ((int) $projectState['mode'] & 0022) !== 0
            || in_array((int) $projectState['uid'], $trustedOwners, true) === false
         ) {
            return;
         }
      }

      // @ Ensure `storage/`, `storage/projects` and `storage/projects/<scope>` exist
      //   with safe multi-user permissions without stripping a group ACL mask
      if (Context::prepare($this->pidsDir) === false) {
         $this->prepareReason = Context::$reason;

         return;
      }

      clearstatcache(true, $pids);
      if (is_link($pids) === false && @lstat($pids) === false) {
         $previousMask = umask(0022);
         try {
            @mkdir($pids, 0755);
         }
         finally {
            umask($previousMask);
         }
      }
   }

   /**
    * Verify that `pids/` and every storage ancestor under this state scope are
    * plain paths (never symbolic links) immediately before a mutating
    * filesystem operation.
    *
    * @phpstan-impure Filesystem symlink state can change between checks.
    */
   private function guard (): bool
   {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $pids = rtrim($this->pidsDir, '/');
      $paths = $this->project !== ''
         ? [$storage, "{$storage}/projects", "{$storage}/projects/{$this->project}", $pids]
         : [$storage, $pids];

      foreach ($paths as $path) {
         clearstatcache(true, $path);
         if (is_link($path)) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Validate the state directory and reclaim legacy ownership on a
    * privileged launch. Its trusted owner/group are inherited from the project
    * storage root (when mounted) or kit storage root (when unmounted),
    * preserving an ordinary non-root administrator's ability to create new
    * instances without granting a distinct runtime UID authority over another
    * project's pathnames.
    *
    * @param bool $enforceOwner Enforce trusted ancestor/project ownership even on a discovery-mode State.
    *
    * @return null|string `null` when the directory is safe; otherwise the
    *    check that refused it, naming the offending path (for the operator).
    */
   private function protect (bool $enforceOwner = false): null|string
   {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $pids = rtrim($this->pidsDir, '/');
      $EUID = posix_geteuid();
      $checkOwner = $this->discover === false || $enforceOwner === true;
      $rootState = @lstat('/');
      $rootUID = is_array($rootState) ? (int) $rootState['uid'] : 0;
      $trustedOwners = $EUID === 0 ? [0, $rootUID] : [0, $rootUID, $EUID];
      $ownerReason = $EUID === 0 ? 'is not root' : "is neither root nor effective user ({$EUID})";

      if ($this->project !== '') {
         $projects = "{$storage}/projects";
         $projectRoot = "{$projects}/{$this->project}";

         // ? Never follow a link at any level.
         foreach ([$storage, $projects, $projectRoot, $pids] as $path) {
            clearstatcache(true, $path);
            if (is_link($path)) {
               return "symbolic link: {$path}";
            }
         }

         // ? Kit-level storage/ and storage/projects/ may carry a sticky
         //   group-writable mode (e.g. 1775 under a shared group ACL); world-writable
         //   (even with sticky) and non-sticky group-writable are always refused.
         foreach ([$storage, $projects] as $ancestor) {
            $state = @lstat($ancestor);
            if (is_array($state) === false) {
               return "cannot be inspected (lstat failed): {$ancestor}";
            }
            $modeBits = (int) $state['mode'];
            if (($modeBits & 0170000) !== 0040000) {
               return "not a directory: {$ancestor}";
            }
            if (($modeBits & 0002) !== 0) {
               $mode = decoct($modeBits & 07777);
               return "world-writable (0{$mode}): {$ancestor}";
            }
            if (($modeBits & 0020) !== 0 && ($modeBits & 01000) === 0) {
               $mode = decoct($modeBits & 07777);
               return "group/world-writable without sticky bit (0{$mode}): {$ancestor}";
            }
            if ($checkOwner && in_array((int) $state['uid'], $trustedOwners, true) === false) {
               return "owner {$state['uid']} {$ownerReason}: {$ancestor}";
            }
         }

         // ? The project's own storage root is its trusted administrator:
         //   a real directory nobody else may write into, owned by root (on a
         //   root launch) or by root/effective user (on a non-root launch).
         $administrator = @lstat($projectRoot);
         if (is_array($administrator) === false) {
            return "cannot be inspected (lstat failed): {$projectRoot}";
         }
         if (((int) $administrator['mode'] & 0170000) !== 0040000) {
            return "not a directory: {$projectRoot}";
         }
         if (((int) $administrator['mode'] & 0022) !== 0) {
            $mode = decoct((int) $administrator['mode'] & 07777);
            return "group/world-writable (0{$mode}): {$projectRoot}";
         }
         if ($checkOwner && in_array((int) $administrator['uid'], $trustedOwners, true) === false) {
            return "owner {$administrator['uid']} {$ownerReason}: {$projectRoot}";
         }
      }
      else {
         // ? Never follow a link at either level.
         foreach ([$storage, $pids] as $path) {
            clearstatcache(true, $path);
            if (is_link($path)) {
               return "symbolic link: {$path}";
            }
         }
         // ? The storage root is the trusted administrator: a real directory
         //   that nobody else may write into.
         $administrator = @lstat($storage);
         if (is_array($administrator) === false) {
            return "cannot be inspected (lstat failed): {$storage}";
         }
         if (((int) $administrator['mode'] & 0170000) !== 0040000) {
            return "not a directory: {$storage}";
         }
         $adminMode = (int) $administrator['mode'];
         if (($adminMode & 0002) !== 0) {
            $mode = decoct($adminMode & 07777);
            // ! 0777 loses both bits at once: `o-w` alone would leave 0775, refused below
            $remedy = ($adminMode & 01020) === 0020 ? 'go-w' : 'o-w';
            $path = Context::quote($storage);
            return "world-writable (0{$mode}; chmod {$remedy} {$path}): {$storage}";
         }
         if (($adminMode & 0020) !== 0 && ($adminMode & 01000) === 0) {
            $mode = decoct($adminMode & 07777);
            $path = Context::quote($storage);
            return "group-writable without sticky bit (0{$mode}; chmod +t {$path} (1775) or chmod g-w {$path}): {$storage}";
         }
         if ($checkOwner && in_array((int) $administrator['uid'], $trustedOwners, true) === false) {
            return "owner {$administrator['uid']} {$ownerReason}: {$storage}";
         }
      }

      $before = @lstat($pids);
      if (is_array($before) === false) {
         return "cannot be inspected (lstat failed): {$pids}";
      }
      if (((int) $before['mode'] & 0170000) !== 0040000) {
         return "not a directory: {$pids}";
      }
      if (
         ((int) $before['mode'] & 01000) !== 0
         && ($this->discover === true || $EUID !== 0)
      ) {
         return "quarantined after failed reclaim: {$pids}";
      }

      $healthy = in_array((int) $before['uid'], $trustedOwners, true)
         && (int) $before['uid'] === (int) $administrator['uid']
         && (int) $before['gid'] === (int) $administrator['gid']
         && ((int) $before['mode'] & 07777) === 0755;

      // @ Reclaim a legacy runtime-owned directory on a privileged launch
      //   (never during read-only discovery, and never via pathname chmod).
      if ($this->discover === false && $EUID === 0 && $healthy === false) {
         $storageAbs = realpath(dirname($pids));
         $reclaimDir = is_string($storageAbs) ? $storageAbs : '';
         $previous = getcwd();
         if (@chdir($pids) === false) {
            return "chdir failed: {$pids}";
         }
         $ReclaimLock = null;
         try {
            clearstatcache(true);
            $here = @lstat('.');
            if (
               is_array($here) === false
               || $here['dev'] !== $before['dev']
               || $here['ino'] !== $before['ino']
            ) {
               return "replaced while being checked: {$pids}";
            }
            clearstatcache(true, '.reclaim-quarantine');
            if (@lstat('.reclaim-quarantine') !== false) {
               return "quarantined after failed reclaim: {$pids}";
            }
            $needsAudit = in_array((int) $here['uid'], $trustedOwners, true) === false
               || ((int) $here['mode'] & 0022) !== 0
               || ((int) $here['mode'] & 01000) !== 0;
            if ($needsAudit === true) {
               // @ Serialize concurrent privileged legacy reclaims on a lock inside
               //   a root-only 0700 guard directory (`<storage>/.pids-reclaim/lock`).
               //   `mkdir(..., 0700)` applies mode 0700 atomically to the kernel
               //   (intersecting any POSIX default ACL mask to `mask::---`), closing
               //   both default-ACL `0664` creation windows and unprivileged `flock`
               //   squatting without `link()`/`rename()` races.
               $reclaimStat = $reclaimDir !== '' ? @lstat($reclaimDir) : false;
               $reclaimMode = is_array($reclaimStat) ? (int) $reclaimStat['mode'] : 0;
               $canSerialize = is_array($reclaimStat)
                  && $reclaimStat['dev'] === $administrator['dev']
                  && $reclaimStat['ino'] === $administrator['ino']
                  && ($reclaimMode & 0170000) === 0040000
                  && (int) $reclaimStat['uid'] === 0
                  && (
                     ($reclaimMode & 0022) === 0
                     || (($reclaimMode & 01020) === 01020 && ($reclaimMode & 0002) === 0)
                  );
               if ($canSerialize === false) {
                  $reclaimTarget = $reclaimDir !== '' ? $reclaimDir : dirname($pids);

                  return "cannot serialize reclaim: {$reclaimTarget}";
               }

               $reclaimLockDir = "{$reclaimDir}/.pids-reclaim";
               $reclaimLockPath = "{$reclaimLockDir}/lock";
               clearstatcache(true, $reclaimLockDir);
               $dirStat = @lstat($reclaimLockDir);
               if ($dirStat === false) {
                  $previousMask = umask(0077);
                  try {
                     @mkdir($reclaimLockDir, 0700);
                  }
                  finally {
                     umask($previousMask);
                  }
                  clearstatcache(true, $reclaimLockDir);
                  // @phpstan-ignore identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  $dirStat = @lstat($reclaimLockDir);
                  if ($dirStat === false) {
                     return "cannot create reclaim lock directory: {$reclaimLockDir}";
                  }
               }
               if (((int) $dirStat['mode'] & 0170000) === 0120000) {
                  return "cannot serialize reclaim (symbolic link): {$reclaimLockDir}";
               }
               if (
                  ((int) $dirStat['mode'] & 0170000) !== 0040000
                  || (int) $dirStat['uid'] !== 0
                  || ((int) $dirStat['mode'] & 05777) !== 0700
               ) {
                  return "cannot serialize reclaim: {$reclaimLockDir}";
               }

               $openFailures = 0;
               $deadline = hrtime(true) + 5_000_000_000;
               while (hrtime(true) < $deadline) {
                  clearstatcache(true, $reclaimLockDir);
                  $dirCheck = @lstat($reclaimLockDir);
                  if (
                     is_array($dirCheck) === false
                     || $dirCheck['dev'] !== $dirStat['dev']
                     || $dirCheck['ino'] !== $dirStat['ino']
                     || ((int) $dirCheck['mode'] & 0170000) !== 0040000
                     || (int) $dirCheck['uid'] !== 0
                     || ((int) $dirCheck['mode'] & 05777) !== 0700
                  ) {
                     return "cannot serialize reclaim: {$reclaimLockDir}";
                  }

                  clearstatcache(true, $reclaimLockPath);
                  $lockBefore = @lstat($reclaimLockPath);
                  if (is_array($lockBefore)) {
                     if (((int) $lockBefore['mode'] & 0170000) === 0120000) {
                        return "cannot serialize reclaim (symbolic link): {$reclaimLockPath}";
                     }
                     if (
                        ((int) $lockBefore['mode'] & 0170000) !== 0100000
                        || (int) $lockBefore['nlink'] !== 1
                        || (int) $lockBefore['uid'] !== 0
                     ) {
                        return "cannot lock reclaim sibling: {$reclaimLockPath}";
                     }
                  }

                  $previousMask = umask(0077);
                  try {
                     $ReclaimHandle = @fopen($reclaimLockPath, 'c+b');
                  }
                  finally {
                     umask($previousMask);
                  }
                  if ($ReclaimHandle === false) {
                     $openFailures++;
                     if ($openFailures >= 3) {
                        return "cannot open reclaim lock: {$reclaimLockPath}";
                     }
                     usleep(5_000);
                     continue;
                  }
                  $openFailures = 0;

                  $lockOpened = @fstat($ReclaimHandle);
                  if (
                     is_array($lockOpened) === false
                     || ((int) $lockOpened['mode'] & 0170000) !== 0100000
                     || (int) $lockOpened['nlink'] !== 1
                     || (int) $lockOpened['uid'] !== 0
                     || (
                        is_array($lockBefore)
                        && ($lockOpened['dev'] !== $lockBefore['dev'] || $lockOpened['ino'] !== $lockBefore['ino'])
                     )
                  ) {
                     fclose($ReclaimHandle);

                     return "cannot lock reclaim sibling: {$reclaimLockPath}";
                  }
                  if ($this->seal($ReclaimHandle, $reclaimLockPath) === false) {
                     fclose($ReclaimHandle);

                     return "cannot seal reclaim lock: {$reclaimLockPath}";
                  }
                  if (flock($ReclaimHandle, LOCK_EX | LOCK_NB) === false) {
                     fclose($ReclaimHandle);
                     usleep(5_000);
                     continue;
                  }

                  clearstatcache(true, $reclaimLockDir);
                  $dirAfter = @lstat($reclaimLockDir);
                  clearstatcache(true, $reclaimLockPath);
                  $lockAfter = @lstat($reclaimLockPath);
                  if (
                     is_array($dirAfter) === false
                     || $dirAfter['dev'] !== $dirStat['dev']
                     || $dirAfter['ino'] !== $dirStat['ino']
                     || ((int) $dirAfter['mode'] & 0170000) !== 0040000
                     || (int) $dirAfter['uid'] !== 0
                     || ((int) $dirAfter['mode'] & 05777) !== 0700
                     || is_array($lockAfter) === false
                     || $lockAfter['dev'] !== $lockOpened['dev']
                     || $lockAfter['ino'] !== $lockOpened['ino']
                     || ((int) $lockAfter['mode'] & 0170000) !== 0100000
                     || (int) $lockAfter['nlink'] !== 1
                     || (int) $lockAfter['uid'] !== 0
                     || ((int) $lockAfter['mode'] & 07777) !== 0600
                  ) {
                     flock($ReclaimHandle, LOCK_UN);
                     fclose($ReclaimHandle);

                     return "cannot lock reclaim sibling: {$reclaimLockPath}";
                  }

                  $ReclaimLock = $ReclaimHandle;
                  // ! Re-check the pinned directory inode under the lock; another
                  //   starter may have already reclaimed or quarantined it.
                  clearstatcache(true);
                  $here = @lstat('.');
                  if (
                     is_array($here) === false
                     || $here['dev'] !== $before['dev']
                     || $here['ino'] !== $before['ino']
                  ) {
                     return "replaced while being checked: {$pids}";
                  }
                  clearstatcache(true, '.reclaim-quarantine');
                  // @phpstan-ignore notIdentical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  if (@lstat('.reclaim-quarantine') !== false) {
                     return "quarantined after failed reclaim: {$pids}";
                  }
                  if (((int) $here['mode'] & 01000) !== 0) {
                     return "quarantined after failed reclaim: {$pids}";
                  }
                  $needsAudit = in_array((int) $here['uid'], $trustedOwners, true) === false
                     || ((int) $here['mode'] & 0022) !== 0;
                  if ($needsAudit === true) {
                     $auditRefusal = $this->audit($pids, $trustedOwners, 'before');
                     if ($auditRefusal !== null) {
                        return $auditRefusal;
                     }
                  }
                  break;
               }
               if ($ReclaimLock === null) {
                  return "cannot lock reclaim sibling (timed out): {$reclaimLockPath}";
               }
            }
            if ($needsAudit === true) {
               // @ Lock out all non-root writers (including non-root $administrator)
               //   with root-owned sticky 01700 BEFORE running audit('after').
               if (@chmod('.', 01700) === false) {
                  return "chmod failed: {$pids}";
               }
               if (@lchown('.', 0) === false) {
                  return "lchown failed: {$pids}";
               }
               if (@chmod('.', 01700) === false) {
                  return "chmod failed: {$pids}";
               }
               if (@lchgrp('.', 0) === false) {
                  return "lchgrp failed: {$pids}";
               }
               clearstatcache(true);
               $here = @lstat('.');
               if (
                  // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  is_array($here) === false
                  || $here['dev'] !== $before['dev']
                  || $here['ino'] !== $before['ino']
               ) {
                  return "replaced while being checked: {$pids}";
               }
               if (
                  (int) $here['uid'] !== 0
                  || (int) $here['gid'] !== 0
                  || ((int) $here['mode'] & 07777) !== 01700
               ) {
                  return "metadata update failed: {$pids}";
               }
               // ? Re-audit while 0:0 01700 is durably active on disk; leave 0:0 01700 on failure
               $auditRefusal = $this->audit($pids, $trustedOwners, 'after');
               if ($auditRefusal !== null) {
                  $quarantineLabel = "mode 01700 on {$pids}";
                  $markerExists = false;
                  $previousMask = umask(0077);
                  try {
                     $Handle = @fopen('.reclaim-quarantine', 'xb');
                     if (is_resource($Handle)) {
                        @fclose($Handle);
                        $markerExists = true;
                     }
                  }
                  finally {
                     umask($previousMask);
                  }
                  if ($markerExists === false) {
                     clearstatcache(true, '.reclaim-quarantine');
                     // @phpstan-ignore notIdentical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                     $markerExists = @lstat('.reclaim-quarantine') !== false;
                  }
                  if ($markerExists === true) {
                     $quarantineLabel = "{$pids}/.reclaim-quarantine and mode 01700 on {$pids}";
                  }

                  return "{$auditRefusal} (quarantined: {$quarantineLabel})";
               }
               if ((int) $administrator['uid'] !== 0 && @lchown('.', (int) $administrator['uid']) === false) {
                  return "lchown failed: {$pids}";
               }
               if ((int) $administrator['gid'] !== 0 && @lchgrp('.', (int) $administrator['gid']) === false) {
                  return "lchgrp failed: {$pids}";
               }
               if (@chmod('.', 0755) === false) {
                  return "chmod failed: {$pids}";
               }
               clearstatcache(true);
               $here = @lstat('.');
               if (
                  // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  is_array($here) === false
                  || $here['dev'] !== $before['dev']
                  || $here['ino'] !== $before['ino']
               ) {
                  return "replaced while being checked: {$pids}";
               }
               if (
                  (int) $here['uid'] !== (int) $administrator['uid']
                  || (int) $here['gid'] !== (int) $administrator['gid']
                  || ((int) $here['mode'] & 07777) !== 0755
               ) {
                  return "metadata update failed: {$pids}";
               }
            }
            else {
               $needsMetadata = (int) $here['uid'] !== (int) $administrator['uid']
                  || (int) $here['gid'] !== (int) $administrator['gid']
                  || ((int) $here['mode'] & 07777) !== 0755;
               if ($needsMetadata === true) {
                  if (@lchown('.', (int) $administrator['uid']) === false) {
                     return "lchown failed: {$pids}";
                  }
                  if (@chmod('.', 0755) === false) {
                     return "chmod failed: {$pids}";
                  }
                  if (@lchgrp('.', (int) $administrator['gid']) === false) {
                     return "lchgrp failed: {$pids}";
                  }
                  clearstatcache(true);
                  $here = @lstat('.');
               }
               if (
                  // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
                  is_array($here) === false
                  || $here['dev'] !== $before['dev']
                  || $here['ino'] !== $before['ino']
               ) {
                  return "replaced while being checked: {$pids}";
               }
               if (
                  (int) $here['uid'] !== (int) $administrator['uid']
                  || (int) $here['gid'] !== (int) $administrator['gid']
                  || ((int) $here['mode'] & 0022) !== 0
                  || ((int) $here['mode'] & 01000) !== 0
               ) {
                  return "metadata update failed: {$pids}";
               }
            }
         }
         finally {
            if (is_resource($ReclaimLock)) {
               flock($ReclaimLock, LOCK_UN);
               fclose($ReclaimLock);
            }
            if (is_string($previous) === false || @chdir($previous) === false) {
               @chdir('/');
            }
         }
      }

      // ? Re-check the same inode after any repair.
      $after = @lstat($pids);
      if (
         // @phpstan-ignore function.alreadyNarrowedType, identical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
         is_array($after) === false
         || $before['dev'] !== $after['dev']
         || $before['ino'] !== $after['ino']
         || ((int) $after['mode'] & 0170000) !== 0040000
      ) {
         return "replaced while being checked: {$pids}";
      }
      if (((int) $after['mode'] & 01000) !== 0) {
         return "quarantined after failed reclaim: {$pids}";
      }
      if (((int) $after['mode'] & 0022) !== 0) {
         $mode = decoct((int) $after['mode'] & 07777);
         return "group/world-writable (0{$mode}): {$pids}";
      }
      if (
         $after['uid'] !== $administrator['uid']
         || $after['gid'] !== $administrator['gid']
      ) {
         $owner = "{$after['uid']}:{$after['gid']}";
         $trusted = "{$administrator['uid']}:{$administrator['gid']}";
         $label = $this->project !== '' ? 'project storage root\'s' : 'storage root\'s';
         return "owner {$owner} differs from the {$label} {$trusted}: {$pids}";
      }
      clearstatcache(true, "{$pids}/.reclaim-quarantine");
      if (@lstat("{$pids}/.reclaim-quarantine") !== false) {
         return "quarantined after failed reclaim: {$pids}";
      }

      // :
      return null;
   }

   /**
    * Verify every entry in the current working directory (`pids/`) is owned
    * by a trusted root owner during a privileged reclaim.
    *
    * @param list<int> $trustedOwners
    */
   private function audit (string $pids, array $trustedOwners, string $when): null|string
   {
      $Handle = @opendir('.');
      if ($Handle === false) {
         return "cannot inspect entries {$when} reclaim: {$pids}";
      }
      try {
         while (($entry = readdir($Handle)) !== false) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            clearstatcache(true, $entry);
            $entryStat = @lstat($entry);
            if (
               is_array($entryStat) === false
               || in_array((int) $entryStat['uid'], $trustedOwners, true) === false
            ) {
               return "contains non-root entry {$when} reclaim: {$pids}/{$entry}";
            }
         }
      }
      finally {
         closedir($Handle);
      }

      // :
      return null;
   }

   /** @return resource|null Open a regular lock file without following links. */
   private function open (string $file): mixed
   {
      if ($this->guard() === false) {
         return null;
      }
      if ($this->discover === true && $this->protect(true) !== null) {
         return null;
      }
      clearstatcache(true, $file);
      if (is_link($file)) {
         return null;
      }

      $before = @lstat($file);
      $previousMask = umask(0077);
      try {
         $Handle = $before === false
            ? @fopen($file, 'x+b')
            : @fopen($file, 'c+b');
         // @phpstan-ignore identical.alwaysTrue (intentional final-link race recheck)
         if ($Handle === false && $before === false && is_link($file) === false) {
            // Another safe creator may have won the exclusive race.
            // @phpstan-ignore function.impossibleType (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
            $before = @lstat($file);
            $Handle = @fopen($file, 'c+b');
         }
      }
      finally {
         umask($previousMask);
      }
      if ($Handle === false) {
         return null;
      }

      $opened = fstat($Handle);
      $after = @lstat($file);
      if (is_array($opened) === false || is_array($after) === false) {
         fclose($Handle);
         return null;
      }
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      $same = $opened['dev'] === $after['dev']
         && $opened['ino'] === $after['ino']
         && ((int) $opened['mode'] & 0170000) === 0100000
         && (int) $opened['nlink'] === 1
         && ($EUID < 0 || (int) $opened['uid'] === $EUID);
      if (is_array($before)) {
         $same = $same
            && $before['dev'] === $opened['dev']
            && $before['ino'] === $opened['ino'];
      }
      if ($same === false) {
         fclose($Handle);
         return null;
      }

      return $Handle;
   }

   /**
    * Atomically rotate a delegated (non-root) regular lock inode back to a
    * fresh root-owned 0600 inode on a privileged exclusive lock acquisition.
    *
    * @param int<0,7> $flag
    *
    * @return resource|bool|null The locked replacement handle, `false` when
    *    contended or refused, or `null` when normal `open()` should proceed.
    */
   private function reclaim (string $file, int $flag): mixed
   {
      if (
         ($flag & ~LOCK_NB) !== LOCK_EX
         || (function_exists('posix_geteuid') === true ? posix_geteuid() : -1) !== 0
      ) {
         return null;
      }
      $pids = rtrim($this->pidsDir, '/');
      if (dirname($file) !== $pids) {
         return null;
      }

      for ($attempt = 0; $attempt < 2; $attempt++) {
         clearstatcache(true, $file);
         $st = @lstat($file);
         if (
            is_array($st) === false
            || ((int) $st['mode'] & 0170000) !== 0100000
            || (int) $st['nlink'] < 1
            || (int) $st['uid'] === 0
         ) {
            return null;
         }

         if ($this->guard() === false) {
            return false;
         }
         if ($this->discover === true && $this->protect(true) !== null) {
            return false;
         }
         clearstatcache(true, $pids);
         $dir = @lstat($pids);
         if (
            is_link($pids)
            || is_array($dir) === false
            || ((int) $dir['mode'] & 0170000) !== 0040000
            || (int) $dir['uid'] !== 0
            || ((int) $dir['mode'] & 0022) !== 0
            || ((int) $dir['mode'] & 01000) !== 0
         ) {
            return false;
         }
         clearstatcache(true, "{$pids}/.reclaim-quarantine");
         if (@lstat("{$pids}/.reclaim-quarantine") !== false) {
            return false;
         }

         $Old = @fopen($file, 'r+b');
         if ($Old === false) {
            clearstatcache(true, $file);
            if (@lstat($file) === false) {
               return null;
            }
            continue;
         }
         $opened = @fstat($Old);
         if (
            is_array($opened) === false
            || ((int) $opened['mode'] & 0170000) !== 0100000
         ) {
            fclose($Old);

            return false;
         }
         if (
            $opened['dev'] !== $st['dev']
            || $opened['ino'] !== $st['ino']
            || (int) $opened['nlink'] < 1
         ) {
            fclose($Old);
            continue;
         }

         $lockFlag = ($flag & LOCK_NB) === LOCK_NB ? (LOCK_EX | LOCK_NB) : LOCK_EX;
         if (flock($Old, $lockFlag) === false) {
            fclose($Old);

            return false;
         }

         // ! Re-verify the locked inode is still the path target; a concurrent
         //   root reclaimer may have rotated it while we waited on LOCK_EX.
         clearstatcache(true, $file);
         $current = @lstat($file);
         if (
            is_array($current) === false
            || $current['dev'] !== $opened['dev']
            || $current['ino'] !== $opened['ino']
            || ((int) $current['mode'] & 0170000) !== 0100000
            || (int) $current['nlink'] < 1
         ) {
            flock($Old, LOCK_UN);
            fclose($Old);
            continue;
         }

         $tmpPath = "{$file}.reclaim-" . bin2hex(random_bytes(8));
         $previousMask = umask(0077);
         try {
            $New = @fopen($tmpPath, 'x+b');
         }
         finally {
            umask($previousMask);
         }
         if ($New === false) {
            flock($Old, LOCK_UN);
            fclose($Old);

            return false;
         }

         $renamed = false;
         $returned = false;
         try {
            if (flock($New, LOCK_EX | LOCK_NB) === false || $this->seal($New, $tmpPath) === false) {
               return false;
            }

            // ! Confirm directory & target inode once more before atomic replacement
            if ($this->guard() === false || ($this->discover === true && $this->protect(true) !== null)) {
               return false;
            }
            clearstatcache(true, $pids);
            $dirAfter = @lstat($pids);
            clearstatcache(true, "{$pids}/.reclaim-quarantine");
            clearstatcache(true, $file);
            $beforeRename = @lstat($file);
            if (
               is_link($pids)
               || is_array($dirAfter) === false
               || $dirAfter['dev'] !== $dir['dev']
               || $dirAfter['ino'] !== $dir['ino']
               || (int) $dirAfter['uid'] !== 0
               || ((int) $dirAfter['mode'] & 0022) !== 0
               || ((int) $dirAfter['mode'] & 01000) !== 0
               // @phpstan-ignore notIdentical.alwaysFalse (stat()/lstat() are never cached; PHPStan 2.3 remembers them until clearstatcache())
               || @lstat("{$pids}/.reclaim-quarantine") !== false
            ) {
               return false;
            }
            if (
               is_array($beforeRename) === false
               || $beforeRename['dev'] !== $opened['dev']
               || $beforeRename['ino'] !== $opened['ino']
               || ((int) $beforeRename['mode'] & 0170000) !== 0100000
               || (int) $beforeRename['nlink'] < 1
            ) {
               continue;
            }

            if (@rename($tmpPath, $file) === false) {
               return false;
            }
            $renamed = true;

            flock($Old, LOCK_UN);
            fclose($Old);
            $Old = null;

            if ($this->verify($New) === false) {
               return false;
            }

            $returned = true;

            // :
            return $New;
         }
         finally {
            if ($returned === false) {
               @flock($New, LOCK_UN);
               @fclose($New);
            }
            if ($renamed === false) {
               @unlink($tmpPath);
            }
            if ($Old !== null) {
               @flock($Old, LOCK_UN);
               @fclose($Old);
            }
         }
      }

      // :
      return false;
   }

   /**
    * Force the instance lock inode to the exact 0600 mode `authenticate()`
    * demands, on the descriptor `open()` already proved to be the regular
    * file it validated.
    *
    * @param resource $Handle
    */
   private function seal (mixed $Handle, null|string $path = null): bool
   {
      $path ??= $this->pidLockFile;
      $opened = @fstat($Handle);
      if (is_array($opened) === false) {
         return false;
      }
      $EUID = function_exists('posix_geteuid') === true ? posix_geteuid() : -1;
      if (
         (int) $opened['nlink'] !== 1
         || ($EUID >= 0 && (int) $opened['uid'] !== $EUID)
      ) {
         return false;
      }

      // ? Already exact
      if (((int) $opened['mode'] & 0777) === 0600) {
         return true;
      }

      // ? Only the owner can repair it, and never through a symlink or swapped/hardlinked path
      clearstatcache(true, $path);
      $current = @lstat($path);
      if (
         is_array($current) === false
         || $current['dev'] !== $opened['dev']
         || $current['ino'] !== $opened['ino']
         || ((int) $current['mode'] & 0170000) !== 0100000
         || (int) $current['nlink'] !== 1
         || ($EUID >= 0 && (int) $current['uid'] !== $EUID)
         || @chmod($path, 0600) === false
      ) {
         return false;
      }

      // ! Re-read the DESCRIPTOR, not the pathname: if the path was swapped
      //   between the checks, the mode this handle reports is unchanged and
      //   the seal fails closed.
      $sealed = @fstat($Handle);

      // :
      return is_array($sealed)
         && ((int) $sealed['mode'] & 0777) === 0600
         && (int) $sealed['nlink'] === 1
         && ($EUID < 0 || (int) $sealed['uid'] === $EUID);
   }

   /** @param resource $Handle */
   private function verify (mixed $Handle): bool
   {
      if (is_resource($Handle) === false) {
         return false;
      }
      clearstatcache(true, $this->pidLockFile);
      if (is_link($this->pidLockFile)) {
         return false;
      }

      $before = @lstat($this->pidLockFile);
      $opened = @fstat($Handle);
      clearstatcache(true, $this->pidLockFile);
      $after = @lstat($this->pidLockFile);

      return is_array($before)
         && is_array($opened)
         && is_array($after)
         && ((int) $before['mode'] & 0170000) === 0100000
         && ((int) $opened['mode'] & 0170000) === 0100000
         && ((int) $after['mode'] & 0170000) === 0100000
         && (int) $opened['nlink'] === 1
         && $before['dev'] === $opened['dev']
         && $before['ino'] === $opened['ino']
         && $after['dev'] === $opened['dev']
         && $after['ino'] === $opened['ino'];
   }

   /**
    * Rewrite an existing state inode in place when its directory is not writable.
    *
    * Tombstones (`$contents === ''`) truncate directly without reading prior
    * bytes or attempting rollback. Non-empty writes never pre-truncate: they
    * snapshot up to 64 KiB under the exclusive lock, overwrite from offset 0,
    * and truncate to the new length only after the full payload is written. A
    * failed write rolls back only the overwritten prefix (and shrinks back only
    * if the file grew), so the untouched tail stays intact even under
    * `RLIMIT_FSIZE`. When `$track` is true, rollback fails on a non-empty prior
    * document and this process holds the lock, `$this->torn` is set so
    * `check()` on the lock holder does not confuse a torn save with a tombstone
    * from `clean()`.
    */
   private function rewrite (string $file, string $contents, bool $track = false): bool
   {
      $Handle = $this->open($file);
      if ($Handle === null || flock($Handle, LOCK_EX) === false) {
         is_resource($Handle) && fclose($Handle);
         return false;
      }

      $written = false;
      $previous = null;
      $dirty = 0;
      $truncated = false;
      $attempted = false;
      $length = strlen($contents);
      try {
         // ? Tombstone (`clean()`): truncate directly without reading prior
         //   bytes or attempting rollback if flush/sync fails.
         if ($contents === '') {
            $written = @ftruncate($Handle, 0)
               && @fflush($Handle)
               && (!function_exists('fsync') || @fsync($Handle));
            if ($written && $track) {
               $this->torn = false;
            }

            return $written;
         }

         // @ Read the existing bytes (capped to `read()`'s 64 KiB limit) before
         //   touching offset 0 so a short write can roll back the overwritten prefix.
         if (@rewind($Handle) === false) {
            return false;
         }
         $existing = @stream_get_contents($Handle, 65537);
         if ($existing === false) {
            return false;
         }
         $previous = strlen($existing) <= 65536 ? $existing : null;

         if (@rewind($Handle) === false) {
            return false;
         }

         $offset = 0;
         while ($offset < $length) {
            $attempted = true;
            $bytes = @fwrite($Handle, substr($contents, $offset));
            if ($bytes === false || $bytes === 0) {
               break;
            }
            $offset += $bytes;
            $dirty = $offset;
         }

         // @ Truncate only after the full payload is written and flushed
         if ($offset === $length && @fflush($Handle)) {
            $sized = @ftruncate($Handle, $length);
            $truncated = $sized && ($previous === null || $length < strlen($previous));
            $written = $sized
               && @fflush($Handle)
               && (!function_exists('fsync') || @fsync($Handle));
         }
      }
      finally {
         try {
            // ! Measure how far the stream actually advanced in case a failing or
            //   throwing fwrite() moved the kernel offset before aborting.
            if ($written === false && $attempted) {
               try {
                  $position = @ftell($Handle);
                  if ($position === false) {
                     $dirty = max($dirty, $length);
                  }
                  else if ($position > $dirty) {
                     $dirty = $position;
                  }
               }
               catch (Throwable) {
                  $dirty = max($dirty, $length);
               }
            }

            // @ Surgical rollback on an incomplete or un-synced write: restore
            //   only the overwritten prefix so bytes past $dirty stay untouched
            //   (survives RLIMIT_FSIZE), unless a shrink already removed the tail.
            if ($written === false && $previous !== null && ($dirty > 0 || $truncated)) {
               $previousLength = strlen($previous);
               $restoreLength = $truncated ? $previousLength : min($dirty, $previousLength);
               $restored = false;
               try {
                  $restored = @rewind($Handle);

                  if ($restored && $restoreLength > 0) {
                     $restore = substr($previous, 0, $restoreLength);
                     $restoredOffset = 0;
                     while ($restoredOffset < $restoreLength) {
                        $bytes = @fwrite($Handle, substr($restore, $restoredOffset));
                        if ($bytes === false || $bytes === 0) {
                           break;
                        }
                        $restoredOffset += $bytes;
                     }
                     $restored = $restoredOffset === $restoreLength;
                  }

                  // ? Shrink back only if the failed write grew the file past its
                  //   previous length — never call ftruncate($previousLength) when
                  //   the tail is still intact (ftruncate past RLIMIT_FSIZE fails).
                  if ($restored) {
                     $restored = @fflush($Handle);
                     if ($restored) {
                        $stat = @fstat($Handle);
                        if (is_array($stat) === false) {
                           $restored = false;
                        }
                        else if ((int) $stat['size'] > $previousLength) {
                           $restored = @ftruncate($Handle, $previousLength);
                        }
                     }
                  }

                  if ($restored) {
                     $restored = @fflush($Handle)
                        && (!function_exists('fsync') || @fsync($Handle));
                  }
               }
               catch (Throwable) {
                  $restored = false;
               }

               if ($restored === false && $track && $this->held && $previousLength > 0) {
                  $this->torn = true;
               }
            }
         }
         finally {
            flock($Handle, LOCK_UN);
            fclose($Handle);
         }
      }

      if ($written && $track) {
         $this->torn = false;
      }

      return $written;
   }
}
