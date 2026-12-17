<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process\State;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * Process\State::save() resilience under I/O failures:
 * - A refused `rename()` or writable-dir temp write failure never orphans `.tmp`
 *   files and preserves prior state under `Errors::collect()`.
 * - The in-place `rewrite()` fallback never pre-truncates: a failed write
 *   under `RLIMIT_FSIZE` surgically restores the overwritten prefix (and
 *   shrinks back only if the file grew), preserving the prior state so
 *   `check()` stays `true` without tripping `$torn`.
 * - A shrinking rewrite, sparse 256 MiB rewrite, and `clean()` tombstone
 *   truncate cleanly in O(1) memory without resurrecting tombstones.
 * - When rollback itself fails (including under an `@`-ignoring throwing error
 *   handler), `LOCK_EX` is always released and the in-memory torn flag keeps
 *   `check()` true only on the lock holder (never on a non-holder, unlocked
 *   caller, forked grandchild, empty tombstone, or over-cap file) until a later
 *   `save()`, `lock()`, `qualify()`, `clean()` or `detach()` clears it.
 */
return new Test(
   description: 'Process\State: failed rename leaves no .tmp, rewrite rolls back under RLIMIT_FSIZE, and torn fallback guards check()',
   skip: function_exists('pcntl_fork') === false
      || function_exists('posix_setrlimit') === false
      || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $reserved = Temporaries::reserve('state-save-resilience');
      $directory = realpath($reserved) ?: $reserved;

      $Property = new ReflectionClass(State::class)->getProperty('pidsDir');
      $Make = static function (string $name) use ($directory, $Property): State {
         $State = new State($name, (string) getmypid());
         $State->pidFile = "{$directory}/{$name}.json";
         $State->pidLockFile = "{$directory}/{$name}.lock";
         $State->commandFile = "{$directory}/{$name}.command";
         $Property->setValue($State, "{$directory}/");

         return $State;
      };

      // ! Run limit-mutating scenarios in a forked child so the test runner's
      //   RLIMIT_FSIZE and SIGXFSZ disposition are never altered.
      $Fork = static function (Closure $Task): string {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            return '{"error":"no pair"}';
         }
         $child = pcntl_fork();
         if ($child === -1) {
            fclose($Pair[0]);
            fclose($Pair[1]);

            return '{"error":"no fork"}';
         }
         if ($child === 0) {
            fclose($Pair[0]);
            $payload = '';
            try {
               $payload = (string) $Task();
            }
            catch (Throwable $Throwable) {
               $class = $Throwable::class;
               $payload = (string) json_encode(['error' => "{$class}: {$Throwable->getMessage()}"]);
            }
            finally {
               @fwrite($Pair[1], $payload);
               @fclose($Pair[1]);
               posix_kill(posix_getpid(), SIGKILL);
            }
         }
         fclose($Pair[1]);
         $answer = (string) stream_get_contents($Pair[0]);
         fclose($Pair[0]);
         pcntl_waitpid($child, $status);

         return $answer;
      };

      try {
         chmod($directory, 0755);
         // # 1. Refused rename(): throws RuntimeException and leaves zero .tmp files
         $StateA = $Make('RenameRefusal');
         $StateA->save(['master' => 1]);
         $fileA = $StateA->pidFile;
         unlink($fileA);
         mkdir($fileA);

         $classA = '';
         try {
            $StateA->save(['master' => 2]);
         }
         catch (Throwable $Throwable) {
            $classA = $Throwable::class;
         }
         $leftA = glob("{$directory}/RenameRefusal.json.*.tmp") ?: [];
         rmdir($fileA);
         foreach ($leftA as $orphan) {
            @unlink($orphan);
         }

         yield new Assertion(description: 'a refused rename() throws RuntimeException and cleans up its temporary file')
            ->expect(
               [
                  'exception' => $classA,
                  'tmp_left' => count($leftA),
               ],
               Op::Identical,
               [
                  'exception' => RuntimeException::class,
                  'tmp_left' => 0,
               ],
            )
            ->assert();

         // ? chmod(0555) does not block root from creating temporary files;
         //   skip the in-place rewrite legs only when running as euid 0.
         if (posix_geteuid() === 0) {
            return;
         }

         // # 2. Same-size rewrite() failure under RLIMIT_FSIZE=16: prefix rolled back, tail intact
         $StateB = $Make('RewriteSameSize');
         $StateB->lock(LOCK_EX | LOCK_NB);
         $initialB = ['master' => 1, 'workers' => [11, 12], 'padding' => str_repeat('x', 64)];
         $StateB->save($initialB);
         $StateB->lock(LOCK_UN);
         $beforeB = (string) file_get_contents($StateB->pidFile);

         chmod($directory, 0555);
         $rawB = $Fork(static function () use ($StateB): string {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
            $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;

            $locked = $StateB->lock(LOCK_EX | LOCK_NB);
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);

            $class = '';
            try {
               // @ Payload differs from $initialB right at offset 10..15 (within the 16-byte limit)
               $StateB->save(['master' => 99999, 'workers' => [11, 13], 'padding' => str_repeat('x', 60)]);
            }
            catch (Throwable $Throwable) {
               $class = $Throwable::class;
            }
            finally {
               posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
            }

            $after = (string) file_get_contents($StateB->pidFile);
            $read = $StateB->read();
            $check = $StateB->check();

            // ? Prove surgical rollback succeeded without tripping $torn
            file_put_contents($StateB->pidFile, '');
            $checkAfterZero = $StateB->check();
            $StateB->lock(LOCK_UN);

            return (string) json_encode([
               'locked' => $locked,
               'exception' => $class,
               'after' => $after,
               'read' => $read,
               'check' => $check,
               'check_after_zero' => $checkAfterZero,
            ]);
         });
         chmod($directory, 0755);
         /** @var array<string,mixed> $ResultB */
         $ResultB = (array) json_decode($rawB, true);

         yield new Assertion(description: 'rewrite() under RLIMIT_FSIZE=16 rolls back a differing overwritten prefix without tripping torn')
            ->expect(
               [
                  'locked' => $ResultB['locked'] ?? null,
                  'exception' => $ResultB['exception'] ?? null,
                  'same_bytes' => ($ResultB['after'] ?? null) === $beforeB,
                  'same_length' => strlen((string) ($ResultB['after'] ?? '')) === strlen($beforeB),
                  'read_matches' => ($ResultB['read'] ?? null) === $initialB,
                  'check' => $ResultB['check'] ?? null,
                  'check_after_zero' => $ResultB['check_after_zero'] ?? null,
               ],
               Op::Identical,
               [
                  'locked' => true,
                  'exception' => RuntimeException::class,
                  'same_bytes' => true,
                  'same_length' => true,
                  'read_matches' => true,
                  'check' => true,
                  'check_after_zero' => false,
               ],
            )
            ->assert();

         // # 3. Growing rewrite() failure under RLIMIT_FSIZE=16: shrunk back to original length
         $StateC = $Make('RewriteGrow');
         $initialC = ['m' => 1];
         $StateC->save($initialC);
         $beforeC = (string) file_get_contents($StateC->pidFile);

         chmod($directory, 0555);
         $rawC = $Fork(static function () use ($StateC): string {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
            $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);

            $class = '';
            try {
               $StateC->save(['master' => 1, 'workers' => [11, 13], 'padding' => str_repeat('x', 64)]);
            }
            catch (Throwable $Throwable) {
               $class = $Throwable::class;
            }

            return (string) json_encode([
               'exception' => $class,
               'after' => (string) file_get_contents($StateC->pidFile),
               'read' => $StateC->read(),
               'check' => $StateC->check(),
            ]);
         });
         chmod($directory, 0755);
         /** @var array<string,mixed> $ResultC */
         $ResultC = (array) json_decode($rawC, true);

         yield new Assertion(description: 'a growing rewrite() failure restores the prefix and shrinks back to the original size')
            ->expect(
               [
                  'exception' => $ResultC['exception'] ?? null,
                  'same_bytes' => ($ResultC['after'] ?? null) === $beforeC,
                  'same_length' => strlen((string) ($ResultC['after'] ?? '')) === strlen($beforeC),
                  'read_matches' => ($ResultC['read'] ?? null) === $initialC,
                  'check' => $ResultC['check'] ?? null,
               ],
               Op::Identical,
               [
                  'exception' => RuntimeException::class,
                  'same_bytes' => true,
                  'same_length' => true,
                  'read_matches' => true,
                  'check' => true,
               ],
            )
            ->assert();

         // # 4. Shrinking rewrite() succeeds cleanly, and clean() tombstones in place
         $StateD = $Make('RewriteShrinkAndTombstone');
         $StateD->lock(LOCK_EX | LOCK_NB);
         $StateD->save(['master' => 1, 'workers' => [11, 12], 'padding' => str_repeat('x', 64)]);

         chmod($directory, 0555);
         $StateD->save(['m' => 2]);
         $shrunkRead = $StateD->read();
         $shrunkSize = filesize($StateD->pidFile);
         $cleaned = $StateD->clean();
         $tombstoneSize = filesize($StateD->pidFile);
         $tombstoneCheck = $StateD->check();
         chmod($directory, 0755);

         yield new Assertion(description: 'in-place shrinking rewrite and clean() tombstone truncate to exact new length')
            ->expect(
               [
                  'shrunk_read' => $shrunkRead,
                  'shrunk_size' => $shrunkSize,
                  'cleaned' => $cleaned,
                  'tombstone_size' => $tombstoneSize,
                  'tombstone_check' => $tombstoneCheck,
               ],
               Op::Identical,
               [
                  'shrunk_read' => ['m' => 2],
                  'shrunk_size' => strlen('{"m":2}'),
                  'cleaned' => true,
                  'tombstone_size' => 0,
                  'tombstone_check' => false,
               ],
            )
            ->assert();

         // # 5. Torn fallback flag when rollback itself fails: check() stays true
         //   only on the lock holder and clears on save(), lock(), qualify(), clean() and detach()
         $StateE = $Make('RewriteTornFallback');
         $StateE->lock(LOCK_EX | LOCK_NB);
         $StateE->save(['a' => str_repeat('x', 80)]);
         $StateE->lock(LOCK_UN);

         $StateUnlocked = $Make('RewriteTornUnlocked');
         $StateUnlocked->lock(LOCK_EX | LOCK_NB);
         $StateUnlocked->save(['a' => str_repeat('x', 80)]);
         $StateUnlocked->lock(LOCK_UN);

         $StateEmpty = $Make('RewriteTornEmpty');
         $StateEmpty->lock(LOCK_EX | LOCK_NB);
         $StateEmpty->save(['seed' => 1]);
         $StateEmpty->clean();

         $StateOverCap = $Make('RewriteTornOverCap');
         $StateOverCap->lock(LOCK_EX | LOCK_NB);
         $StateOverCap->save(['seed' => 1]);
         $StateOverCap->lock(LOCK_UN);
         file_put_contents($StateOverCap->pidFile, str_repeat('z', 70000));

         chmod($directory, 0555);
         $rawE = $Fork(static function () use ($StateE, $StateUnlocked, $StateEmpty, $StateOverCap, $Make, $Fork, $directory): string {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
            $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;

            // @ Acquire the lock in this child so $StateE->held is true here
            $locked = $StateE->lock(LOCK_EX | LOCK_NB);

            // @ Helper: lower soft limit to 16; on the first fwrite() failure,
            //   drop soft limit to 8 so the 16-byte rollback write fails too
            //   and leaves genuinely torn (invalid JSON) bytes on disk.
            $Tear = static function (State $Target) use ($hard): bool {
               $tightened = false;
               set_error_handler(static function (int $level, string $message) use (&$tightened, $hard): bool {
                  if ($tightened === false && str_contains($message, 'fwrite')) {
                     $tightened = true;
                     posix_setrlimit(POSIX_RLIMIT_FSIZE, 8, $hard);
                  }

                  return true;
               });
               posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);
               $threw = false;
               try {
                  $Target->save(['b' => 12345, 'c' => str_repeat('y', 80)]);
               }
               catch (RuntimeException) {
                  $threw = true;
               }
               finally {
                  restore_error_handler();
                  posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
               }

               return $threw;
            };

            $threw = $Tear($StateE);

            $readWhileTorn = $StateE->read();
            $checkHolderWhileTorn = $StateE->check();
            $Other = $Make('RewriteTornFallback');
            $checkOtherWhileTorn = $Other->check();

            // @ Forked grandchild inherits torn $StateE but NOT the lock ($held === false)
            $grandchildRaw = $Fork(static function () use ($StateE): string {
               return (string) json_encode([
                  'check' => $StateE->check(),
               ]);
            });
            /** @var array<string,mixed> $Grandchild */
            $Grandchild = (array) json_decode($grandchildRaw, true);
            $checkGrandchildWhileTorn = $Grandchild['check'] ?? null;

            // @ Acquire the lock through a sibling State so $Target->held becomes true
            //   without calling $Target->lock() (which would itself clear $torn).
            $ProbeUntorn = static function (State $Target, string $name) use ($Make): bool {
               $Other = $Make($name);
               $acquired = $Other->lock(LOCK_EX | LOCK_NB);
               try {
                  return $acquired && $Target->held === true && $Target->check() === false;
               }
               finally {
                  $Other->lock(LOCK_UN);
               }
            };

            // @ Unlocked State must never set $torn, even when a sibling holds the lock
            $unlockedThrew = $Tear($StateUnlocked);
            $checkUnlockedAfterTear = $StateUnlocked->check();
            $unlockedUntorn = $ProbeUntorn($StateUnlocked, 'RewriteTornUnlocked');

            // @ A successful in-place save() clears the torn flag
            $StateE->save(['recovered' => true]);
            $readAfterSave = $StateE->read();
            // ? Prove torn was cleared: manually zeroing the file now makes check() false
            file_put_contents($StateE->pidFile, '');
            $checkAfterSaveClearedTorn = $StateE->check();

            // @ Re-trigger torn, then prove atomic-rename save() clears it
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeAtomicSave = $StateE->check();
            chmod($directory, 0755);
            $StateE->save(['atomic' => true]);
            $readAfterAtomicSave = $StateE->read();
            file_put_contents($StateE->pidFile, '');
            $checkAfterAtomicSaveClearedTorn = $StateE->check();
            chmod($directory, 0555);

            // @ Re-trigger torn, then prove lock(LOCK_UN) clears it without calling $StateE->lock()
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeUnlock = $StateE->check();
            $StateE->lock(LOCK_UN);
            $unlockClearedTorn = $ProbeUntorn($StateE, 'RewriteTornFallback');
            $StateE->lock(LOCK_EX | LOCK_NB);

            // @ Re-trigger torn, then prove lock(LOCK_EX | LOCK_NB) itself clears it
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeRelock = $StateE->check();
            $relockedWhileTorn = $StateE->lock(LOCK_EX | LOCK_NB);
            $checkAfterRelock = $StateE->check();

            // @ Re-trigger torn, then prove qualify() clears it while the lock stays held
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeQualify = $StateE->check();
            $otherQualifier = getmypid();
            $StateE->qualify("other-{$otherQualifier}");
            $checkOnOtherQualify = $StateE->check();
            $StateE->qualify(null);
            $heldAfterRequalify = $StateE->held;
            $checkAfterRequalify = $StateE->check();

            // @ Re-trigger torn, then prove clean() clears it without calling $StateE->lock()
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeClean = $StateE->check();
            $StateE->clean();
            $cleanClearedTorn = $ProbeUntorn($StateE, 'RewriteTornFallback');
            $StateE->lock(LOCK_EX | LOCK_NB);

            // @ Re-trigger torn, then prove detach() clears it without calling $StateE->lock()
            $StateE->save(['a' => str_repeat('x', 80)]);
            $Tear($StateE);
            $checkBeforeDetach = $StateE->check();
            $StateE->detach();
            $checkAfterDetach = $StateE->check();
            $detachClearedTorn = $ProbeUntorn($StateE, 'RewriteTornFallback');
            $StateE->lock(LOCK_EX | LOCK_NB);
            $StateE->clean();

            // @ Empty 0-byte tombstone and over-64-KiB invalid files never flip check() to true
            $emptyLocked = $StateEmpty->lock(LOCK_EX | LOCK_NB);
            $emptyThrew = $Tear($StateEmpty);
            clearstatcache(true, $StateEmpty->pidFile);
            $emptySizeAfter = filesize($StateEmpty->pidFile);
            $checkEmptyAfterTear = $StateEmpty->check();
            $StateEmpty->clean();

            $overCapLocked = $StateOverCap->lock(LOCK_EX | LOCK_NB);
            $overCapThrew = $Tear($StateOverCap);
            $readOverCapAfterTear = $StateOverCap->read();
            $checkOverCapAfterTear = $StateOverCap->check();
            $StateOverCap->clean();

            return (string) json_encode([
               'locked' => $locked,
               'threw' => $threw,
               'read_while_torn' => $readWhileTorn,
               'check_holder_while_torn' => $checkHolderWhileTorn,
               'check_other_while_torn' => $checkOtherWhileTorn,
               'check_grandchild_while_torn' => $checkGrandchildWhileTorn,
               'unlocked_threw' => $unlockedThrew,
               'check_unlocked_after_tear' => $checkUnlockedAfterTear,
               'unlocked_untorn' => $unlockedUntorn,
               'read_after_save' => $readAfterSave,
               'check_after_save_cleared_torn' => $checkAfterSaveClearedTorn,
               'check_before_atomic_save' => $checkBeforeAtomicSave,
               'read_after_atomic_save' => $readAfterAtomicSave,
               'check_after_atomic_save_cleared_torn' => $checkAfterAtomicSaveClearedTorn,
               'check_before_unlock' => $checkBeforeUnlock,
               'unlock_cleared_torn' => $unlockClearedTorn,
               'check_before_relock' => $checkBeforeRelock,
               'relocked_while_torn' => $relockedWhileTorn,
               'check_after_relock' => $checkAfterRelock,
               'check_before_qualify' => $checkBeforeQualify,
               'check_on_other_qualify' => $checkOnOtherQualify,
               'held_after_requalify' => $heldAfterRequalify,
               'check_after_requalify' => $checkAfterRequalify,
               'check_before_clean' => $checkBeforeClean,
               'clean_cleared_torn' => $cleanClearedTorn,
               'check_before_detach' => $checkBeforeDetach,
               'check_after_detach' => $checkAfterDetach,
               'detach_cleared_torn' => $detachClearedTorn,
               'empty_locked' => $emptyLocked,
               'empty_threw' => $emptyThrew,
               'empty_size_after' => $emptySizeAfter,
               'check_empty_after_tear' => $checkEmptyAfterTear,
               'overcap_locked' => $overCapLocked,
               'overcap_threw' => $overCapThrew,
               'read_overcap_after_tear' => $readOverCapAfterTear,
               'check_overcap_after_tear' => $checkOverCapAfterTear,
            ]);
         });
         chmod($directory, 0755);
         /** @var array<string,mixed> $ResultE */
         $ResultE = (array) json_decode($rawE, true);

         yield new Assertion(description: 'torn guards check() only on the lock holder and clears on save(), lock(), qualify(), clean() and detach()')
            ->expect(
               $ResultE,
               Op::Identical,
               [
                  'locked' => true,
                  'threw' => true,
                  'read_while_torn' => null,
                  'check_holder_while_torn' => true,
                  'check_other_while_torn' => false,
                  'check_grandchild_while_torn' => false,
                  'unlocked_threw' => true,
                  'check_unlocked_after_tear' => false,
                  'unlocked_untorn' => true,
                  'read_after_save' => ['recovered' => true],
                  'check_after_save_cleared_torn' => false,
                  'check_before_atomic_save' => true,
                  'read_after_atomic_save' => ['atomic' => true],
                  'check_after_atomic_save_cleared_torn' => false,
                  'check_before_unlock' => true,
                  'unlock_cleared_torn' => true,
                  'check_before_relock' => true,
                  'relocked_while_torn' => true,
                  'check_after_relock' => false,
                  'check_before_qualify' => true,
                  'check_on_other_qualify' => false,
                  'held_after_requalify' => true,
                  'check_after_requalify' => false,
                  'check_before_clean' => true,
                  'clean_cleared_torn' => true,
                  'check_before_detach' => true,
                  'check_after_detach' => false,
                  'detach_cleared_torn' => true,
                  'empty_locked' => true,
                  'empty_threw' => true,
                  'empty_size_after' => 0,
                  'check_empty_after_tear' => false,
                  'overcap_locked' => true,
                  'overcap_threw' => true,
                  'read_overcap_after_tear' => null,
                  'check_overcap_after_tear' => false,
               ],
            )
            ->assert();

         // # 6. Writable-dir (0755) temp-file write failure under RLIMIT_FSIZE=16
         $StateF = $Make('WritableDirLimit');
         $initialF = ['master' => 1, 'workers' => [21, 22], 'padding' => str_repeat('a', 64)];
         $StateF->save($initialF);
         $beforeF = (string) file_get_contents($StateF->pidFile);

         $rawF = $Fork(static function () use ($StateF, $directory): string {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
            $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);

            $class = '';
            try {
               $StateF->save(['master' => 99999, 'workers' => [21, 23], 'padding' => str_repeat('b', 64)]);
            }
            catch (Throwable $Throwable) {
               $class = $Throwable::class;
            }
            finally {
               posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
            }

            $left = glob("{$directory}/WritableDirLimit.json.*.tmp") ?: [];
            foreach ($left as $orphan) {
               @unlink($orphan);
            }

            return (string) json_encode([
               'exception' => $class,
               'tmp_left' => count($left),
               'after' => (string) file_get_contents($StateF->pidFile),
               'read' => $StateF->read(),
               'check' => $StateF->check(),
            ]);
         });
         /** @var array<string,mixed> $ResultF */
         $ResultF = (array) json_decode($rawF, true);

         yield new Assertion(description: 'writable-dir temp-file write failure under RLIMIT_FSIZE=16 throws RuntimeException, leaves no .tmp and preserves prior state')
            ->expect(
               [
                  'exception' => $ResultF['exception'] ?? null,
                  'tmp_left' => $ResultF['tmp_left'] ?? null,
                  'same_bytes' => ($ResultF['after'] ?? null) === $beforeF,
                  'read_matches' => ($ResultF['read'] ?? null) === $initialF,
                  'check' => $ResultF['check'] ?? null,
               ],
               Op::Identical,
               [
                  'exception' => RuntimeException::class,
                  'tmp_left' => 0,
                  'same_bytes' => true,
                  'read_matches' => true,
                  'check' => true,
               ],
            )
            ->assert();

         // # 7. Sparse 256 MiB pidFile and commandFile: save() and clean() run in O(1) memory
         $StateG = $Make('RewriteSparse');
         $StateG->lock(LOCK_EX | LOCK_NB);
         $StateG->lock(LOCK_UN);
         $sparseSize = 256 * 1024 * 1024;
         $sparseCreated = true;
         foreach ([$StateG->pidFile, $StateG->commandFile] as $sparsePath) {
            $Handle = @fopen($sparsePath, 'wb');
            if ($Handle === false) {
               $sparseCreated = false;
               break;
            }
            $truncated = @ftruncate($Handle, $sparseSize);
            fclose($Handle);
            clearstatcache(true, $sparsePath);
            if ($truncated === false || @filesize($sparsePath) !== $sparseSize) {
               $sparseCreated = false;
               break;
            }
         }

         if ($sparseCreated === false) {
            yield new Assertion(description: 'filesystem refused 256 MiB sparse allocation: O(1) sparse rewrite is not measured')
               ->skip();
         }
         else {
            chmod($directory, 0555);
            $rawG = $Fork(static function () use ($StateG, $sparseSize, $sparseCreated): string {
               clearstatcache(true, $StateG->pidFile);
               clearstatcache(true, $StateG->commandFile);
               $sparseBeforeSave = @filesize($StateG->pidFile) === $sparseSize
                  && @filesize($StateG->commandFile) === $sparseSize;

               memory_reset_peak_usage();
               $baseMemory = memory_get_usage();
               $locked = $StateG->lock(LOCK_EX | LOCK_NB);

               $StateG->save(['sparse' => 'ok']);
               clearstatcache(true, $StateG->pidFile);
               $savedRead = $StateG->read();
               $savedSize = filesize($StateG->pidFile);

               // @ Re-inflate pidFile to 256 MiB sparse so clean() tombstones both 256 MiB files
               $reinflated = false;
               $Handle = @fopen($StateG->pidFile, 'r+b');
               if ($Handle !== false) {
                  $reinflated = @ftruncate($Handle, $sparseSize);
                  fclose($Handle);
               }
               clearstatcache(true, $StateG->pidFile);
               clearstatcache(true, $StateG->commandFile);
               $sparseBeforeClean = $reinflated
                  && @filesize($StateG->pidFile) === $sparseSize
                  && @filesize($StateG->commandFile) === $sparseSize;

               $cleaned = $StateG->clean();
               clearstatcache(true, $StateG->pidFile);
               clearstatcache(true, $StateG->commandFile);
               $pidAfterClean = filesize($StateG->pidFile);
               $commandAfterClean = filesize($StateG->commandFile);
               $checkAfterClean = $StateG->check();
               $peakGrowthUnder16m = (memory_get_peak_usage() - $baseMemory) < 16 * 1024 * 1024;

               return (string) json_encode([
                  'sparse_created' => $sparseCreated,
                  'sparse_before_save' => $sparseBeforeSave,
                  'locked' => $locked,
                  'saved_read' => $savedRead,
                  'saved_size' => $savedSize,
                  'sparse_before_clean' => $sparseBeforeClean,
                  'cleaned' => $cleaned,
                  'pid_after_clean' => $pidAfterClean,
                  'command_after_clean' => $commandAfterClean,
                  'check_after_clean' => $checkAfterClean,
                  'peak_growth_under_16m' => $peakGrowthUnder16m,
               ]);
            });
            chmod($directory, 0755);
            /** @var array<string,mixed> $ResultG */
            $ResultG = (array) json_decode($rawG, true);

            yield new Assertion(description: 'in-place save() and clean() over 256 MiB sparse files succeed in O(1) memory')
               ->expect(
                  $ResultG,
                  Op::Identical,
                  [
                     'sparse_created' => true,
                     'sparse_before_save' => true,
                     'locked' => true,
                     'saved_read' => ['sparse' => 'ok'],
                     'saved_size' => strlen('{"sparse":"ok"}'),
                     'sparse_before_clean' => true,
                     'cleaned' => true,
                     'pid_after_clean' => 0,
                     'command_after_clean' => 0,
                     'check_after_clean' => false,
                     'peak_growth_under_16m' => true,
                  ],
               )
               ->assert();
         }

         // # 8. Custom @-ignoring throwing error handler during rewrite() and rollback
         $StateH = $Make('RewriteThrowingHandler');
         $StateH->lock(LOCK_EX | LOCK_NB);
         $initialH = ['master' => 1, 'workers' => [31, 32], 'padding' => str_repeat('x', 64)];
         $StateH->save($initialH);
         $StateH->lock(LOCK_UN);
         $beforeH = (string) file_get_contents($StateH->pidFile);

         chmod($directory, 0555);
         $rawH = $Fork(static function () use ($StateH, $initialH): string {
            pcntl_signal(SIGXFSZ, SIG_IGN);
            $hard = posix_getrlimit()['hard filesize'] ?? 'unlimited';
            $hard = $hard === 'unlimited' ? POSIX_RLIMIT_INFINITY : (int) $hard;

            $locked = $StateH->lock(LOCK_EX | LOCK_NB);

            // @ (a) Main write throws ErrorException under @-ignoring handler;
            //   finally still probes ftell() and rolls back the dirty prefix cleanly.
            set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
               if (str_contains($message, 'fwrite')) {
                  throw new ErrorException($message, 0, $severity, $file, $line);
               }

               return true;
            });
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);
            $classA = '';
            try {
               $StateH->save(['master' => 99999, 'workers' => [31, 33], 'padding' => str_repeat('x', 60)]);
            }
            catch (Throwable $Throwable) {
               $classA = $Throwable::class;
            }
            finally {
               restore_error_handler();
               posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
            }

            $afterA = (string) file_get_contents($StateH->pidFile);
            $readA = $StateH->read();
            $checkA = $StateH->check();
            file_put_contents($StateH->pidFile, '');
            $checkAfterZeroA = $StateH->check();
            $StateH->save($initialH);

            // @ (b) Both main write and rollback throw ErrorException (limit dropped to 8):
            //   LOCK_EX must still be released (non-blocking LOCK_SH + read() never deadlock)
            //   and $torn must still be set on the lock holder.
            $fwriteErrors = 0;
            set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$fwriteErrors, $hard): bool {
               if (str_contains($message, 'fwrite')) {
                  if ($fwriteErrors === 0) {
                     posix_setrlimit(POSIX_RLIMIT_FSIZE, 8, $hard);
                  }
                  $fwriteErrors++;

                  throw new ErrorException($message, 0, $severity, $file, $line);
               }

               return true;
            });
            posix_setrlimit(POSIX_RLIMIT_FSIZE, 16, $hard);
            $classB = '';
            try {
               $StateH->save(['b' => 12345, 'c' => str_repeat('y', 80)]);
            }
            catch (Throwable $Throwable) {
               $classB = $Throwable::class;
            }
            finally {
               restore_error_handler();
               posix_setrlimit(POSIX_RLIMIT_FSIZE, $hard, $hard);
            }

            $Probe = fopen($StateH->pidFile, 'rb');
            $lockReleasedB = false;
            if ($Probe !== false) {
               $lockReleasedB = flock($Probe, LOCK_SH | LOCK_NB);
               if ($lockReleasedB) {
                  flock($Probe, LOCK_UN);
               }
               fclose($Probe);
            }
            $readB = $lockReleasedB ? $StateH->read() : 'deadlocked';
            $checkB = $lockReleasedB ? $StateH->check() : false;
            $StateH->clean();

            return (string) json_encode([
               'locked' => $locked,
               'exception_a' => $classA,
               'after_a' => $afterA,
               'read_a' => $readA,
               'check_a' => $checkA,
               'check_after_zero_a' => $checkAfterZeroA,
               'exception_b' => $classB,
               'rollback_threw_b' => $fwriteErrors >= 2,
               'lock_released_b' => $lockReleasedB,
               'read_b' => $readB,
               'check_b' => $checkB,
            ]);
         });
         chmod($directory, 0755);
         /** @var array<string,mixed> $ResultH */
         $ResultH = (array) json_decode($rawH, true);

         yield new Assertion(description: 'throwing error handlers still roll back dirty prefixes, release LOCK_EX, and set torn when rollback throws')
            ->expect(
               [
                  'locked' => $ResultH['locked'] ?? null,
                  'exception_a' => $ResultH['exception_a'] ?? null,
                  'same_bytes_a' => ($ResultH['after_a'] ?? null) === $beforeH,
                  'read_matches_a' => ($ResultH['read_a'] ?? null) === $initialH,
                  'check_a' => $ResultH['check_a'] ?? null,
                  'check_after_zero_a' => $ResultH['check_after_zero_a'] ?? null,
                  'exception_b' => $ResultH['exception_b'] ?? null,
                  'rollback_threw_b' => $ResultH['rollback_threw_b'] ?? null,
                  'lock_released_b' => $ResultH['lock_released_b'] ?? null,
                  'read_b' => $ResultH['read_b'] ?? null,
                  'check_b' => $ResultH['check_b'] ?? null,
               ],
               Op::Identical,
               [
                  'locked' => true,
                  'exception_a' => ErrorException::class,
                  'same_bytes_a' => true,
                  'read_matches_a' => true,
                  'check_a' => true,
                  'check_after_zero_a' => false,
                  'exception_b' => ErrorException::class,
                  'rollback_threw_b' => true,
                  'lock_released_b' => true,
                  'read_b' => null,
                  'check_b' => true,
               ],
            )
            ->assert();
      }
      finally {
         @chmod($directory, 0755);
         foreach (@scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
               continue;
            }
            $path = "{$directory}/{$entry}";
            if (is_link($path) || is_dir($path) === false) {
               @unlink($path);
            }
            else {
               @rmdir($path);
            }
         }
         @rmdir($directory);
      }
   }),
);
