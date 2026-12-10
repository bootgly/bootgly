<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI;


use const PCNTL_EINTR;
use const SIGKILL;
use const SIGTERM;
use const STDERR;
use const STDIN;
use const STDOUT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const WNOHANG;
use function chdir;
use function cli_get_process_title;
use function cli_set_process_title;
use function defined;
use function fclose;
use function feof;
use function file_get_contents;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function is_dir;
use function is_executable;
use function is_finite;
use function is_int;
use function is_readable;
use function is_resource;
use function is_string;
use function is_writable;
use function microtime;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal_dispatch;
use function pcntl_waitpid;
use function posix_get_last_error;
use function posix_getegid;
use function posix_geteuid;
use function posix_getgid;
use function posix_getpid;
use function posix_getuid;
use function posix_kill;
use function posix_setgid;
use function posix_setsid;
use function posix_setuid;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function trim;
use function umask;
use function usleep;
use Closure;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ABI\Events\Selector;
use Bootgly\ABI\Events\Selector\Interests;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Process\Children;
use Bootgly\ACI\Process\Group;
use Bootgly\ACI\Process\Signals;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\User;


class Process
{
   /** POSIX `EPERM` errno: target exists, owned by another account. */
   private const int EPERM = 1;


   // * Config
   // ...

   // * Data
   public string $title {
      get {
         $title = cli_get_process_title();

         if (!$title) {
            $title = 'Bootgly: unknown process';
         }

         return $title;
      }
      set (string $value) {
         cli_set_process_title($value);
      }
   }

   // * Metadata
   public private(set) Children $Children;

   public Signals $Signals;

   public State $State;

   public User $User;
   public Group $Group;

   public int $id {
      get => posix_getpid();
   }
   public string $level {
      get => $this->id === $this->master
         ? 'master'
         : 'child';
   }
   // # Id
   public static int $index = 0;
   public private(set) int $master;
   private bool $descended = false;
   // # Lifecycle
   public bool $stopping = false;
   public bool $reloading = false;
   // # Daemon
   /** @var resource|null Readiness socket held by a daemon child until `announce()`. */
   private mixed $readyStream = null;
   /** @var array<int,resource> Process-lifetime `/dev/null` descriptors keeping FDs 0–2 open across GC. */
   private static array $daemonStreams = [];
   // # Capabilities
   private static null|bool $PCNTL = null;
   private static null|bool $POSIX = null;
   private static null|bool $POSIXError = null;


   public function __construct (string $id, null|string $instance = null)
   {
      $this->master = posix_getpid();

      $this->Children = new Children;

      $this->Signals  = new Signals($this);

      $this->State    = new State($id, $instance);

      $this->User     = new User;
      $this->Group    = new Group;
   }

   /**
    * Check whether a process (or process group) is alive.
    *
    * Uses `posix_kill($target, 0)` with `EPERM` semantics: a process owned by
    * another user that refuses our signal still exists and returns `true`,
    * whereas `ESRCH` (absent) returns `false`. Non-positive PIDs always return
    * `false` (never probing PID 0 or -1). On Linux, an un-reaped zombie (`Z`)
    * or dead (`X`) individual PID is reported as not alive, and when `ext-posix`
    * is unavailable `/proc/<pid>/stat` (falling back to `/proc/<pid>`) is probed
    * instead.
    *
    * @param int $PID Positive process ID (or positive process group ID when `$group` is true).
    * @param bool $group When true, probe the process group `-$PID` instead of the single PID.
    */
   public static function check (int $PID, bool $group = false): bool
   {
      // ? Never pass 0 or a negative value to posix_kill()
      if ($PID <= 0) {
         return false;
      }

      $POSIX = self::$POSIX ??= function_exists('posix_kill');

      // ? On Linux, inspect /proc/<pid>/stat first:
      //   - a zombie ('Z') or dead ('X') answers signal 0 while running nothing -> false
      //   - without ext-posix, a live /proc/<pid> entry still proves existence
      if ($group === false) {
         $stat = @file_get_contents("/proc/{$PID}/stat", false, null, 0, 512);
         if (is_string($stat)) {
            $close = strrpos($stat, ')');
            if (
               $close !== false
               && isset($stat[$close + 2])
               && ($stat[$close + 2] === 'Z' || $stat[$close + 2] === 'X')
            ) {
               return false;
            }

            if ($POSIX === false) {
               return true;
            }
         }
         else if ($POSIX === false) {
            return @is_dir("/proc/{$PID}");
         }
      }
      else if ($POSIX === false) {
         return false;
      }

      $target = $group ? -$PID : $PID;

      // ?: Reachable and alive
      if (@posix_kill($target, 0) === true) {
         return true;
      }

      // : EPERM proves existence (owned by another UID); ESRCH means absent
      return (self::$POSIXError ??= function_exists('posix_get_last_error'))
         && posix_get_last_error() === self::EPERM;
   }

   /**
    * Claim the current PID as this Process instance's master after an external
    * daemon fork. A worker created through descend() can never promote itself.
    */
   public function claim (): bool
   {
      if ($this->descended || $this->Children->PIDs !== []) {
         return false;
      }

      $this->master = posix_getpid();

      return true;
   }

   /**
    * Enter a forked worker with no inherited authority over sibling PIDs.
    */
   public function descend (int $index): bool
   {
      if ($this->id === $this->master) {
         return false;
      }

      if (is_resource($this->readyStream)) {
         @fclose($this->readyStream);
      }
      $this->readyStream = null;

      $this->Children = new Children;
      self::$index = $index + 1;
      $this->descended = true;

      return true;
   }

   /**
    * Drop privileges to the given user (and optional group) in fail-closed order.
    *
    * Sequence: resolve user/group → optional `State::own()` while still root →
    * `posix_setgid()` → `posix_initgroups()` → `posix_setuid()` → verify real
    * and effective UID/GID. Idempotent when the process already runs as the
    * target UID/GID; throws `RuntimeException` on any failure (never silently
    * continues with elevated privileges).
    *
    * @param string $user Target system username.
    * @param null|string $group Optional target group name (defaults to the user's primary group).
    * @param bool $own When true (and this process is the master), transfer `State` file ownership first.
    *
    * @throws RuntimeException When lookup, ownership handoff, privilege transition or verification fails.
    */
   public function demote (string $user, null|string $group = null, bool $own = false): void
   {
      // ?
      if (
         function_exists('posix_setgid') === false
         || function_exists('posix_setuid') === false
         || function_exists('posix_getuid') === false
         || function_exists('posix_geteuid') === false
         || function_exists('posix_getgid') === false
         || function_exists('posix_getegid') === false
         || function_exists('posix_initgroups') === false
      ) {
         throw new RuntimeException('POSIX privilege functions are not available.');
      }

      // ! Resolve user
      $userInfo = $this->User->info($user);
      if (
         $userInfo === false
         || is_int($userInfo['uid'] ?? null) === false
         || is_int($userInfo['gid'] ?? null) === false
      ) {
         throw new RuntimeException("User \"{$user}\" not found: cannot drop privileges.");
      }

      $UID = $userInfo['uid'];
      $GID = $userInfo['gid'];

      // ! Resolve optional group
      if ($group !== null) {
         $groupInfo = $this->Group->info($group);
         if ($groupInfo === false || is_int($groupInfo['gid'] ?? null) === false) {
            throw new RuntimeException("Group \"{$group}\" not found: cannot drop privileges.");
         }

         $GID = $groupInfo['gid'];
      }

      // ?: Idempotent when already running as the exact target identity
      if (
         posix_getuid() === $UID
         && posix_geteuid() === $UID
         && posix_getgid() === $GID
         && posix_getegid() === $GID
      ) {
         return;
      }

      // ? Switching to another UID/GID requires effective root so saved UID is also cleared
      if (posix_geteuid() !== 0) {
         throw new RuntimeException(
            "Cannot drop privileges to {$user} (UID {$UID}, GID {$GID}): process is not privileged."
         );
      }

      // @ Optional state handoff while still root (master only)
      if ($own && $this->level === 'master' && $this->State->own($UID, $GID) === false) {
         throw new RuntimeException('Failed to transfer process state ownership before dropping privileges.');
      }

      // @ Drop in strict order: primary GID → supplementary groups → UID
      if (@posix_setgid($GID) === false) {
         throw new RuntimeException("Failed to set GID to {$GID}.");
      }

      if (@$this->Group->init($user, $GID) === false) {
         throw new RuntimeException("Failed to initialize supplementary groups for user \"{$user}\".");
      }

      if (@posix_setuid($UID) === false) {
         throw new RuntimeException("Failed to set UID to {$UID}.");
      }

      // ? Defense in depth: verify saved UID cannot re-escalate and real/effective identity dropped
      if ($UID !== 0 && @posix_setuid(0) === true) {
         throw new RuntimeException(
            "Privilege transition verification failed for {$user}: saved UID still allows escalation."
         );
      }
      if (
         posix_getuid() !== $UID
         || posix_geteuid() !== $UID
         || posix_getgid() !== $GID
         || posix_getegid() !== $GID
      ) {
         throw new RuntimeException(
            "Privilege transition verification failed for {$user} (expected UID {$UID}, GID {$GID})."
         );
      }
   }

   /**
    * Fork into a background session-leading daemon process.
    *
    * Performs a single fork + `posix_setsid()` + `claim()`, applies optional
    * `umask`/`chdir`, and detaches `STDIN`/`STDOUT`/`STDERR` to `/dev/null`
    * (retaining the streams so FDs 0–2 stay pinned).
    *
    * Returns the daemon PID (`> 0`) in the launcher process and `0` in the
    * daemon child. When `$timeout > 0.0`, the launcher waits up to `$timeout`
    * seconds (via `ABI\Events\Selector`) for the daemon to call `announce()`,
    * terminating and reaping the daemon lineage on timeout or fault.
    *
    * @param null|string $directory Optional working directory to `chdir()` into in the daemon.
    * @param null|int $umask Optional umask applied in the daemon (default `0022`; `null` leaves unchanged).
    * @param bool $detach Redirect `STDIN`/`STDOUT`/`STDERR` to `/dev/null` in the daemon.
    * @param float $timeout Readiness handshake budget in seconds (`0.0` returns immediately in launcher).
    *
    * @throws InvalidArgumentException When `$timeout` is negative, non-finite or exceeds `Watcher::HORIZON`.
    * @throws RuntimeException When forking, session setup, `/dev/null` detach, readiness handshake or `chdir` fails.
    *
    * @return int Daemon PID (`> 0`) in the launcher; `0` in the daemon child.
    */
   public function daemonize (
      null|string $directory = null,
      null|int $umask = 0022,
      bool $detach = true,
      float $timeout = 0.0
   ): int
   {
      // ?
      if (is_finite($timeout) === false || $timeout < 0.0 || $timeout > Watcher::HORIZON) {
         throw new InvalidArgumentException('Daemon readiness timeout must be zero or a positive finite number of seconds up to the horizon.');
      }
      if (function_exists('pcntl_fork') === false || function_exists('posix_setsid') === false) {
         throw new RuntimeException('pcntl_fork() and posix_setsid() are required to daemonize.');
      }
      if ($this->descended || $this->Children->PIDs !== [] || $this->Children->retirees !== []) {
         throw new RuntimeException('Cannot daemonize a descended worker or a process that already owns children.');
      }
      if ($directory !== null && (@is_dir($directory) === false || @is_executable($directory) === false)) {
         throw new RuntimeException("Daemon directory \"{$directory}\" is not accessible.");
      }
      if ($detach && (@is_readable('/dev/null') === false || @is_writable('/dev/null') === false)) {
         throw new RuntimeException('Cannot detach standard descriptors: /dev/null is not accessible.');
      }

      // ! Readiness socket pair when the launcher waits for startup confirmation
      $Pair = null;
      if ($timeout > 0.0) {
         $Pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('Failed to create the daemon readiness channel.');
         }
      }

      $PID = pcntl_fork();
      if ($PID === -1) {
         if ($Pair !== null) {
            fclose($Pair[0]);
            fclose($Pair[1]);
         }

         throw new RuntimeException('Failed to fork daemon process.');
      }

      // # Launcher (parent)
      if ($PID > 0) {
         if ($Pair === null) {
            return $PID;
         }

         fclose($Pair[1]);
         stream_set_blocking($Pair[0], false);

         $message = $this->await($Pair[0], $timeout);
         fclose($Pair[0]);

         // ?: Daemon confirmed readiness
         if ($message === "OK\n") {
            return $PID;
         }

         // @ Startup failed or timed out: stop and reap the failed daemon lineage
         $this->terminate($PID);

         $fault = str_starts_with($message, 'ERR:')
            ? trim(substr($message, 4))
            : '';

         throw new RuntimeException(
            $fault !== ''
               ? "Daemon startup failed: {$fault}"
               : 'Daemon startup failed before readiness was acknowledged.'
         );
      }

      // # Daemon (child)
      if ($Pair !== null) {
         fclose($Pair[0]);
         $this->readyStream = $Pair[1];
      }

      if (posix_setsid() === -1) {
         $this->announce('Failed to create daemon session.');

         exit(1);
      }

      if ($this->claim() === false) {
         $this->announce('Failed to claim daemon process ownership.');

         exit(1);
      }

      if ($umask !== null) {
         umask($umask);
      }

      if ($directory !== null && @chdir($directory) === false) {
         $this->announce("Failed to change directory to {$directory}.");

         exit(1);
      }

      if ($detach && $this->detach() === false) {
         $this->announce('Failed to detach standard descriptors onto /dev/null.');

         exit(1);
      }

      // :
      return 0;
   }

   /**
    * Acknowledge daemon startup readiness (or report a startup fault) to a
    * waiting `daemonize(timeout: ...)` launcher and close the handshake pipe.
    *
    * @param string $fault Empty string signals ready; non-empty reports a startup fault.
    *
    * @return bool True when readiness was acknowledged cleanly; false when no channel is open,
    *    writing failed, or a fault was sent.
    */
   public function announce (string $fault = ''): bool
   {
      // ?
      if (is_resource($this->readyStream) === false) {
         return false;
      }

      $Stream = $this->readyStream;
      $this->readyStream = null;

      $isFault = $fault !== '';
      $clean = $isFault ? str_replace(["\r", "\n"], ' ', trim($fault)) : '';
      $payload = $isFault ? "ERR:{$clean}\n" : "OK\n";
      $length = strlen($payload);
      $offset = 0;

      // @@
      while ($offset < $length) {
         $written = @fwrite($Stream, substr($payload, $offset));
         if ($written === false || $written === 0) {
            break;
         }
         $offset += $written;
      }

      fclose($Stream);

      // :
      return $isFault === false && $offset === $length;
   }

   public function fork (int $workers, Closure $instance): void
   {
      for ($index = 0; $index < $workers; $index++) {
         $PID = pcntl_fork();

         // # Child process
         if ($PID === 0) {
            if ($this->descend($index) === false) {
               exit(1);
            }

            $instance($this, $index);

            exit(0);
         }
         // # Master process
         else if ($PID > 0) {
            $this->Children->push($PID, $index);
         }
         // Error
         else if ($PID === -1) {
            die('Could not fork process!');
         }
      }
   }

   /**
    * Recover exited children — reap via pcntl_waitpid.
    * Returns the dead worker index, PID, wait status and whether it was a
    * retiree for the caller to handle reforking: the status tells an orderly
    * exit (`pcntl_wifexited()` and `pcntl_wexitstatus()` read its code — a
    * worker recycle, say) from a crash or a kill (`pcntl_wifsignaled()`); a
    * retiree (`Children->retire()`) was already replaced in its slot, so its
    * exit never calls for another child.
    *
    * @return array{int,int,int,bool}|null [deadIndex, deadPID, status, retired] or null if none reaped.
    */
   public function recover (): null|array
   {
      // ? Do not refork workers we are intentionally stopping or draining for a
      //   reload — the master reaps those itself; reforking would fight the drain.
      if ($this->stopping || $this->reloading) {
         return null;
      }

      // :
      return $this->Children->reap();
   }

   // ---

   /**
    * Read the daemon readiness handshake up to `$timeout` seconds using `ABI\Events\Selector`.
    *
    * @param resource $Stream Non-blocking read end of the readiness socket pair.
    */
   private function await (mixed $Stream, float $timeout): string
   {
      $Selector = new Selector;
      $Selector->watch($Stream, Interests::Read, $Stream);

      $PCNTL = self::$PCNTL ??= function_exists('pcntl_signal_dispatch');
      $deadline = $Selector->Clock->tick + (int) ($timeout * 1_000_000_000);
      $buffer = '';

      // @@
      while (strlen($buffer) < 4096) {
         $ready = $Selector->wait($deadline);

         if ($ready === 0) {
            if ($Selector->interrupted) {
               if ($PCNTL) {
                  pcntl_signal_dispatch();
               }

               continue;
            }

            // ? Deadline elapsed
            break;
         }

         $chunk = @fread($Stream, 4096 - strlen($buffer));
         if ($chunk === false || ($chunk === '' && feof($Stream))) {
            break;
         }

         $buffer .= $chunk;
         if (str_contains($buffer, "\n")) {
            $newline = strpos($buffer, "\n");
            if ($newline !== false) {
               $buffer = substr($buffer, 0, $newline + 1);
            }
            break;
         }
      }

      $Selector->forget($Stream);

      // :
      return $buffer;
   }

   /**
    * Stop and reap a daemon child whose startup readiness failed or timed out.
    */
   private function terminate (int $PID): void
   {
      if (self::check($PID, group: true)) {
         @posix_kill(-$PID, SIGTERM);
      }
      else if (self::check($PID)) {
         @posix_kill($PID, SIGTERM);
      }

      $reaped = pcntl_waitpid($PID, $status, WNOHANG);
      $deadline = microtime(true) + 2.0;

      // @@
      while ($reaped === 0 && microtime(true) < $deadline) {
         usleep(25_000);
         $reaped = pcntl_waitpid($PID, $status, WNOHANG);
      }

      if (self::check($PID, group: true)) {
         @posix_kill(-$PID, SIGKILL);
      }
      else if ($reaped === 0 && self::check($PID)) {
         @posix_kill($PID, SIGKILL);
      }

      if ($reaped === 0) {
         $hasErrno = function_exists('pcntl_get_last_error') && defined('PCNTL_EINTR');
         do {
            $reaped = pcntl_waitpid($PID, $status);
         } while ($reaped === -1 && $hasErrno && pcntl_get_last_error() === PCNTL_EINTR);
      }
   }

   /**
    * Detach standard file descriptors from the controlling terminal onto `/dev/null`.
    *
    * Fails closed: returns `false` (closing any partial handles) if any of the
    * three `/dev/null` descriptors cannot be opened.
    */
   private function detach (): bool
   {
      foreach (self::$daemonStreams as $Stream) {
         if (is_resource($Stream)) {
            @fclose($Stream);
         }
      }
      self::$daemonStreams = [];

      if (defined('STDIN') && is_resource(STDIN)) {
         @fclose(STDIN);
      }
      if (defined('STDOUT') && is_resource(STDOUT)) {
         @fclose(STDOUT);
      }
      if (defined('STDERR') && is_resource(STDERR)) {
         @fclose(STDERR);
      }

      $in = @fopen('/dev/null', 'r');
      $out = @fopen('/dev/null', 'w');
      $err = @fopen('/dev/null', 'w');

      if (
         is_resource($in) === false
         || is_resource($out) === false
         || is_resource($err) === false
      ) {
         foreach ([$in, $out, $err] as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }

         return false;
      }

      self::$daemonStreams = [$in, $out, $err];

      // :
      return true;
   }
}
