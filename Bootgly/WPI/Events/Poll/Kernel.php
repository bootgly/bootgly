<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Events\Poll;


use const PHP_INT_MAX;
use function array_intersect_key;
use function array_slice;
use function assert;
use function class_exists;
use function count;
use function gc_disable;
use function gc_enable;
use function gc_enabled;
use function getmypid;
use function is_dir;
use function is_finite;
use function is_int;
use function is_readable;
use function max;
use function min;
use function pcntl_async_signals;
use function pcntl_signal_dispatch;
use function posix_getrlimit;
use function register_shutdown_function;
use function scandir;
use function spl_object_id;
use AssertionError;
use Closure;
use Fiber;
use LogicException;
use StreamPollHandle;
use Throwable;
use WeakReference;

use Bootgly\ACI\Events\Guard;
use Bootgly\ACI\Events\Timers;
use Bootgly\WPI\Events;
use Bootgly\WPI\Events\Fibers\State;
use Io\Poll\Backend;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedHandleAddException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\HandleAlreadyWatchedException;
use Io\Poll\PollException;
use Io\Poll\Watcher;
use Time\Duration;


/**
 * Owns PHP 8.6's native `Io\Poll\Context` lifecycle for `Bootgly\WPI\Events\Poll`:
 * watcher reconciliation (`dirty` set), synchronous admission, fork-safety
 * (owner PID tracking + weak shutdown abandonment, `.docs/PHP/BUGS.md` `PHP-1`),
 * open-descriptor capacity measurement, and blocking/non-blocking waits.
 *
 * Isolates every `Io\Poll\*` and `Time\Duration` type behind one focused
 * backend entity with zero hot-path overhead when `pcntl_async_signals()` is
 * off.
 */
final class Kernel
{
   // ! Conservative fallback capacity when neither `/proc/self/fd` nor `/dev/fd` is readable
   private const int FALLBACK = 1000;

   // * Data
   // ! Cached host callbacks (zero per-call closure allocations, zero IS_REFERENCE on $reads/$writes)
   /** @var Closure(int):int */
   private Closure $Mask;
   private State $State;

   // * Metadata
   // ! Created on the first admission, bound to the process that created it
   public private(set) null|Context $Context = null;
   public private(set) int $pid = 0;
   public private(set) bool $open = false;
   /** @var Closure():void */
   private Closure $OnGuard;
   // ! Whether the shutdown function that drops an inherited context is registered
   private bool $guarded = false;
   /** @var array<int,Watcher> */
   private array $Watchers = [];
   // ! The interest mask each Watcher holds in the kernel (1 read, 2 write, 3 both)
   /** @var array<int,int> */
   private array $masks = [];
   // ! Descriptors whose interest changed since the last wait (public read for O(1) loop check)
   /** @var array<int,true> */
   public private(set) array $dirty = [];
   // ! Descriptors forced to receive modifyEvents() before the next wait even on an unchanged mask (ET harvest rearm)
   /** @var array<int,true> */
   public private(set) array $forced = [];
   // ! Whether the open Context uses edge-triggered read interests (Backend::Epoll)
   public private(set) bool $edge = false;
   // ! Userland mirror of PHP 8.6's sticky buffered_readers scan flag (cleared only by new Context)
   public private(set) bool $scanning = false;
   // ! Telemetry counter: total forced same-mask modifyEvents() rearms performed
   public private(set) int $rearms = 0;
   // ! Interest lists per mask (1 read, 2 write, 3 both), chosen per backend in renew()
   /** @var array<int,list<Event>> */
   private array $Interests = [];
   // ! Per mask, whether `$Interests[$mask]` carries level `Event::Read` (PHP 8.6's scan trigger), set with it
   /** @var array<int,bool> */
   private array $scans = [];
   private null|Duration $Instant = null;
   // ! `$capacity`, measured on its first read
   private null|int $ceiling = null;
   // ! Consecutive failed waits (a timeout or EINTR is not a failure)
   public private(set) int $failures = 0;
   /**
    * The kernel mechanism `Io\Poll` picked — `null` until the first admission.
    */
   public null|Backend $Backend {
      get => $this->Context?->getBackend();
   }
   /**
    * Descriptors this loop can watch at once: soft `RLIMIT_NOFILE` minus
    * currently open descriptors and an explicit reserve for the kernel context
    * and accept-and-shed slot (or `PHP_INT_MAX` when unlimited).
    */
   public int $capacity {
      get {
         if ($this->ceiling !== null) {
            return $this->ceiling;
         }

         $measured = $this->measure();
         // ? Do not cache a transient EMFILE `0` so admission recovers once FDs free up
         if ($measured > 0) {
            $this->ceiling = $measured;
         }

         return $measured;
      }
   }


   /**
    * @param Closure(int):int $Mask Live read/write interest mask on the host loop (`1|2`).
    *
    * @throws LogicException When PHP has no `Io\Poll` (PHP < 8.6).
    */
   public function __construct (Closure $Mask, State $State)
   {
      if (class_exists(Context::class) === false) {
         throw new LogicException('The Poll event loop requires PHP 8.6 or later (Io\\Poll).');
      }

      $this->Mask = $Mask;
      $this->State = $State;
      $this->OnGuard = $this->guard(...);
   }

   /**
    * Select the kernel interest lists for the active backend right after
    * `new Context`.
    *
    * Edge-triggered read readiness (`EdgeTriggered` + `ReadHangUp`) is armed
    * only on `Backend::Epoll`: kqueue's `EV_CLEAR`/`EV_EOF` mapping to
    * `ReadHangUp` stays level until verified on BSD/macOS. Write-only
    * registrations (`mask = 2`) stay level (`[Write]`), which never activates
    * PHP 8.6's per-wait `buffered_readers` scan.
    */
   private function configure (Backend $Backend): void
   {
      $this->edge = $Backend === Backend::Epoll;
      $this->scanning = false;
      $this->Interests = $this->edge
         ? [
            1 => [Event::Read, Event::ReadHangUp, Event::EdgeTriggered],
            2 => [Event::Write],
            3 => [Event::Read, Event::Write, Event::ReadHangUp, Event::EdgeTriggered],
         ]
         : [
            1 => [Event::Read],
            2 => [Event::Write],
            3 => [Event::Read, Event::Write],
         ];
      $this->scans = [
         1 => $this->inspect(1),
         2 => $this->inspect(2),
         3 => $this->inspect(3),
      ];
   }

   /**
    * Whether `$this->Interests[$mask]` contains level-triggered `Event::Read`
    * (carries `Event::Read` without `Event::EdgeTriggered`).
    *
    * Runs in `configure()` (to fill `$scans`) and inside the `assert()` guard of
    * every add/MOD site, so production pays one array read per site instead.
    * Uses indexed access (`for`) with zero array refcount churn so `Kernel::check()`
    * never pushes a GC root into PHP's cycle collector buffer around `Context::add()`.
    */
   private function inspect (int $mask): bool
   {
      $read = false;
      for ($i = 0, $n = count($this->Interests[$mask]); $i < $n; $i++) {
         $Event = $this->Interests[$mask][$i];
         if ($Event === Event::EdgeTriggered) {
            return false;
         }
         if ($Event === Event::Read) {
            $read = true;
         }
      }

      // :
      return $read;
   }

   /**
    * Mark a descriptor id for kernel interest reconciliation before the next wait.
    */
   public function mark (int $id): void
   {
      $this->dirty[$id] = true;
   }

   /**
    * Force `modifyEvents()` re-arming for a batch of harvested descriptor ids
    * before the next wait, even when their interest mask is unchanged.
    *
    * @param array<int,true> $ids
    */
   public function force (array $ids): void
   {
      if ($ids === []) {
         return;
      }

      if ($this->forced === []) {
         $this->forced = $ids;
      }
      else {
         $this->forced += $ids;
      }
   }

   /**
    * Exempt a descriptor id from its pending forced rearm after its owner
    * proved the socket drained.
    */
   public function spare (int $id): void
   {
      unset($this->forced[$id]);
   }

   /**
    * Reset consecutive wait failure counter after a clean wait.
    */
   public function reset (): void
   {
      $this->failures = 0;
   }

   /**
    * Increment and return the consecutive wait failure counter.
    */
   public function fail (): int
   {
      return ++$this->failures;
   }

   /**
    * Drop the current kernel context reference without calling `remove()` on
    * any watcher (safe for inherited parent contexts after `fork()`).
    */
   public function abandon (): void
   {
      $gc = gc_enabled();
      $Watchers = [];
      try {
         if ($gc) {
            gc_disable();
         }
         // ! Keep `$Watchers` alive across `$this->Context = null` so closing the
         //   kernel Context never fires `stream_close()` mid-abandon, and close
         //   `$this->Context` BEFORE clearing array properties so cyclic GC can
         //   never observe an open inherited epoll fd (`PHP-1`)
         $Watchers = $this->Watchers;
         if ($this->open || $this->Context !== null || $Watchers !== []) {
            $this->State->mutations++;
         }
         $this->ceiling = null;
         $this->open = false;
         $this->pid = 0;
         $this->edge = false;
         $this->scanning = false;
         $this->State->open = false;
         $this->State->pid = 0;

         try {
            $this->Context = null;
         }
         catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
            Guard::discard($Throwable, $this->OnGuard);
         }

         $this->Watchers = [];
         $this->masks = [];
         $this->dirty = [];
         $this->forced = [];
         $this->Interests = [];
         $this->scans = [];
      }
      finally {
         if ($gc) {
            gc_enable();
         }
      }

      if ($Watchers !== []) {
         $First = null;
         Guard::drain($Watchers, $First, $this->OnGuard);
         if ($First !== null) {
            Guard::discard($First, $this->OnGuard);
         }
      }
   }

   /**
    * Abandon an inherited kernel context if this process forked, without
    * touching signal delivery (safe inside exception/teardown `finally` blocks).
    *
    * Zero syscalls when no context is open.
    */
   public function guard (): void
   {
      while ($this->open && $this->pid !== getmypid()) {
         $this->abandon();
      }
   }

   /**
    * Check whether the kernel context is open and owned by this process.
    *
    * @phpstan-impure
    * @phpstan-assert-if-true !null $this->Context
    */
   public function verify (): bool
   {
      return $this->Context !== null && $this->pid === getmypid();
   }

   /**
    * Fast-path admission confirmation for a descriptor already watched on this
    * process's live context.
    *
    * Runs pure C/scalar operations with zero userland callbacks or handle
    * allocations so callers can invoke it under `gc_disable()` without an
    * extra post-return `getmypid()` fork-guard.
    *
    * @param int $entryPid Optional out-parameter capturing this process's PID.
    * @param bool $oppositeSet Whether the opposite direction (`WRITE` for `READ`,
    *    or `READ` for `WRITE`) is also registered for `$id`, used to clear
    *    `$dirty[$id]` when the kernel mask already matches the full target mask.
    */
   public function confirm (
      int $id,
      int $flag,
      int &$entryPid = 0,
      bool $oppositeSet = false,
   ): bool
   {
      if (
         $flag !== Events::EVENT_CONNECT
         && $flag !== Events::EVENT_READ
         && $flag !== Events::EVENT_WRITE
      ) {
         return false;
      }

      if (
         $this->Context === null
         || isSet($this->Watchers[$id]) === false
         || ($pid = (int) getmypid()) !== $this->pid
      ) {
         return false;
      }

      if ($entryPid === 0) {
         $entryPid = $pid;
      }

      if ($this->Watchers[$id]->isActive() === false) {
         return false;
      }

      $mask = $flag === Events::EVENT_WRITE ? 2 : 1;
      $target = $mask | ($oppositeSet ? ($mask === 1 ? 2 : 1) : 0);
      if (($this->masks[$id] ?? 0) === $target) {
         // ! Clear `$dirty[$id]` while keeping any `$forced[$id]` intact:
         //   `flush()` and `Poll::loop()` both honour `$forced` independently.
         unset($this->dirty[$id]);
      }
      else {
         $this->dirty[$id] = true;
      }

      return true;
   }

   /**
    * Admit one descriptor to the kernel context synchronously.
    *
    * A descriptor already watched on this process's live context is simply
    * marked dirty for the next `flush()`. A refused descriptor (regular file,
    * memory stream, closed handle, unsupported flag) returns `false`, setting
    * `$unsupported = true` when the kernel reported `ERROR_NOSUPPORT`.
    *
    * @param resource $Socket
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param int $entryPid Optional out-parameter capturing this process's PID before any userland callback.
    */
   public function check (
      mixed $Socket,
      int $flag,
      array $reads,
      array $writes,
      int $entryGeneration,
      bool &$unsupported = false,
      int &$entryPid = 0,
   ): bool
   {
      $unsupported = false;

      if (
         $flag !== Events::EVENT_CONNECT
         && $flag !== Events::EVENT_READ
         && $flag !== Events::EVENT_WRITE
      ) {
         return false;
      }

      if (pcntl_async_signals() === false && $this->Context !== null && ($pid = (int) getmypid()) === $this->pid) {
         if ($entryPid === 0) {
            $entryPid = $pid;
         }
         $id = (int) $Socket;
         $mask = $flag === Events::EVENT_WRITE ? 2 : 1;
         if (isSet($this->Watchers[$id])) {
            $Dead = null;
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $active = $this->Watchers[$id]->isActive();
               if ($active === false) {
                  $Dead = $this->Watchers[$id];
                  unset($this->Watchers[$id], $this->masks[$id]);
               }
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }

               throw $Throwable;
            }
            if ($active) {
               if ((($this->masks[$id] ?? 0) & $mask) === 0 || isSet($this->forced[$id])) {
                  $this->dirty[$id] = true;
               }

               return true;
            }
            $this->retire($Dead);
            if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
               $this->guard();

               return false;
            }
            if (isSet($this->Watchers[$id])) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $active = $this->Watchers[$id]->isActive();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     gc_enable();
                  }

                  throw $Throwable;
               }
               if ($active) {
                  $this->dirty[$id] = true;

                  return true;
               }
            }
         }

         $contextId = spl_object_id($this->Context);
         $mutationsBefore = $this->State->mutations;
         try {
            $Handle = new StreamPollHandle($Socket);
         }
         catch (Throwable $Throwable) {
            $this->guard();
            unset($Throwable);

            return false;
         }
         $levelRead = $this->scans[$mask];
         assert(
            $this->edge === false || $this->inspect($mask) === false,
            'Level Event::Read interest must never reach an Epoll Io\\Poll\\Context.'
         );
         try {
            // ! `@`: an unrepresentable stream (e.g. php://memory) warns before throwing (`.docs/PHP/IMPROVEMENTS.md` `PHP-2`)
            $Watcher = @$this->Context->add($Handle, $this->Interests[$mask], $id);
            if ($levelRead) {
               $this->scanning = true;
            }
         }
         catch (HandleAlreadyWatchedException) {
            if (
               $this->State->generation === $entryGeneration
               && $this->verify()
               && spl_object_id($this->Context) === $contextId
               && isSet($this->Watchers[$id])
            ) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $active = $this->Watchers[$id]->isActive();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     gc_enable();
                  }

                  throw $Throwable;
               }
               if ($active) {
                  $this->dirty[$id] = true;

                  return true;
               }
            }
            $this->guard();

            return false;
         }
         catch (FailedHandleAddException $Exception) {
            $this->guard();
            if ($Exception->getCode() === FailedHandleAddException::ERROR_NOSUPPORT) {
               $unsupported = true;
            }

            return false;
         }
         catch (PollException $Exception) {
            $this->guard();
            unset($Exception);

            return false;
         }
         catch (Throwable $Throwable) {
            if ($this->poison($entryGeneration, $contextId)) {
               throw $Throwable;
            }
            unset($Throwable);

            return false;
         }

         try {
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $watcherActive = $Watcher->isActive();
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }

               throw $Throwable;
            }
            if (
               $this->State->generation !== $entryGeneration
               || $this->verify() === false
               || spl_object_id($this->Context) !== $contextId
               || $watcherActive === false
            ) {
               if (
                  $watcherActive
                  && $this->verify()
                  && spl_object_id($this->Context) === $contextId
                  && ($this->Watchers[$id] ?? null) !== $Watcher
               ) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $DropError) {
                     Guard::discard($DropError, $this->OnGuard);
                  }
               }
               $this->guard();
               $this->retire($Watcher);

               return false;
            }

            // @phpstan-ignore if.alwaysFalse (re-entrant stream_cast() may register $id)
            if (isSet($this->Watchers[$id]) && $this->Watchers[$id] !== $Watcher) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $existingActive = $this->Watchers[$id]->isActive();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     gc_enable();
                  }

                  throw $Throwable;
               }
               if ($existingActive) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $Throwable) {
                     Guard::discard($Throwable, $this->OnGuard);
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }
                  $this->retire($Watcher);
                  if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
                     $this->guard();

                     return false;
                  }
                  if (isSet($this->Watchers[$id])) {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $stillActive = $this->Watchers[$id]->isActive();
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     catch (Throwable $Throwable) {
                        if ($gc) {
                           gc_enable();
                        }

                        throw $Throwable;
                     }
                     if ($stillActive) {
                        $this->dirty[$id] = true;

                        return true;
                     }
                  }

                  return false;
               }
            }

            $this->Watchers[$id] = $Watcher;
         }
         catch (Throwable $Throwable) {
            $this->revert($Watcher, $id, $entryGeneration, $contextId);

            throw $Throwable;
         }
         $this->masks[$id] = $mask;
         unset($this->forced[$id]);
         if (
            $this->State->mutations !== $mutationsBefore
            || ($mask === 1 ? isSet($writes[$id]) : isSet($reads[$id]))
         ) {
            $this->dirty[$id] = true;
         }

         return true;
      }

      return $this->enroll($Socket, $flag, $reads, $writes, $entryGeneration, $unsupported, $entryPid);
   }

   /**
    * Abandon a potentially poisoned `Context` when `Context::add()` threw
    * (cold helper keeping `check()` free of `finally` opcodes for JIT).
    */
   private function poison (int $entryGeneration, int $contextId): bool
   {
      $rethrow = pcntl_async_signals();
      $asyncFix = false;
      try {
         if ($rethrow) {
            Guard::mask($asyncFix);
         }
         if (
            $this->State->generation === $entryGeneration
            && $this->verify()
            && spl_object_id($this->Context) === $contextId
         ) {
            $this->abandon();
         }
         $this->guard();
      }
      finally {
         if ($asyncFix) {
            Guard::sync($asyncFix, false, $this->OnGuard);
         }
      }

      return $rethrow;
   }

   /**
    * Drop a closed `Watcher` under `try/finally` fork guard (cold helper
    * keeping `check()` free of `finally` opcodes for OPcache tracing JIT).
    *
    * @param null|Watcher $Watcher
    * @param-out null $Watcher
    */
   private function retire (null|Watcher &$Watcher): void
   {
      try {
         $Watcher = null;
      }
      finally {
         if ($this->open && $this->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Cold rollback for `check()`'s fast path on a post-add signal/exception
    * (kept out of `check()` so OPcache tracing JIT compiles `check()`).
    *
    * @param null|Watcher $Watcher
    * @param-out null $Watcher
    */
   private function revert (
      null|Watcher &$Watcher,
      int $id,
      int $entryGeneration,
      int $contextId,
   ): void
   {
      // ? Never orphan an active untracked Watcher in `$Context` on post-add signal throw,
      //   and never run cyclic GC while signals are masked or let GC hijack `$Throwable` (R32-H1, R33-M1)
      $asyncAbort = false;
      $gcAbort = false;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($asyncAbort);
         }
         $gcAbort = gc_enabled();
         if ($gcAbort) {
            gc_disable();
         }
         if (
            $Watcher !== null
            && $this->State->generation === $entryGeneration
            && $this->verify()
            && spl_object_id($this->Context) === $contextId
            && ($this->Watchers[$id] ?? null) !== $Watcher
         ) {
            try {
               if ($Watcher->isActive()) {
                  $Watcher->remove();
               }
            }
            catch (Throwable $DropError) {
               if ($gcAbort) {
                  $gcAbort = false;
                  gc_enable();
               }
               Guard::discard($DropError, $this->OnGuard);
               $gcAbort = gc_enabled();
               if ($gcAbort) {
                  gc_disable();
               }
            }
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
         }
         if ($gcAbort) {
            $gcAbort = false;
            gc_enable();
         }
      }
      finally {
         if ($gcAbort) {
            gc_enable();
         }
         if ($asyncAbort) {
            Guard::sync($asyncAbort, false, $this->OnGuard);
         }
         else {
            $this->guard();
         }
         try {
            $Watcher = null;
         }
         catch (Throwable $DropError) { // @phpstan-ignore catch.neverThrown
            Guard::discard($DropError, $this->OnGuard);
         }
         finally {
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
         }
      }
   }

   /**
    * Slow-path descriptor admission when async signals are enabled, the kernel
    * context is unopened, or the process forked (`PHP-1`).
    *
    * @param resource $Socket
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   private function enroll (
      mixed $Socket,
      int $flag,
      array $reads,
      array $writes,
      int $entryGeneration,
      bool &$unsupported = false,
      int &$entryPid = 0,
   ): bool
   {
      $async = false;
      try {
         if ($entryPid === 0) {
            $entryPid = (int) getmypid();
         }
         if (pcntl_async_signals()) {
            Guard::mask($async);
         }

         $mutationsBefore = $this->State->mutations;

         // ? Drop and renew an inherited parent context BEFORE consulting `$Watchers`
         if ($this->verify() === false) {
            try {
               $this->renew($reads, $writes, true, $entryGeneration);
            }
            catch (Throwable $Throwable) {
               $this->guard();
               unset($Throwable);

               return false;
            }
            if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
               $this->guard();

               return false;
            }
         }

         $id = (int) $Socket;
         $Watcher = $this->Watchers[$id] ?? null;
         if ($Watcher !== null) {
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $active = $Watcher->isActive();
               if ($active === false) {
                  // ! Closed under its watcher: PHP's close hook already removed it
                  unset($this->Watchers[$id], $this->masks[$id]);
               }
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }

               throw $Throwable;
            }
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
            try {
               unset($Watcher);
            }
            finally {
               if ($this->open && $this->pid !== getmypid()) {
                  $this->guard();
               }
            }
            if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
               $this->guard();

               return false;
            }
            if ($active) {
               if (isSet($this->Watchers[$id])) {
                  $gc = gc_enabled();
                  try {
                     if ($gc) {
                        gc_disable();
                     }
                     $stillActive = $this->Watchers[$id]->isActive();
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                  }
                  catch (Throwable $Throwable) {
                     if ($gc) {
                        gc_enable();
                     }

                     throw $Throwable;
                  }
                  if ($stillActive) {
                     $this->dirty[$id] = true;

                     return true;
                  }
               }
            }
         }

         $mask = $flag === Events::EVENT_WRITE ? 2 : 1;
         try {
            $Handle = new StreamPollHandle($Socket);
         }
         catch (Throwable $Throwable) {
            $this->guard();
            unset($Throwable);

            return false;
         }
         if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
            $this->guard();

            return false;
         }
         if (isSet($this->Watchers[$id])) {
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $active = $this->Watchers[$id]->isActive();
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }

               throw $Throwable;
            }
            if ($active) {
               $this->dirty[$id] = true;

               return true;
            }
         }

         // ! Track Context identity by object id — never pin `$this->Context` in a local
         $contextId = spl_object_id($this->Context);
         $levelRead = $this->scans[$mask];
         assert(
            $this->edge === false || $this->inspect($mask) === false,
            'Level Event::Read interest must never reach an Epoll Io\\Poll\\Context.'
         );
         try {
            // ! `@`: an unrepresentable stream (e.g. php://memory) warns before throwing (`.docs/PHP/IMPROVEMENTS.md` `PHP-2`)
            $Watcher = @$this->Context->add($Handle, $this->Interests[$mask], $id);
            if ($levelRead) {
               $this->scanning = true;
            }
         }
         catch (HandleAlreadyWatchedException) {
            if (
               $this->State->generation === $entryGeneration
               && $this->verify()
               && spl_object_id($this->Context) === $contextId
               && isSet($this->Watchers[$id])
            ) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $active = $this->Watchers[$id]->isActive();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     gc_enable();
                  }

                  throw $Throwable;
               }
               if ($active) {
                  $this->dirty[$id] = true;

                  return true;
               }
            }
            $this->guard();

            return false;
         }
         catch (FailedHandleAddException $Exception) {
            $this->guard();
            if ($Exception->getCode() === FailedHandleAddException::ERROR_NOSUPPORT) {
               $unsupported = true;
            }

            return false;
         }
         catch (PollException $Exception) {
            $this->guard();
            unset($Exception);

            return false;
         }
         catch (Throwable $Throwable) {
            // ? Unconditionally abandon the potentially poisoned Context so C never retains an untracked Watcher
            //   even when a one-shot signal handler disabled async signals before throwing, without using stale
            //   by-value `$reads`/`$writes` snapshots (R32-H1, R33-H2, R33-H3)
            $rethrow = pcntl_async_signals();
            $asyncFix = false;
            try {
               if ($rethrow) {
                  Guard::mask($asyncFix);
               }
               if (
                  $this->State->generation === $entryGeneration
                  && $this->verify()
                  && spl_object_id($this->Context) === $contextId
               ) {
                  $this->abandon();
               }
               $this->guard();
            }
            finally {
               if ($async === false && $asyncFix) {
                  Guard::sync($asyncFix, false, $this->OnGuard);
               }
            }
            if ($rethrow) {
               throw $Throwable;
            }
            unset($Throwable);

            return false;
         }

         try {
            $gc = gc_enabled();
            try {
               if ($gc) {
                  gc_disable();
               }
               $watcherActive = $Watcher->isActive();
               if ($gc) {
                  $gc = false;
                  gc_enable();
               }
            }
            catch (Throwable $Throwable) {
               if ($gc) {
                  gc_enable();
               }

               throw $Throwable;
            }
            if (
               $this->State->generation !== $entryGeneration
               || $this->verify() === false
               || spl_object_id($this->Context) !== $contextId
               || $watcherActive === false
            ) {
               if (
                  $watcherActive
                  && $this->verify()
                  && spl_object_id($this->Context) === $contextId
                  && ($this->Watchers[$id] ?? null) !== $Watcher
               ) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $DropError) {
                     Guard::discard($DropError, $this->OnGuard);
                  }
               }
               $this->guard();
               $this->retire($Watcher);

               return false;
            }

            // ? If a userland `stream_cast()` re-entrantly registered `$id` on this
            //   same Context, remove our duplicate watcher so none is orphaned
            if (isSet($this->Watchers[$id]) && $this->Watchers[$id] !== $Watcher) {
               $gc = gc_enabled();
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  $existingActive = $this->Watchers[$id]->isActive();
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     gc_enable();
                  }

                  throw $Throwable;
               }
               if ($existingActive) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $Throwable) {
                     Guard::discard($Throwable, $this->OnGuard);
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }
                  $this->retire($Watcher);
                  if ($this->State->generation !== $entryGeneration || $this->verify() === false) {
                     $this->guard();

                     return false;
                  }
                  if (isSet($this->Watchers[$id])) {
                     $gc = gc_enabled();
                     try {
                        if ($gc) {
                           gc_disable();
                        }
                        $stillActive = $this->Watchers[$id]->isActive();
                        if ($gc) {
                           $gc = false;
                           gc_enable();
                        }
                     }
                     catch (Throwable $Throwable) {
                        if ($gc) {
                           gc_enable();
                        }

                        throw $Throwable;
                     }
                     if ($stillActive) {
                        $this->dirty[$id] = true;

                        return true;
                     }
                  }

                  return false;
               }
            }

            $this->Watchers[$id] = $Watcher;
         }
         catch (Throwable $Throwable) {
            // ? Never orphan an active untracked Watcher in `$Context` on post-add signal throw,
            //   and never run cyclic GC while signals are masked or let GC hijack `$Throwable` (R32-H1, R33-M1)
            $asyncAbort = false;
            $gcAbort = false;
            try {
               if (pcntl_async_signals()) {
                  Guard::mask($asyncAbort);
               }
               $gcAbort = gc_enabled();
               if ($gcAbort) {
                  gc_disable();
               }
               if (
                  isset($Watcher)
                  && $this->State->generation === $entryGeneration
                  && $this->verify()
                  && spl_object_id($this->Context) === $contextId
                  && ($this->Watchers[$id] ?? null) !== $Watcher
               ) {
                  try {
                     if ($Watcher->isActive()) {
                        $Watcher->remove();
                     }
                  }
                  catch (Throwable $DropError) {
                     if ($gcAbort) {
                        $gcAbort = false;
                        gc_enable();
                     }
                     Guard::discard($DropError, $this->OnGuard);
                     $gcAbort = gc_enabled();
                     if ($gcAbort) {
                        gc_disable();
                     }
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }
               }
               if ($async) {
                  // ! Outer `Kernel::check()` holds `$async` masked; drop `$Watcher` under `gc_disable()`
                  //   so cyclic GC never runs while masked (parameter `$Socket` keeps stream pinned)
                  try {
                     unset($Watcher);
                  }
                  catch (Throwable $DropError) { // @phpstan-ignore catch.neverThrown
                     if ($gcAbort) {
                        $gcAbort = false;
                        gc_enable();
                     }
                     Guard::discard($DropError, $this->OnGuard);
                     $gcAbort = gc_enabled();
                     if ($gcAbort) {
                        gc_disable();
                     }
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }
               }
               if ($gcAbort) {
                  $gcAbort = false;
                  gc_enable();
               }
            }
            finally {
               if ($gcAbort) {
                  gc_enable();
               }
               if ($async === false) {
                  if ($asyncAbort) {
                     Guard::sync($asyncAbort, false, $this->OnGuard);
                  }
                  else {
                     $this->guard();
                  }
                  try {
                     unset($Watcher);
                  }
                  catch (Throwable $DropError) { // @phpstan-ignore catch.neverThrown
                     Guard::discard($DropError, $this->OnGuard);
                  }
                  finally {
                     if ($this->open && $this->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
            }

            throw $Throwable;
         }

         $this->masks[$id] = $mask;
         unset($this->forced[$id]);
         if (
            $this->State->mutations !== $mutationsBefore
            || ($mask === 1 ? isSet($writes[$id]) : isSet($reads[$id]))
         ) {
            $this->dirty[$id] = true;
         }

         return true;
      }
      finally {
         if ($async) {
            Guard::sync($async, true, $this->OnGuard);
         }
      }
   }

   /**
    * Bind a fresh kernel context to this process and re-register `$reads + $writes`.
    *
    * Registers a weak shutdown guard once per Kernel so a forked child that
    * exits normally drops the inherited parent context before PHP closes streams
    * (`.docs/PHP/BUGS.md` `PHP-1`).
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   public function renew (
      array $reads,
      array $writes,
      bool $propagate = true,
      null|int $entryGeneration = null,
   ): bool
   {
      $async = false;
      try {
         if (pcntl_async_signals()) {
            Guard::mask($async);
         }

         do {
            $this->abandon();
         }
         while ($this->Context !== null || $this->Watchers !== []);

         try {
            $owner = (int) getmypid();
            $this->Context = new Context;
            $contextId = spl_object_id($this->Context);
            $this->configure($this->Context->getBackend());
            $this->pid = $owner;
            $this->open = true;
            $this->State->pid = $owner;
            $this->State->open = true;
            $this->State->mutations++;
         }
         catch (PollException $Exception) {
            if ($propagate) {
               throw $Exception;
            }

            return false;
         }

         // ! Once per Kernel; weak so the shutdown hook never keeps the loop alive
         if ($this->guarded === false) {
            $this->guarded = true;

            $Ref = WeakReference::create($this);
            register_shutdown_function(static function () use ($Ref): void {
               $Kernel = $Ref->get();
               // ? Only a child holds a context it did not create
               if ($Kernel === null || $Kernel->open === false || $Kernel->pid === (int) getmypid()) {
                  return;
               }

               $Kernel->abandon();
            });
         }

         foreach ($reads + $writes as $id => $Socket) {
            if (
               ($entryGeneration !== null && $this->State->generation !== $entryGeneration)
               || $this->verify() === false
               || spl_object_id($this->Context) !== $contextId
            ) {
               $this->guard();

               return true;
            }

            $mask = ($this->Mask)($id);
            if ($mask === 0 || (isSet($this->Watchers[$id]) && $this->Watchers[$id]->isActive())) {
               continue;
            }

            try {
               $Handle = new StreamPollHandle($Socket);
               $mask = ($this->Mask)($id);
               if (
                  ($entryGeneration !== null && $this->State->generation !== $entryGeneration)
                  || $this->verify() === false
                  || spl_object_id($this->Context) !== $contextId
               ) {
                  $this->guard();

                  return true;
               }
               if ($mask === 0 || (isSet($this->Watchers[$id]) && $this->Watchers[$id]->isActive())) {
                  continue;
               }

               $levelRead = $this->scans[$mask];
               assert(
                  $this->edge === false || $this->inspect($mask) === false,
                  'Level Event::Read interest must never reach an Epoll Io\\Poll\\Context.'
               );
               $Watcher = @$this->Context->add($Handle, $this->Interests[$mask], $id);
               if ($levelRead) {
                  $this->scanning = true;
               }
               if (
                  ($entryGeneration !== null && $this->State->generation !== $entryGeneration)
                  || $this->verify() === false
                  || spl_object_id($this->Context) !== $contextId
               ) {
                  $this->guard();
                  unset($Watcher);

                  return true;
               }
               if ($Watcher->isActive() === false) {
                  unset($Watcher);

                  continue;
               }

               $currentMask = ($this->Mask)($id);
               if ($currentMask === 0) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $Throwable) {
                     Guard::discard($Throwable, $this->OnGuard);
                  }
                  unset($Watcher);

                  continue;
               }
               if (isSet($this->Watchers[$id]) && $this->Watchers[$id] !== $Watcher && $this->Watchers[$id]->isActive()) {
                  try {
                     $Watcher->remove();
                  }
                  catch (Throwable $Throwable) {
                     Guard::discard($Throwable, $this->OnGuard);
                  }
                  unset($Watcher);
                  $this->dirty[$id] = true;

                  continue;
               }

               $this->Watchers[$id] = $Watcher;
               $this->masks[$id] = $mask;
               if ($currentMask !== $mask) {
                  $this->dirty[$id] = true;
               }
            }
            catch (AssertionError $Error) {
               throw $Error;
            }
            catch (Throwable $Throwable) {
               Guard::discard($Throwable, $this->OnGuard);
               // Sweep drops descriptors that cannot be watched any more.
            }
         }

         return true;
      }
      finally {
         if ($async) {
            Guard::sync($async, true, $this->OnGuard);
         }
      }
   }

   /**
    * Reconcile kernel watcher interests with `$reads` / `$writes` for all dirty
    * descriptors once per pass, right before the wait.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   public function flush (array $reads, array $writes, bool $running): void
   {
      if ($this->dirty === [] && $this->forced === []) {
         return;
      }

      if (pcntl_async_signals() || Fiber::getCurrent() !== null) {
         $this->reconcile($reads, $writes, $running);

         return;
      }

      if ($this->Context === null) {
         $this->dirty = [];
         $this->forced = [];

         return;
      }

      // ? A child forked inside a callback that returns into a running loop
      //   still holds the parent's kernel instance: drop if stopped, else renew
      if ($this->pid !== getmypid()) {
         if ($running === false) {
            $this->abandon();

            return;
         }
         try {
            $this->renew($reads, $writes);
         }
         catch (Throwable $Throwable) {
            $this->abandon();
            Guard::discard($Throwable, $this->OnGuard);
         }

         return;
      }

      $dirty = [];
      $retry = [];
      $forced = [];
      $retryForced = [];
      $processed = 0;
      $allForced = false;
      $pass = 0;
      $verified = true;
      $handoff = false;
      $mutations = $this->State->mutations;
      $Watcher = null;
      $gc = false;
      try {
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         while ($this->dirty !== [] || $this->forced !== []) {
            if ($pass > 0 && $verified === false) {
               if ($this->verify() === false) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }

                  return;
               }
               $verified = true;
            }
            if ($gc === false) {
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
            }
            $forced = $this->forced;
            $this->forced = [];
            $allForced = $this->dirty === [];
            $dirty = $allForced
               ? $forced
               : ($forced === [] ? $this->dirty : ($this->dirty + $forced));
            $this->dirty = [];
            $processed = 0;

            foreach ($dirty as $id => $_) {
               $processed++;
               $force = $allForced || ($forced !== [] && isSet($forced[$id]));
               if ($verified === false) {
                  if ($this->verify() === false) {
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     if ($this->open && $this->pid !== getmypid()) {
                        $this->guard();
                     }

                     return;
                  }
                  $verified = true;
               }
               else if ($this->Context === null) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }

                  return;
               }
               if ($gc === false) {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
               }

               if (isSet($this->Watchers[$id]) === false) {
                  continue;
               }
               if ($this->Watchers[$id]->isActive() === false) {
                  $verified = false;
                  $Watcher = $this->Watchers[$id];
                  unset($this->Watchers[$id], $this->masks[$id]);
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  $this->discard($Watcher);
                  if ($this->Context === null) { // @phpstan-ignore identical.alwaysFalse (stream_close() may destroy Context)
                     return;
                  }
                  if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (stream_close() may enable async signals)
                     $remaining = array_slice($dirty, $processed, null, true);
                     if ($remaining !== []) {
                        $this->dirty += $remaining;
                        if ($forced !== []) {
                           $this->forced += $allForced ? $remaining : array_intersect_key($forced, $remaining);
                        }
                     }
                     if ($retry !== []) {
                        $this->dirty += $retry;
                     }
                     if ($retryForced !== []) {
                        $this->forced += $retryForced;
                     }
                     $handoff = true;

                     break 2;
                  }
                  $verified = true;

                  continue;
               }

               $mask = ($pass === 0 && $this->State->mutations === $mutations)
                  ? ((isSet($reads[$id]) ? 1 : 0) | (isSet($writes[$id]) ? 2 : 0))
                  : ($this->Mask)($id);
               $same = $mask === ($this->masks[$id] ?? 0);
               // ? A write-only mask stays level on every backend: epoll re-reports it
               //   by itself, so a forced same-mask MOD would only cost a syscall
               if ($same && ($force === false || $mask === 2)) {
                  continue;
               }
               $levelRead = false;
               if ($mask !== 0) {
                  $levelRead = $this->scans[$mask];
                  assert(
                     $this->edge === false || $this->inspect($mask) === false,
                     'Level Event::Read interest must never reach an Epoll Io\\Poll\\Context.'
                  );
               }

               try {
                  if ($mask === 0) {
                     $Watcher = $this->Watchers[$id];
                     $Watcher->remove();
                     $verified = false;
                     if (($this->Watchers[$id] ?? null) === $Watcher) {
                        unset($this->Watchers[$id], $this->masks[$id]);
                     }
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     $this->discard($Watcher);
                     if ($this->Context === null) {
                        return;
                     }
                     if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (stream_close() may enable async signals)
                        $remaining = array_slice($dirty, $processed, null, true);
                        if ($remaining !== []) {
                           $this->dirty += $remaining;
                           if ($forced !== []) {
                              $this->forced += $allForced ? $remaining : array_intersect_key($forced, $remaining);
                           }
                        }
                        if ($retry !== []) {
                           $this->dirty += $retry;
                        }
                        if ($retryForced !== []) {
                           $this->forced += $retryForced;
                        }
                        $handoff = true;

                        break 2;
                     }
                     $verified = true;

                     continue;
                  }

                  // ! Pure C epoll_ctl(MOD) under gc_disable() with no local Watcher copy:
                  //   zero userland hooks and zero GC root push, keeping $verified === true
                  $this->Watchers[$id]->modifyEvents($this->Interests[$mask]);
                  if ($levelRead) {
                     $this->scanning = true;
                  }
                  if ($same) {
                     $this->rearms++;
                  }
                  if ($this->Context === null) {
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }

                     return;
                  }
                  if (isSet($this->Watchers[$id])) {
                     $this->masks[$id] = $mask;
                     if ($pass > 0 || $this->State->mutations !== $mutations) {
                        $current = ($this->Mask)($id);
                        if ($current !== $mask) {
                           $this->dirty[$id] = true;
                        }
                     }
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  $verified = false;
                  $this->recover($id, $Watcher, $retry, $Throwable);
                  if ($force && isSet($retry[$id])) {
                     $retryForced[$id] = true;
                  }
                  if (pcntl_async_signals()) { // @phpstan-ignore if.alwaysFalse (stream_close() may enable async signals)
                     $remaining = array_slice($dirty, $processed, null, true);
                     if ($remaining !== []) {
                        $this->dirty += $remaining;
                        if ($forced !== []) {
                           $this->forced += $allForced ? $remaining : array_intersect_key($forced, $remaining);
                        }
                     }
                     if ($retry !== []) {
                        $this->dirty += $retry;
                     }
                     if ($retryForced !== []) {
                        $this->forced += $retryForced;
                     }
                     $handoff = true;

                     break 2;
                  }
               }
            }
            $dirty = [];
            $forced = [];
            $processed = 0;
            $allForced = false;
            $pass++;
         }
      }
      catch (Throwable $Throwable) {
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($Watcher !== null) {
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
            $this->discard($Watcher);
         }
         if ($this->open && $this->pid !== getmypid()) {
            $this->guard();
         }
         if ($this->open) {
            if ($dirty !== []) {
               $remaining = $processed > 0 ? array_slice($dirty, $processed, null, true) : $dirty;
               if ($remaining !== []) {
                  $this->dirty += $remaining;
                  if ($forced !== []) {
                     $this->forced += $allForced ? $remaining : array_intersect_key($forced, $remaining);
                  }
               }
            }
            if ($retry !== []) {
               $this->dirty += $retry;
            }
            if ($retryForced !== []) {
               $this->forced += $retryForced;
            }
         }

         throw $Throwable;
      }
      if ($gc) {
         $gc = false;
         gc_enable();
      }
      if ($verified === false) {
         if ($this->open && $this->pid !== getmypid()) {
            $this->guard();
         }
      }
      if ($handoff) { // @phpstan-ignore if.alwaysFalse (handoff set when async signals enabled mid-flush)
         $this->reconcile($reads, $writes, $running);

         return;
      }
      if ($retry !== [] && $this->open) {
         $this->dirty += $retry;
      }
      if ($retryForced !== [] && $this->open) {
         $this->forced += $retryForced;
      }
   }

   /**
    * Drop one local Watcher reference and run the fork guard (cold helper so
    * `flush()` stays free of `try/finally` opcodes for OPcache tracing JIT).
    *
    * @param-out null $Watcher
    */
   private function discard (null|Watcher &$Watcher): void
   {
      try {
         $Watcher = null;
      }
      catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
         Guard::discard($Dtor, $this->OnGuard);
      }
      if ($this->open && $this->pid !== getmypid()) {
         $this->guard();
      }
   }

   /**
    * Recover from a watcher mutation failure during synchronous `flush()`.
    *
    * @param array<int,true> $retry
    */
   private function recover (int $id, null|Watcher &$Watcher, array &$retry, Throwable $Throwable): void
   {
      Guard::discard($Throwable, $this->OnGuard);
      try {
         if ($Watcher !== null) {
            if ($this->verify()) {
               $gc = gc_enabled();
               $stillActive = false;
               try {
                  if ($gc) {
                     gc_disable();
                  }
                  if (($this->Watchers[$id] ?? null) === $Watcher) {
                     if ($Watcher->isActive() === false) {
                        unset($this->Watchers[$id], $this->masks[$id]);
                     }
                     else {
                        $stillActive = true;
                     }
                  }
               }
               finally {
                  if ($gc) {
                     gc_enable();
                  }
               }
               if ($stillActive) {
                  $retry[$id] = true;
               }
            }
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
            $Watcher = null;
         }
         else if ($this->verify()) {
            $gc = gc_enabled();
            $stillActive = false;
            try {
               if ($gc) {
                  gc_disable();
               }
               $Dead = $this->Watchers[$id] ?? null;
               if ($Dead !== null) {
                  if ($Dead->isActive() === false) {
                     $Watcher = $Dead;
                     unset($this->Watchers[$id], $this->masks[$id]);
                  }
                  else {
                     $stillActive = true;
                  }
               }
               $Dead = null;
            }
            finally {
               if ($gc) {
                  gc_enable();
               }
            }
            if ($Watcher !== null) {
               if ($this->open && $this->pid !== getmypid()) {
                  $this->guard();
               }
               $Watcher = null;
            }
            else if ($stillActive) {
               $retry[$id] = true;
            }
         }
      }
      catch (Throwable $Dtor) {
         Guard::discard($Dtor, $this->OnGuard);
      }
      finally {
         if ($this->open && $this->pid !== getmypid()) {
            $this->guard();
         }
      }
   }

   /**
    * Reconcile dirty watchers with asynchronous signal masking enabled.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   private function reconcile (array $reads, array $writes, bool $running): void
   {
      $async = false;
      $Watcher = null;
      $gc = false;
      $dirty = [];
      $retry = [];
      $forced = [];
      $retryForced = [];
      $processed = 0;
      $allForced = false;
      try {
         Guard::mask($async);

         if ($this->Context === null) {
            $this->dirty = [];
            $this->forced = [];

            return;
         }

         // ? A child forked inside a callback that returns into a running loop
         //   still holds the parent's kernel instance: drop if stopped, else renew
         if ($this->pid !== getmypid()) {
            if ($running === false) {
               $this->abandon();

               return;
            }
            try {
               $this->renew($reads, $writes);
            }
            catch (Throwable $Throwable) {
               $this->abandon();
               Guard::discard($Throwable, $this->OnGuard);
            }

            return;
         }

         $pass = 0;
         $verified = true;
         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }
         while ($this->dirty !== [] || $this->forced !== []) {
            if ($pass++ > 0 && $verified === false) {
               if ($this->verify() === false) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  if ($this->open && $this->pid !== getmypid()) {
                     $this->guard();
                  }

                  return;
               }
               $verified = true;
            }
            if ($gc === false) {
               $gc = gc_enabled();
               if ($gc) {
                  gc_disable();
               }
            }
            $forced = $this->forced;
            $this->forced = [];
            $allForced = $this->dirty === [];
            $dirty = $allForced
               ? $forced
               : ($forced === [] ? $this->dirty : ($this->dirty + $forced));
            $this->dirty = [];
            $processed = 0;

            foreach ($dirty as $id => $_) {
               $processed++;
               $force = $allForced || ($forced !== [] && isSet($forced[$id]));
               if ($verified === false) {
                  if ($this->verify() === false) {
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     if ($this->open && $this->pid !== getmypid()) {
                        $this->guard();
                     }

                     return;
                  }
                  $verified = true;
               }
               else if ($this->Context === null) {
                  return;
               }
               if ($gc === false) {
                  $gc = gc_enabled();
                  if ($gc) {
                     gc_disable();
                  }
               }

               if (isSet($this->Watchers[$id]) === false) {
                  continue;
               }
               if ($this->Watchers[$id]->isActive() === false) {
                  $verified = false;
                  $Watcher = $this->Watchers[$id];
                  unset($this->Watchers[$id], $this->masks[$id]);
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  try {
                     $Watcher = null;
                  }
                  catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                     Guard::discard($Dtor, $this->OnGuard);
                  }
                  finally {
                     if ($this->open && $this->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
                  if ($this->Context === null) { // @phpstan-ignore identical.alwaysFalse (stream_close() may destroy Context)
                     return;
                  }
                  $verified = true;

                  continue;
               }

               $mask = ($this->Mask)($id);
               $same = $mask === ($this->masks[$id] ?? 0);
               // ? A write-only mask stays level on every backend: epoll re-reports it
               //   by itself, so a forced same-mask MOD would only cost a syscall
               if ($same && ($force === false || $mask === 2)) {
                  continue;
               }
               $levelRead = false;
               if ($mask !== 0) {
                  $levelRead = $this->scans[$mask];
                  assert(
                     $this->edge === false || $this->inspect($mask) === false,
                     'Level Event::Read interest must never reach an Epoll Io\\Poll\\Context.'
                  );
               }

               try {
                  if ($mask === 0) {
                     $Watcher = $this->Watchers[$id];
                     $Watcher->remove();
                     $verified = false;
                     if (($this->Watchers[$id] ?? null) === $Watcher) {
                        unset($this->Watchers[$id], $this->masks[$id]);
                     }
                     if ($gc) {
                        $gc = false;
                        gc_enable();
                     }
                     try {
                        $Watcher = null;
                     }
                     catch (Throwable $Dtor) { // @phpstan-ignore catch.neverThrown
                        Guard::discard($Dtor, $this->OnGuard);
                     }
                     finally {
                        if ($this->open && $this->pid !== getmypid()) {
                           $this->guard();
                        }
                     }
                     if ($this->Context === null) {
                        return;
                     }
                     $verified = true;

                     continue;
                  }

                  $this->Watchers[$id]->modifyEvents($this->Interests[$mask]);
                  if ($levelRead) {
                     $this->scanning = true;
                  }
                  if ($same) {
                     $this->rearms++;
                  }
                  if ($this->Context === null) {
                     return;
                  }
                  if (isSet($this->Watchers[$id])) {
                     $this->masks[$id] = $mask;
                     $current = ($this->Mask)($id);
                     if ($current !== $mask) {
                        $this->dirty[$id] = true;
                     }
                  }
               }
               catch (Throwable $Throwable) {
                  if ($gc) {
                     $gc = false;
                     gc_enable();
                  }
                  $verified = false;
                  Guard::discard($Throwable, $this->OnGuard);
                  try {
                     if ($Watcher !== null) {
                        if ($this->verify()) {
                           $gc = gc_enabled();
                           $stillActive = false;
                           try {
                              if ($gc) {
                                 gc_disable();
                              }
                              if (($this->Watchers[$id] ?? null) === $Watcher) {
                                 if ($Watcher->isActive() === false) {
                                    unset($this->Watchers[$id], $this->masks[$id]);
                                 }
                                 else {
                                    $stillActive = true;
                                 }
                              }
                           }
                           finally {
                              if ($gc) {
                                 $gc = false;
                                 gc_enable();
                              }
                           }
                           if ($stillActive) {
                              $retry[$id] = true;
                              if ($force) {
                                 $retryForced[$id] = true;
                              }
                           }
                        }
                        if ($this->open && $this->pid !== getmypid()) {
                           $this->guard();
                        }
                        $Watcher = null;
                     }
                     else if ($this->verify()) {
                        $gc = gc_enabled();
                        $stillActive = false;
                        try {
                           if ($gc) {
                              gc_disable();
                           }
                           $Dead = $this->Watchers[$id] ?? null;
                           if ($Dead !== null) {
                              if ($Dead->isActive() === false) {
                                 $Watcher = $Dead;
                                 unset($this->Watchers[$id], $this->masks[$id]);
                              }
                              else {
                                 $stillActive = true;
                              }
                           }
                           $Dead = null;
                        }
                        finally {
                           if ($gc) {
                              $gc = false;
                              gc_enable();
                           }
                        }
                        if ($Watcher !== null) {
                           if ($this->open && $this->pid !== getmypid()) {
                              $this->guard();
                           }
                           $Watcher = null;
                        }
                        else if ($stillActive) {
                           $retry[$id] = true;
                           if ($force) {
                              $retryForced[$id] = true;
                           }
                        }
                     }
                  }
                  catch (Throwable $Dtor) {
                     Guard::discard($Dtor, $this->OnGuard);
                  }
                  finally {
                     if ($this->open && $this->pid !== getmypid()) {
                        $this->guard();
                     }
                  }
               }
            }
            $dirty = [];
            $forced = [];
            $processed = 0;
            $allForced = false;
         }
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($verified === false) {
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
         }
         if ($retry !== [] && $this->open) {
            $this->dirty += $retry;
            $retry = [];
         }
         if ($retryForced !== [] && $this->open) {
            $this->forced += $retryForced;
            $retryForced = [];
         }
      }
      finally {
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($Watcher !== null) {
            if ($this->open && $this->pid !== getmypid()) {
               $this->guard();
            }
            try {
               $Watcher = null;
            }
            catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Throwable, $this->OnGuard);
            }
            finally {
               if ($this->open && $this->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         if ($this->open) {
            if ($dirty !== []) {
               $remaining = $processed > 0 ? array_slice($dirty, $processed, null, true) : $dirty;
               if ($remaining !== []) {
                  $this->dirty += $remaining;
                  if ($forced !== []) {
                     $this->forced += $allForced ? $remaining : array_intersect_key($forced, $remaining);
                  }
               }
            }
            if ($retry !== []) {
               $this->dirty += $retry;
            }
            if ($retryForced !== []) {
               $this->forced += $retryForced;
            }
         }
         if ($async) {
            Guard::sync($async, true, $this->OnGuard);
         }
      }
   }

   /**
    * Immediately remove one watcher when called outside `loop()` so a dropped
    * descriptor is never pinned open until the next admission.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    */
   public function drop (int $id, array $reads, array $writes): void
   {
      if (isSet($reads[$id]) || isSet($writes[$id])) {
         return;
      }

      $async = false;
      $Watcher = null;
      $gc = false;
      $dirty = [];
      $retry = [];
      try {
         if (pcntl_async_signals()) {
            Guard::mask($async);
         }

         if ($this->Context === null) {
            unset($this->dirty[$id], $this->forced[$id]);

            return;
         }
         // ? Inherited parent registration: abandon the whole inherited context
         //   instead of calling `Watcher::remove()` on the parent's kernel fd
         if ($this->pid !== getmypid()) {
            $this->abandon();

            return;
         }

         $gc = gc_enabled();
         if ($gc) {
            gc_disable();
         }

         $Watcher = $this->Watchers[$id] ?? null;
         if ($Watcher === null) {
            unset($this->dirty[$id], $this->forced[$id]);

            return;
         }

         try {
            if ($Watcher->isActive()) {
               $Watcher->remove();
            }
         }
         catch (Throwable $Throwable) {
            if ($gc) {
               $gc = false;
               gc_enable();
            }
            Guard::discard($Throwable, $this->OnGuard);
            $gc = gc_enabled();
            if ($gc) {
               gc_disable();
            }
         }

         if ($this->verify() && ($this->Watchers[$id] ?? null) === $Watcher && $Watcher->isActive() === false) {
            unset($this->Watchers[$id], $this->masks[$id], $this->dirty[$id], $this->forced[$id]);
         }
      }
      finally {
         if ($gc) {
            $gc = false;
            gc_enable();
         }
         if ($this->open && $this->pid !== getmypid()) {
            $this->guard();
         }
         if ($Watcher !== null) {
            try {
               $Watcher = null;
            }
            catch (Throwable $Throwable) { // @phpstan-ignore catch.neverThrown
               Guard::discard($Throwable, $this->OnGuard);
            }
            finally {
               if ($this->open && $this->pid !== getmypid()) {
                  $this->guard();
               }
            }
         }
         if ($async) {
            Guard::sync($async, true, $this->OnGuard);
         }
      }
   }

   /**
    * Steady-state wait on an open, owned kernel context with async signals off.
    *
    * Keeps `try/catch` outside `Poll::loop()`'s hot `while` so OPcache tracing
    * JIT compiles the dispatch loop cleanly.
    *
    * @return null|false|list<Watcher> Ready watchers; `null` on EINTR; `false` on failure.
    */
   public function poll (null|Duration $Timeout): null|false|array
   {
      if ($this->Context === null) {
         return false;
      }

      try {
         // ! `maxEvents` stays null: level-triggered backends keep PHP-buffered watchers;
         //   capping under edge-triggered epoll is optional and measurement-gated
         return $this->Context->wait($Timeout);
      }
      catch (FailedPollWaitException $Exception) {
         $this->guard();

         return $Exception->getCode() === FailedPollWaitException::ERROR_INTERRUPTED
            ? null
            : false;
      }
      catch (Throwable $Throwable) {
         Guard::discard($Throwable, $this->OnGuard);

         return false;
      }
   }

   /**
    * Wait on the kernel context.
    *
    * Hot-path fast bypass when `pcntl_async_signals()` is off: pays only one
    * `getmypid()` check and zero signal-mask overhead before `Context::wait()`.
    *
    * @param array<int,resource> $reads
    * @param array<int,resource> $writes
    * @param null|Closure():bool $Changed Returns `true` when pre-wait state mutated under async signals.
    *
    * @return null|false|list<Watcher> Ready watchers; `null` on EINTR; `false` on failure.
    */
   public function await (
      null|float $wait,
      bool $immediate,
      array $reads,
      array $writes,
      bool $running,
      null|Closure $Changed = null,
   ): null|false|array
   {
      // ? Single fork/existence check before waiting
      if ($this->Context === null || $this->pid !== getmypid()) {
         if ($running === false) {
            $this->abandon();

            return [];
         }
         if ($this->renew($reads, $writes, false) === false) {
            return false;
         }

         return [];
      }

      // @ Build timeout: cached 0 ns for immediate poll, bounded nanoseconds for finite wait, null indefinitely
      $Timeout = null;
      if ($immediate) {
         $Timeout = $this->Instant ??= Duration::fromNanoseconds(0);
      }
      else if ($wait !== null) {
         $clamped = is_finite($wait)
            ? min(Timers::HORIZON, max(0.0, $wait))
            : ($wait < 0.0 ? 0.0 : Timers::HORIZON);
         $Timeout = Duration::fromNanoseconds(
            (int) ($clamped * 1_000_000_000)
         );
      }

      // @ Hot path: steady-state workers run with `pcntl_async_signals(false)`
      if (pcntl_async_signals() === false) {
         try {
            // ! `maxEvents` stays null: level-triggered backends keep PHP-buffered watchers;
            //   capping under edge-triggered epoll is optional and measurement-gated
            return $this->Context->wait($Timeout);
         }
         catch (FailedPollWaitException $Exception) {
            $this->guard();

            return $Exception->getCode() === FailedPollWaitException::ERROR_INTERRUPTED
               ? null
               : false;
         }
         catch (Throwable $Throwable) {
            Guard::discard($Throwable, $this->OnGuard);

            return false;
         }
      }

      // @ Async-signals active: flush pending signals before blocking and run a
      //   single-level critical section around `Context::wait()`
      if ($Timeout === null || $Timeout->seconds > 0 || $Timeout->nanoseconds > 0) {
         pcntl_signal_dispatch();
         $this->guard();
         if ($Changed !== null && $Changed()) {
            return [];
         }
      }

      $async = false;
      try {
         Guard::mask($async);

         if ($Changed !== null && $Changed()) {
            return [];
         }
         if ($this->verify() === false) {
            if ($this->renew($reads, $writes, false) === false) {
               return false;
            }

            return [];
         }

         try {
            return $this->Context->wait($Timeout);
         }
         catch (FailedPollWaitException $Exception) {
            $this->guard();

            return $Exception->getCode() === FailedPollWaitException::ERROR_INTERRUPTED
               ? null
               : false;
         }
         catch (Throwable $Throwable) {
            Guard::discard($Throwable, $this->OnGuard);

            return false;
         }
      }
      finally {
         Guard::sync($async, true, $this->OnGuard);
      }
   }

   /**
    * Measure descriptors left to this process: soft `RLIMIT_NOFILE` minus open
    * descriptors and an explicit reserve for the kernel context and accept-and-shed slot.
    */
   private function measure (): int
   {
      $limits = @posix_getrlimit();
      $soft = $limits === false ? null : ($limits['soft openfiles'] ?? null);
      if (is_int($soft) === false) {
         return PHP_INT_MAX;
      }

      $reserve = $this->Context === null ? 2 : 1;

      // ! `scandir()` lists its own directory handle besides `.` and `..`
      $entries = @scandir('/proc/self/fd');
      if ($entries === false) {
         $entries = @scandir('/dev/fd');
      }
      if ($entries === false) {
         if (
            (@is_dir('/proc/self/fd') && @is_readable('/proc/self/fd'))
            || (@is_dir('/dev/fd') && @is_readable('/dev/fd'))
         ) {
            return 0;
         }

         return min(self::FALLBACK, max(2, $soft - 64));
      }

      $open = max(0, count($entries) - 3);

      return max(0, $soft - $open - $reserve);
   }
}
