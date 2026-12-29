<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces;


use const AF_UNIX;
use const P_PID;
use const PCNTL_EINTR;
use const SIG_DFL;
use const SIG_SETMASK;
use const SIGALRM;
use const SIGCHLD;
use const SIGCONT;
use const SIGHUP;
use const SIGINT;
use const SIGIO;
use const SIGIOT;
use const SIGKILL;
use const SIGQUIT;
use const SIGTERM;
use const SIGTSTP;
use const SIGURG;
use const SIGUSR1;
use const SIGUSR2;
use const SOCK_STREAM;
use const STDERR;
use const STDIN;
use const STDOUT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const WEXITED;
use const WNOHANG;
use const WNOWAIT;
use function array_filter;
use function array_values;
use function base64_decode;
use function base64_encode;
use function basename;
use function bin2hex;
use function chmod;
use function clearstatcache;
use function constant;
use function ctype_digit;
use function defined;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function fflush;
use function file_exists;
use function file_get_contents;
use function fopen;
use function fread;
use function function_exists;
use function fwrite;
use function get_included_files;
use function get_resources;
use function getenv;
use function glob;
use function hash_algos;
use function hash_file;
use function hrtime;
use function implode;
use function in_array;
use function is_array;
use function is_dir;
use function is_executable;
use function is_file;
use function is_int;
use function is_link;
use function is_resource;
use function is_string;
use function is_writable;
use function json_decode;
use function json_encode;
use function lstat;
use function ltrim;
use function max;
use function min;
use function mkdir;
use function pcntl_exec;
use function pcntl_fork;
use function pcntl_get_last_error;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_sigprocmask;
use function pcntl_waitid;
use function pcntl_waitpid;
use function posix_geteuid;
use function posix_getpgid;
use function posix_getpid;
use function posix_getppid;
use function posix_getuid;
use function posix_kill;
use function posix_setpgid;
use function posix_setsid;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function putenv;
use function random_bytes;
use function readlink;
use function realpath;
use function rmdir;
use function scandir;
use function socket_create_pair;
use function socket_export_stream;
use function sort;
use function stat;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function time;
use function trim;
use function umask;
use function unlink;
use function usleep;
use function var_export;
use Closure;
use Throwable;

use Bootgly\ACI\Process\Descendants;
use Bootgly\ACI\Process\State;
use Bootgly\WPI\Endpoints\Servers\Reporter;


/**
 * Shared read-only reload preflight, loaded-file drift detection, PID-reuse
 * process start inspection, and startup-script FD hygiene for WPI server
 * interfaces (`TCP_Server_CLI` and `UDP_Server_CLI`).
 */
final class Preflight
{
   // * Config
   public const string TOKEN = 'BOOTGLY_RELOAD_PREFLIGHT';
   public const string START = 'BOOTGLY_RELOAD_PREFLIGHT_START';
   public const int DEFAULT_TIMEOUT = 10;

   // * Metadata
   /**
    * Active parent end of the preflight IPC socket pair, closed in forked
    * workers via `detach()`.
    *
    * @var resource|null
    */
   private static mixed $Channel = null;


   /**
    * Detect whether this process is running as a reload preflight child and
    * return its validated 64-hex token, or `null` on an ordinary launch.
    */
   public static function detect (): null|string
   {
      $token = getenv(self::TOKEN);
      if (is_string($token) === false || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
         return null;
      }

      // :
      return $token;
   }

   /**
    * Close the parent's active preflight channel descriptor inside a forked
    * child process (e.g. a worker respawned while a preflight is in flight).
    */
   public static function detach (): void
   {
      if (is_resource(self::$Channel)) {
         fclose(self::$Channel);
      }
      self::$Channel = null;
   }

   /**
    * Complete a reload preflight probe at `start()` entry when launched with
    * `BOOTGLY_RELOAD_PREFLIGHT`. Runs `$Validate`, reports any failure on the
    * dedicated error channel (FD 4) or sends the OK token + loaded-file
    * manifest on FD 3, then terminates via `SIGKILL` so no application
    * `register_shutdown_function()` runs while the live server is serving.
    *
    * @param Closure(): (null|string) $Validate Returns `null` on pass or an error reason string on failure.
    */
   public static function endorse (Closure $Validate): void
   {
      $token = self::detect();
      if ($token === null) {
         return;
      }

      putenv(self::TOKEN);
      $startRaw = getenv(self::START);
      putenv(self::START);
      $proveStart = is_string($startRaw) && ctype_digit($startRaw) ? (int) $startRaw : null;
      if (defined('BOOTGLY_PROJECT')) {
         $Project = BOOTGLY_PROJECT;
         $Project->detached = true;
      }

      $error = null;
      $exitCode = 1;
      try {
         $error = $Validate();
      }
      catch (Throwable $Throwable) {
         $class = $Throwable::class;
         $error = "{$class}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}";
         $exitCode = 255;
      }

      if ($error !== null) {
         $payload = "EXIT:{$exitCode}\n{$error}\n";
         $ErrorChannel = @fopen('php://fd/4', 'wb');
         if (is_resource($ErrorChannel)) {
            self::write($ErrorChannel, $payload);
            @fflush($ErrorChannel);
            fclose($ErrorChannel);
         }
         else {
            @fwrite(STDERR, "{$error}\n");
            @fflush(STDERR);
         }

         self::close();
         if (function_exists('posix_kill') && function_exists('posix_getpid')) {
            posix_kill(posix_getpid(), SIGKILL);
         }
         exit($exitCode);
      }

      // @ Capture loaded files for post-drain drift detection and flag any file
      //   modified during the preflight window before terminating
      $changed = false;
      $captured = self::capture(get_included_files(), $proveStart, $changed);
      $payload = "OK:{$token}\n";
      if ($changed) {
         $payload .= "CHANGED:1\n";
      }
      $encoded = json_encode($captured);
      if (is_string($encoded) && strlen($encoded) <= 524288) {
         $payload .= "FILES:{$encoded}\n";
      }

      $Channel = @fopen('php://fd/3', 'wb');
      if (is_resource($Channel)) {
         self::write($Channel, $payload);
         @fflush($Channel);
         fclose($Channel);
      }

      // ! Close open plainfile streams (so tmpfile() artifacts unlink cleanly)
      //   then terminate with SIGKILL so application shutdown callbacks
      //   registered during boot never run against the live serving server.
      self::close();
      if (function_exists('posix_kill') && function_exists('posix_getpid')) {
         posix_kill(posix_getpid(), SIGKILL);
      }
      exit(0);
   }

   /**
    * Verify state/storage writability without mutating any live file on disk.
    * Respects root-launched demoted masters whose `pids/` directory is owned
    * by root while their own per-instance files remain writable.
    */
   public static function verify (State $State, bool $commandChannel = true): null|string
   {
      $pidsDir = dirname($State->pidFile);

      // ? Lock file (adopted on TCP reload, acquired on UDP reload or port move)
      $lockFile = $State->pidLockFile;
      clearstatcache(true, $lockFile);
      if (is_link($lockFile)) {
         return "process state lock file '{$lockFile}' is a symbolic link.";
      }
      if (file_exists($lockFile)) {
         if (is_file($lockFile) === false || is_writable($lockFile) === false) {
            return "process state lock file '{$lockFile}' is not writable.";
         }
      }
      else if (is_dir($pidsDir) === false || is_writable($pidsDir) === false) {
         return "process state directory '{$pidsDir}' is not writable.";
      }

      // ? Command channel (TCP_Server_CLI calls Commands::erase() in start())
      if ($commandChannel) {
         $commandFile = $State->commandFile;
         clearstatcache(true, $commandFile);
         if (is_link($commandFile)) {
            return "process command channel '{$commandFile}' is a symbolic link.";
         }
         if (file_exists($commandFile)) {
            if (is_file($commandFile) === false || is_writable($commandFile) === false) {
               return "process command channel '{$commandFile}' is not writable.";
            }
         }
         else if (is_dir($pidsDir) === false || is_writable($pidsDir) === false) {
            return "process state directory '{$pidsDir}' is not writable.";
         }
      }

      // ? Published PID state JSON (if it already exists, must be updatable
      //   either in place or via atomic rename inside `$pidsDir`).
      $pidFile = $State->pidFile;
      clearstatcache(true, $pidFile);
      if (is_link($pidFile)) {
         return "process state file '{$pidFile}' is a symbolic link.";
      }
      if (file_exists($pidFile)) {
         if (is_file($pidFile) === false || (is_writable($pidFile) === false && is_writable($pidsDir) === false)) {
            return "process state file '{$pidFile}' is not writable.";
         }
      }
      else if (is_dir($pidsDir) === false || is_writable($pidsDir) === false) {
         return "process state directory '{$pidsDir}' is not writable.";
      }

      // :
      return null;
   }

   /**
    * Capture stat + content-hash fingerprints for a list of loaded PHP files
    * (excluding temporary preflight prepend files). When `$since` is provided,
    * sets `$modified` to `true` if any loaded file has `mtime` or `ctime` at
    * or after `$since` (or vanished on disk during the preflight window).
    *
    * @param array<int,string> $files
    *
    * @return array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}>
    */
   public static function capture (array $files, null|int $since = null, bool &$modified = false): array
   {
      $algo = in_array('xxh3', hash_algos(), true) ? 'xxh3' : 'sha256';
      /** @var array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> $captured */
      $captured = [];

      foreach ($files as $file) {
         if ($file === '' || isSet($captured[$file])) {
            continue;
         }
         if (
            basename($file) === 'prepend.php'
            && str_starts_with(basename(dirname($file)), 'bootgly-preflight-')
         ) {
            continue;
         }

         clearstatcache(true, $file);
         $st = @stat($file);
         if (is_array($st) === false) {
            if ($since !== null && str_contains($file, '://') === false) {
               $modified = true;
            }
            continue;
         }
         $mtime = (int) $st['mtime'];
         $ctime = (int) $st['ctime'];
         if ($since !== null && ($mtime >= $since || $ctime >= $since)) {
            $modified = true;
         }
         $hash = @hash_file($algo, $file);
         $captured[$file] = [
            'mtime' => $mtime,
            'size' => (int) $st['size'],
            'ino' => (int) $st['ino'],
            'dev' => (int) $st['dev'],
            'hash' => is_string($hash) ? $hash : ''
         ];
      }

      // :
      return $captured;
   }

   /**
    * Check whether any captured file changed or disappeared on disk since
    * preflight completed.
    *
    * @param array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> $captured
    */
   public static function compare (array $captured): bool
   {
      if ($captured === []) {
         return false;
      }

      $algo = in_array('xxh3', hash_algos(), true) ? 'xxh3' : 'sha256';
      foreach ($captured as $file => $entry) {
         clearstatcache(true, $file);
         $st = @stat($file);
         if (is_array($st) === false) {
            return true;
         }
         if (
            (int) $st['mtime'] !== $entry['mtime']
            || (int) $st['size'] !== $entry['size']
            || (int) $st['ino'] !== $entry['ino']
            || (int) $st['dev'] !== $entry['dev']
         ) {
            return true;
         }
         if ($entry['hash'] !== '') {
            $hash = @hash_file($algo, $file);
            if (is_string($hash) === false || $hash !== $entry['hash']) {
               return true;
            }
         }
      }

      // :
      return false;
   }

   /**
    * Read the monotonic process start time (field 22 `starttime` in clock
    * ticks, immune to wall-clock / `/proc/stat` `btime` jumps) of a live
    * non-zombie local process from Linux `/proc/<pid>/stat`, or `null` when
    * unavailable or dead/zombie.
    */
   public static function tick (int $PID): null|int
   {
      if ($PID < 1) {
         return null;
      }

      $stat = @file_get_contents("/proc/{$PID}/stat", false, null, 0, 4096);
      if (is_string($stat) === false || $stat === '') {
         return null;
      }

      // ! Locate the LAST ')' so comm names containing spaces or ')' parse safely
      $close = strrpos($stat, ')');
      if ($close === false) {
         return null;
      }

      $after = ltrim(substr($stat, $close + 1));
      $fields = explode(' ', $after);
      // ! Field 3 = state ($fields[0]); Field 22 = starttime in clock ticks ($fields[19])
      if (isSet($fields[19]) === false || $fields[0] === 'Z' || $fields[0] === 'X') {
         return null;
      }
      if (ctype_digit($fields[19]) === false) {
         return null;
      }

      // :
      return (int) $fields[19];
   }

   /**
    * Read the Unix start time (seconds since epoch) of a live non-zombie local
    * process from Linux `/proc/<pid>/stat` and `/proc/stat`, or `null` when
    * unavailable or dead/zombie.
    */
   public static function inspect (int $PID): null|float
   {
      $ticks = self::tick($PID);
      if ($ticks === null) {
         return null;
      }

      $bootTime = null;
      $procStat = @file_get_contents('/proc/stat');
      if (is_string($procStat) && preg_match('/^btime\s+(\d+)\s*$/m', $procStat, $matches) === 1) {
         $bootTime = (int) $matches[1];
      }
      if ($bootTime === null) {
         return null;
      }

      // : Linux /proc/<pid>/stat starttime is always in USER_HZ (100 Hz) ticks
      return (float) $bootTime + ($ticks / 100.0);
   }

   /**
    * Determine whether an artifact owned by `$PID` and timestamped at
    * `$artifactTime` still belongs to a live non-reused process.
    *
    * Returns `true` when the artifact should be KEPT (owner alive and not
    * reused), or `false` when it is orphaned (owner dead, zombie, or a newer
    * process reused `$PID` after `$artifactTime` + 2 s safety slack).
    */
   public static function check (int $PID, int $artifactTime): bool
   {
      if ($PID < 1) {
         return false;
      }

      $started = self::inspect($PID);
      if ($started !== null) {
         // ? Artifact strictly older than owner's start time (with 2 s slack
         //   for integer mtime/btime truncation) belongs to a prior incarnation
         return $artifactTime >= ($started - 2.0);
      }

      $status = @file_get_contents("/proc/{$PID}/status", false, null, 0, 4097);
      if (is_string($status)) {
         return preg_match('/^State:\s+Z/m', $status) !== 1;
      }

      // : Fallback outside Linux /proc
      return posix_kill($PID, 0);
   }

   /**
    * Sweep abandoned `bootgly-preflight-*` and `bootgly-vet-*` temporary
    * directories left behind by dead or PID-reused processes.
    *
    * @param array<int,string> $shelves
    */
   public static function sweep (array $shelves): void
   {
      $uid = posix_getuid();
      $specs = [
         [
            'glob' => 'bootgly-preflight-*',
            'pattern' => '/^bootgly-preflight-(\d+)(?:-(\d+))?-[a-f0-9]{16}$/D',
            'files' => ['prepend.php' => true, 'mark' => true]
         ],
         [
            'glob' => 'bootgly-vet-*',
            'pattern' => '/^bootgly-vet-(\d+)(?:-(\d+))?-[a-f0-9]{16}$/D',
            'files' => ['openssl.cnf' => true, 'probe.pem' => true]
         ]
      ];
      foreach ($shelves as $base) {
         foreach ($specs as $spec) {
            foreach (glob("{$base}/{$spec['glob']}") ?: [] as $entryPath) {
               $name = basename($entryPath);
               if (
                  preg_match($spec['pattern'], $name, $matches) !== 1
                  || is_link($entryPath)
                  || is_dir($entryPath) === false
               ) {
                  continue;
               }
               $metadata = @lstat($entryPath);
               if (
                  is_array($metadata) === false
                  || ((int) $metadata['mode'] & 0170000) !== 0040000
                  || (int) $metadata['uid'] !== $uid
                  || ((int) $metadata['mode'] & 0077) !== 0
               ) {
                  continue;
               }
               $PID = (int) $matches[1];
               if (isSet($matches[2])) {
                  $liveTicks = self::tick($PID);
                  if ($liveTicks !== null) {
                     if ($liveTicks === (int) $matches[2]) {
                        continue;
                     }
                  }
                  else {
                     $artifactTime = max((int) $metadata['mtime'], (int) $metadata['ctime']);
                     if (self::check($PID, $artifactTime)) {
                        continue;
                     }
                  }
               }
               else {
                  $artifactTime = max((int) $metadata['mtime'], (int) $metadata['ctime']);
                  if (self::check($PID, $artifactTime)) {
                     continue;
                  }
               }
               $entries = @scandir($entryPath);
               if ($entries === false) {
                  continue;
               }
               $files = [];
               $safe = true;
               foreach ($entries as $entry) {
                  if ($entry === '.' || $entry === '..') {
                     continue;
                  }
                  if (isSet($spec['files'][$entry]) === false) {
                     $safe = false;
                     break;
                  }
                  $file = "{$entryPath}/{$entry}";
                  if (is_link($file)) {
                     $safe = false;
                     break;
                  }
                  $files[] = $file;
               }
               if ($safe === false) {
                  continue;
               }
               @chmod($entryPath, 0700);
               foreach ($files as $file) {
                  @chmod($file, 0600);
                  @unlink($file);
               }
               @rmdir($entryPath);
            }
         }
      }
   }

   /**
    * Replace the current process image via `pcntl_exec()`, closing open FD(s)
    * pointing to `$script` (or its initial launch identity `$origin` across
    * symlink-flip deploys, since PHP CLI opens the entry script without
    * `O_CLOEXEC`) via `/bin/sh` (or `/bin/bash` for FD >= 10) when safe,
    * falling back directly to `pcntl_exec()` otherwise.
    *
    * @param string $binary
    * @param array<int,string> $options
    * @param array<int,mixed> $argv
    * @param array<string,string> $environment
    * @param string $script
    * @param array{dev?:int,ino?:int,real?:string} $origin Initial entry-script identity captured at `start()`.
    */
   public static function replace (
      string $binary,
      array $options,
      array $argv,
      array $environment,
      string $script,
      array $origin = []
   ): void
   {
      $closeFds = [];
      $hasOrigin = isSet($origin['dev'], $origin['ino']) || (isSet($origin['real']) && $origin['real'] !== '');
      if (($script !== '' || $hasOrigin) && is_dir('/proc/self/fd')) {
         $scriptStat = false;
         $scriptReal = false;
         if ($script !== '') {
            clearstatcache(true, $script);
            $scriptStat = @stat($script);
            $scriptReal = @realpath($script);
         }

         /** @var array<int,array{dev:int,ino:int}> $targetInodes */
         $targetInodes = [];
         if (is_array($scriptStat)) {
            $targetInodes[] = ['dev' => (int) $scriptStat['dev'], 'ino' => (int) $scriptStat['ino']];
         }
         if (isSet($origin['dev'], $origin['ino'])) {
            $targetInodes[] = ['dev' => $origin['dev'], 'ino' => $origin['ino']];
         }

         /** @var array<int,string> $targetReals */
         $targetReals = [];
         if (is_string($scriptReal)) {
            $targetReals[] = $scriptReal;
         }
         if (isSet($origin['real']) && $origin['real'] !== '' && in_array($origin['real'], $targetReals, true) === false) {
            $targetReals[] = $origin['real'];
         }

         foreach (@scandir('/proc/self/fd') ?: [] as $entry) {
            if (ctype_digit($entry) === false) {
               continue;
            }
            $fd = (int) $entry;
            if ($fd < 3) {
               continue;
            }
            $fdPath = "/proc/self/fd/{$fd}";
            $matched = false;
            if ($targetInodes !== []) {
               $fdStat = @stat($fdPath);
               if (
                  is_array($fdStat)
                  && ((int) $fdStat['mode'] & 0170000) === 0100000
               ) {
                  foreach ($targetInodes as $targetInode) {
                     if (
                        (int) $fdStat['dev'] === $targetInode['dev']
                        && (int) $fdStat['ino'] === $targetInode['ino']
                     ) {
                        $matched = true;
                        break;
                     }
                  }
               }
            }
            if ($matched === false && $targetReals !== []) {
               $link = @readlink($fdPath);
               if (is_string($link)) {
                  foreach ($targetReals as $targetReal) {
                     if ($link === $targetReal || $link === "{$targetReal} (deleted)") {
                        $matched = true;
                        break;
                     }
                  }
               }
            }
            if ($matched) {
               $closeFds[] = $fd;
            }
         }
         sort($closeFds);
      }

      if (
         $closeFds !== []
         && $binary !== ''
         && str_contains($binary, '/')
         && str_starts_with($binary, '-') === false
         && posix_getuid() === posix_geteuid()
      ) {
         $unsafeEnvKeys = [
            'ENV' => true,
            'BASH_ENV' => true,
            'SHELLOPTS' => true,
            'BASHOPTS' => true,
            'PS4' => true,
            'CDPATH' => true,
            'GLOBIGNORE' => true,
            'PROMPT_COMMAND' => true,
            'IFS' => true
         ];
         $envSafe = true;
         foreach ($environment as $key => $_) {
            if (
               isSet($unsafeEnvKeys[$key])
               || str_starts_with($key, 'BASH_')
               || preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $key) !== 1
            ) {
               $envSafe = false;
               break;
            }
         }

         if ($envSafe) {
            $shell = null;
            $shellFds = $closeFds;
            $needsHighFd = max($closeFds) >= 10;

            if ($needsHighFd) {
               if (is_file('/bin/bash') && is_executable('/bin/bash')) {
                  $shell = '/bin/bash';
               }
               else if (is_file('/bin/sh') && is_executable('/bin/sh')) {
                  $shellFds = array_values(
                     array_filter($closeFds, static fn (int $fd): bool => $fd <= 9)
                  );
                  if ($shellFds !== []) {
                     $shell = '/bin/sh';
                  }
               }
            }
            else if (is_file('/bin/sh') && is_executable('/bin/sh')) {
               $shell = '/bin/sh';
            }
            else if (is_file('/bin/bash') && is_executable('/bin/bash')) {
               $shell = '/bin/bash';
            }

            if ($shell !== null) {
               $closes = '';
               foreach ($shellFds as $fd) {
                  $closes .= " {$fd}>&-";
               }
               // ! GNU bash supports `--` before `"$@"` whereas dash rejects `--`
               //   after `exec`; `$binary` already requires `/` and non-`-` prefix.
               $shellCmd = $shell === '/bin/bash'
                  ? "exec{$closes} -- \"\$@\""
                  : "exec{$closes} \"\$@\"";
               pcntl_exec(
                  $shell,
                  ['-c', $shellCmd, '_', $binary, ...$options, ...$argv],
                  $environment
               );
            }
         }
      }

      // @ Fallback (or direct exec when no script FD needs closing)
      pcntl_exec($binary, [...$options, ...$argv], $environment);
   }

   /**
    * Preflight-probe the fresh PHP image on disk in an isolated child process
    * up to `start()` entry before tearing down any worker or auxiliary
    * process.
    *
    * @param string $binary
    * @param array<int,string> $options
    * @param array<int,mixed> $argv
    * @param string $directory
    * @param int $timeout Seconds (clamped to >= 1).
    * @param string $timeoutProperty Option cited in the timeout message.
    * @param array<int,string> $shelves Candidate temporary directories.
    * @param array<int,string> $stripEnv Environment variables cleared in the preflight child.
    * @param Closure(): void $Cleanup Closes inherited master descriptors in the middleman child.
    * @param Closure(): bool $Stopping Returns true when a stop signal interrupted preflight.
    * @param null|Closure(): void $Pulse Optional periodic tick run during the parent wait loop.
    * @param Closure(string): void $Log Logs error diagnostics on failure/abort.
    *
    * @return null|array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> Loaded-file snapshot on success, or `null` on failure/abort.
    */
   public static function prove (
      string $binary,
      array $options,
      array $argv,
      string $directory,
      int $timeout,
      string $timeoutProperty,
      array $shelves,
      array $stripEnv,
      Closure $Cleanup,
      Closure $Stopping,
      null|Closure $Pulse,
      Closure $Log
   ): null|array
   {
      $args = [];
      /** @var mixed $argument */
      foreach ($argv as $argument) {
         if (is_string($argument)) {
            $args[] = $argument;
         }
      }
      if ($args === []) {
         $Log('@\;Reload aborted: launch command arguments are empty.@\;');
         return null;
      }

      if ($binary === '' || is_file($binary) === false) {
         $Log('@\;Reload aborted: PHP binary for preflight check could not be resolved.@\;');
         return null;
      }

      $timeoutSeconds = min(86400, max(1, $timeout));
      $cwd = $directory !== '' && is_dir($directory) ? $directory : null;
      $masterPID = posix_getpid();
      $masterTick = self::tick($masterPID);
      $preflightPrefix = $masterTick !== null
         ? "bootgly-preflight-{$masterPID}-{$masterTick}"
         : "bootgly-preflight-{$masterPID}";
      $hasWaitId = function_exists('pcntl_waitid') && defined('P_PID') && defined('WEXITED') && defined('WNOWAIT');

      // @@ Run preflight; if any loaded file changed during the preflight
      //    window (`mtime`/`ctime >= $proveStart`), automatically re-prove
      //    at most ONCE (`$attempt === 0`) before returning so mid-preflight
      //    edits cannot crash re-exec while cache-writing apps never loop.
      $attempt = 0;
      while (true) {
         $proveStart = time();

         try {
            $token = bin2hex(random_bytes(32));
         }
         catch (Throwable) {
            $Log('@\;Reload aborted: could not generate preflight token.@\;');
            return null;
         }

         // @ Create one private 0700 directory for this preflight's bootstrap
         //   script and `Descendants` mark file. The bootstrap registers the
         //   FIRST shutdown handler so on fatal/uncaught errors it writes the
         //   concise error to dedicated FD 4 (without firing Throwables::$reporters),
         //   or writes a token-bound SHUTDOWN sentinel on clean exits, flushes
         //   output, closes open plainfile streams (unlinking tmpfile() files),
         //   and terminates with SIGKILL BEFORE any application shutdown
         //   callback can run against the live server. Forked boot-time helper
         //   children mark `detached = true` and return immediately so they
         //   exit normally with their true exit code.
         $exportedToken = var_export($token, true);
         $prependBase = "<?php\n\$__bootglyPreflightToken = {$exportedToken};\n" . <<<'PHP'
$__bootglyPreflightPid = function_exists('posix_getpid') ? posix_getpid() : getmypid();
register_shutdown_function(static function () use ($__bootglyPreflightPid, $__bootglyPreflightToken): void {
   if (defined('BOOTGLY_PROJECT')) {
      $Project = BOOTGLY_PROJECT;
      $Project->detached = true;
   }
   $currentPid = function_exists('posix_getpid') ? posix_getpid() : getmypid();
   if ($currentPid !== $__bootglyPreflightPid) {
      return;
   }
   $lines = [];
   $err = error_get_last();
   $fatal = E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;
   if (is_array($err) && is_int($err['type'] ?? null) && (($err['type'] & $fatal) !== 0)) {
      $msg = is_string($err['message'] ?? null) ? $err['message'] : '';
      $file = is_string($err['file'] ?? null) ? $err['file'] : '';
      $line = is_int($err['line'] ?? null) ? $err['line'] : 0;
      $lines[] = "Fatal error: {$msg} in {$file}:{$line}";
   }
   if (class_exists('Bootgly\\ABI\\Debugging\\Data\\Throwables\\Exceptions', false)) {
      try {
         $Ref = new ReflectionProperty('Bootgly\\ABI\\Debugging\\Data\\Throwables\\Exceptions', 'exceptions');
         $exceptions = $Ref->getValue();
         if (is_array($exceptions)) {
            foreach ($exceptions as $Throwable) {
               if ($Throwable instanceof Throwable) {
                  $class = $Throwable::class;
                  $lines[] = "{$class}: {$Throwable->getMessage()} in {$Throwable->getFile()}:{$Throwable->getLine()}";
               }
            }
         }
      }
      catch (Throwable) {
      }
   }
   $Err = @fopen('php://fd/4', 'wb');
   if (is_resource($Err)) {
      if ($lines !== []) {
         @fwrite($Err, "EXIT:255\n" . implode("\n", $lines) . "\n");
      }
      else {
         @fwrite($Err, "SHUTDOWN:{$__bootglyPreflightToken}\n");
      }
      @fflush($Err);
      fclose($Err);
   }
   while (ob_get_level() > 0) {
      @ob_end_flush();
   }
   @fflush(STDOUT);
   @fflush(STDERR);
   if (function_exists('get_resources')) {
      try {
         foreach (get_resources('stream') as $Stream) {
            if (
               is_resource($Stream) === false
               || (defined('STDIN') && $Stream === STDIN)
               || (defined('STDOUT') && $Stream === STDOUT)
               || (defined('STDERR') && $Stream === STDERR)
            ) {
               continue;
            }
            $meta = @stream_get_meta_data($Stream);
            $wrapper = is_string($meta['wrapper_type'] ?? null) ? $meta['wrapper_type'] : '';
            $type = is_string($meta['stream_type'] ?? null) ? $meta['stream_type'] : '';
            $URI = is_string($meta['uri'] ?? null) ? $meta['uri'] : '';
            if (
               $type !== 'TEMP'
               && ($wrapper !== 'plainfile' || str_starts_with($URI, 'php://'))
            ) {
               continue;
            }
            @fclose($Stream);
         }
      }
      catch (Throwable) {
      }
   }
   if (function_exists('posix_kill') && function_exists('posix_getpid')) {
      posix_kill(posix_getpid(), SIGKILL);
   }
});

PHP;

         $preflightDir = null;
         $Descendants = null;
         foreach ($shelves as $shelf) {
            $candidateDir = "{$shelf}/{$preflightPrefix}-" . bin2hex(random_bytes(8));
            $previousMask = umask(0077);
            $created = @mkdir($candidateDir, 0700);
            umask($previousMask);
            if ($created === false) {
               continue;
            }
            $candidatePrepend = "{$candidateDir}/prepend.php";
            $previousMask = umask(0177);
            try {
               $Handle = @fopen($candidatePrepend, 'x+b');
            }
            finally {
               umask($previousMask);
            }
            if (is_resource($Handle) === false) {
               @rmdir($candidateDir);
               continue;
            }
            @chmod($candidatePrepend, 0600);
            $written = @fwrite($Handle, $prependBase);
            $flushed = @fflush($Handle);
            fclose($Handle);
            if ($written !== strlen($prependBase) || $flushed === false) {
               @unlink($candidatePrepend);
               @rmdir($candidateDir);
               continue;
            }

            $preflightDir = $candidateDir;
            $previousMask = umask(0177);
            try {
               $Descendants = new Descendants("{$preflightDir}/mark");
               if ($Descendants->open() === false) {
                  $Descendants = null;
                  @unlink("{$preflightDir}/mark");
               }
            }
            catch (Throwable) {
               $Descendants = null;
               @unlink("{$preflightDir}/mark");
            }
            finally {
               umask($previousMask);
            }
            break;
         }

         // ? Fail closed when no writable shelf can host the shutdown-isolation
         //   bootstrap: running application code without `auto_prepend_file`
         //   would let app `register_shutdown_function()` mutate live server state.
         if ($preflightDir === null) {
            $tried = [];
            foreach ($shelves as $shelf) {
               $tried[] = Reporter::defuse($shelf);
            }
            $list = $tried !== [] ? implode(', ', $tried) : '(none)';
            $Log("@\\;Reload aborted: could not create preflight isolation directory (tried: {$list}).@\\;");
            return null;
         }

         $RemovePreflightDir = static function () use (&$preflightDir): void {
            if ($preflightDir === null) {
               return;
            }
            @unlink("{$preflightDir}/prepend.php");
            @unlink("{$preflightDir}/mark");
            @rmdir($preflightDir);
            $preflightDir = null;
         };

         // ! Prefer SOCK_CLOEXEC where available; forked workers also call
         //   `Preflight::detach()` so respawned workers never retain `$Pair[0]`.
         $Pair = self::pair();
         if ($Pair === false) {
            $Descendants?->close();
            $RemovePreflightDir();
            $Log('@\;Reload aborted: could not create preflight check channel.@\;');
            return null;
         }

         $masterPgid = function_exists('posix_getpgid') ? @posix_getpgid(0) : false;
         $middlePID = @pcntl_fork();
         if ($middlePID < 0) {
            fclose($Pair[0]);
            fclose($Pair[1]);
            $Descendants?->close();
            $RemovePreflightDir();
            $Log('@\;Reload aborted: could not fork preflight check process.@\;');
            return null;
         }

         if ($middlePID === 0) {
            try {
               (static function () use (
                  $Pair,
                  $Cleanup,
                  $timeoutSeconds,
                  $stripEnv,
                  $token,
                  $proveStart,
                  $preflightDir,
                  $binary,
                  $options,
                  $cwd,
                  $masterPID,
                  $args,
                  $Descendants
               ): void {
                  fclose($Pair[0]);
                  if (defined('BOOTGLY_PROJECT')) {
                     $Project = BOOTGLY_PROJECT;
                     $Project->detached = true;
                  }
                  if (function_exists('posix_setsid')) {
                     @posix_setsid();
                  }
                  else if (function_exists('posix_setpgid')) {
                     @posix_setpgid(0, 0);
                  }

                  $Cleanup();

                  foreach ([
                     SIGALRM, SIGUSR1, SIGURG, SIGHUP, SIGINT, SIGQUIT, SIGTERM,
                     SIGTSTP, SIGCONT, SIGUSR2, SIGCHLD, SIGIOT, SIGIO
                  ] as $signal) {
                     pcntl_signal($signal, SIG_DFL);
                  }
                  pcntl_sigprocmask(SIG_SETMASK, []);

                  $middleDeadline = hrtime(true) + (($timeoutSeconds + 1) * 1_000_000_000);
                  $sanitized = [];
                  if (is_dir('/proc/self/fd')) {
                     foreach (@scandir('/proc/self/fd') ?: [] as $entry) {
                        if (ctype_digit($entry)) {
                           $fd = (int) $entry;
                           if ($fd >= 5) {
                              $sanitized[$fd] = ['file', '/dev/null', 'r'];
                           }
                        }
                     }
                  }

                  // ! Adjust the middleman's own OS environment and pass `null` to
                  //   `proc_open()` so defined-but-empty env vars are preserved verbatim.
                  foreach ($stripEnv as $name) {
                     putenv($name);
                  }
                  $preflightEnv = self::TOKEN;
                  putenv("{$preflightEnv}={$token}");
                  $preflightStartEnv = self::START;
                  putenv("{$preflightStartEnv}={$proveStart}");

                  // @ Resolve the fresh `auto_prepend_file` from the current `php.ini` /
                  //   scan-dir / `$options`, framed with `\x00` + `$token`.
                  $prependFile = "{$preflightDir}/prepend.php";
                  $priorPrepend = '';
                  $probePipes = [];
                  $probeDescriptors = [
                     0 => ['file', '/dev/null', 'r'],
                     1 => ['pipe', 'w'],
                     2 => ['file', '/dev/null', 'w'],
                     3 => ['file', '/dev/null', 'r'],
                     4 => ['file', '/dev/null', 'w']
                  ] + $sanitized;
                  $probeCode = "echo \"\\x00\", '{$token}:', (string) ini_get('auto_prepend_file'), \"\\x00\";";
                  $ProbeProc = @proc_open(
                     [$binary, ...$options, '-r', $probeCode],
                     $probeDescriptors,
                     $probePipes,
                     $cwd,
                     null
                  );
                  if (is_resource($ProbeProc)) {
                     if (isSet($probePipes[1]) && is_resource($probePipes[1])) {
                        stream_set_blocking($probePipes[1], false);
                     }
                     $probeOut = '';
                     $probeCap = 65536;
                     $DrainProbe = static function (string &$buf) use (&$probePipes, $probeCap): void {
                        if (isSet($probePipes[1]) === false || is_resource($probePipes[1]) === false) {
                           return;
                        }
                        for ($reads = 0; $reads < 8; $reads++) {
                           $chunk = @fread($probePipes[1], 8192);
                           if (is_string($chunk) === false || $chunk === '') {
                              break;
                           }
                           $buf .= $chunk;
                           if (strlen($buf) > $probeCap) {
                              $buf = substr($buf, -$probeCap);
                           }
                        }
                     };
                     while (true) {
                        if (posix_getppid() !== $masterPID || hrtime(true) >= $middleDeadline) {
                           @posix_kill(0, SIGKILL);
                           return;
                        }
                        $DrainProbe($probeOut);
                        if (proc_get_status($ProbeProc)['running'] === false) {
                           break;
                        }
                        usleep(5_000);
                     }
                     $DrainProbe($probeOut);
                     if (isSet($probePipes[1]) && is_resource($probePipes[1])) {
                        fclose($probePipes[1]);
                     }
                     if (proc_close($ProbeProc) === 0) {
                        $marker = "\x00{$token}:";
                        $start = strrpos($probeOut, $marker);
                        if ($start !== false) {
                           $valueStart = $start + strlen($marker);
                           $end = strpos($probeOut, "\x00", $valueStart);
                           if ($end !== false) {
                              $priorPrepend = substr($probeOut, $valueStart, $end - $valueStart);
                           }
                        }
                     }
                  }

                  if ($priorPrepend !== '') {
                     $exportedPrepend = var_export($priorPrepend, true);
                     $chainLine = "require {$exportedPrepend};\n";
                     $chained = false;
                     $Handle = @fopen($prependFile, 'ab');
                     if (is_resource($Handle)) {
                        $written = @fwrite($Handle, $chainLine);
                        $flushed = @fflush($Handle);
                        fclose($Handle);
                        $chained = $written === strlen($chainLine) && $flushed !== false;
                     }
                     if ($chained === false) {
                        self::write($Pair[1], (string) json_encode([
                           'spawned' => true,
                           'exit' => 1,
                           'signaled' => false,
                           'termsig' => 0,
                           'shutdown' => false,
                           'ok' => false,
                           'changed' => false,
                           'files' => '',
                           'errFd' => base64_encode('could not write preflight auto_prepend_file bootstrap'),
                           'err' => '',
                           'out' => ''
                        ]));
                        @fflush($Pair[1]);
                        fclose($Pair[1]);
                        return;
                     }
                  }

                  $command = [$binary, ...$options, '-d', "auto_prepend_file={$prependFile}", ...$args];

                  $descriptors = [
                     0 => ['file', '/dev/null', 'r'],
                     1 => ['pipe', 'w'],
                     2 => ['pipe', 'w'],
                     3 => ['pipe', 'w'],
                     4 => ['pipe', 'w']
                  ] + $sanitized;
                  if ($Descendants !== null && $Descendants->Stream !== null) {
                     $descriptors[7] = $Descendants->Stream;
                  }

                  $Pipes = [];
                  $Proc = @proc_open($command, $descriptors, $Pipes, $cwd, null);
                  $Descendants?->close();
                  if (is_resource($Proc) === false) {
                     self::write($Pair[1], (string) json_encode(['spawned' => false]));
                     @fflush($Pair[1]);
                     fclose($Pair[1]);
                     return;
                  }

                  foreach ([1, 2, 3, 4] as $fd) {
                     if (isSet($Pipes[$fd]) && is_resource($Pipes[$fd])) {
                        stream_set_blocking($Pipes[$fd], false);
                     }
                  }

                  /** @var array{1:string,2:string,3:string,4:string} $heads */
                  $heads = [1 => '', 2 => '', 3 => '', 4 => ''];
                  /** @var array{1:string,2:string} $tails */
                  $tails = [1 => '', 2 => ''];
                  $halfCap = 16384;
                  $okCap = 655360;
                  $childExit = -1;
                  $childSignaled = false;
                  $childTermSig = 0;

                  $Drain = static function (array &$h, array &$t) use (&$Pipes, $halfCap, $okCap): void {
                     foreach ([1, 2, 3, 4] as $fd) {
                        if (isSet($Pipes[$fd]) && is_resource($Pipes[$fd])) {
                           $limit = $fd === 3 ? $okCap : $halfCap;
                           for ($reads = 0; $reads < 8; $reads++) {
                              $chunk = @fread($Pipes[$fd], 8192);
                              if (is_string($chunk) === false || $chunk === '') {
                                 break;
                              }
                              $room = $limit - strlen($h[$fd]);
                              if ($room > 0) {
                                 $h[$fd] .= substr($chunk, 0, $room);
                                 $overflow = substr($chunk, $room);
                              }
                              else {
                                 $overflow = $chunk;
                              }
                              if ($overflow !== '' && ($fd === 1 || $fd === 2)) {
                                 $combined = $t[$fd] . $overflow;
                                 $t[$fd] = strlen($combined) > $halfCap
                                    ? substr($combined, -$halfCap)
                                    : $combined;
                              }
                           }
                        }
                     }
                  };

                  while (true) {
                     if (posix_getppid() !== $masterPID || hrtime(true) >= $middleDeadline) {
                        @posix_kill(0, SIGKILL);
                        return;
                     }
                     $Drain($heads, $tails);
                     $status = proc_get_status($Proc);
                     if ($status['running'] === false) {
                        $childExit = $status['exitcode'];
                        $childSignaled = $status['signaled'];
                        $childTermSig = $status['termsig'];
                        break;
                     }
                     usleep(10_000);
                  }
                  // @ Drain any trailing bytes left in pipe buffers after child exit
                  for ($pass = 0; $pass < 32; $pass++) {
                     $before = strlen($heads[1]) + strlen($heads[2]) + strlen($heads[3]) + strlen($heads[4])
                        + strlen($tails[1]) + strlen($tails[2]);
                     $Drain($heads, $tails);
                     $after = strlen($heads[1]) + strlen($heads[2]) + strlen($heads[3]) + strlen($heads[4])
                        + strlen($tails[1]) + strlen($tails[2]);
                     if ($after === $before) {
                        break;
                     }
                  }
                  foreach ([1, 2, 3, 4] as $fd) {
                     if (isSet($Pipes[$fd]) && is_resource($Pipes[$fd])) {
                        fclose($Pipes[$fd]);
                     }
                  }
                  $closed = proc_close($Proc);
                  if ($childSignaled === false && $childExit === -1) {
                     $childExit = $closed;
                  }

                  $okLines = explode("\n", str_replace("\r\n", "\n", trim($heads[3])));
                  $markerOk = $okLines[0] === "OK:{$token}";
                  $exitOk = ($childSignaled === false && $childExit === 0)
                     || ($childSignaled && $childTermSig === SIGKILL);
                  $ok = $markerOk && $exitOk;

                  $filesJson = '';
                  $changed = false;
                  if ($ok) {
                     foreach ($okLines as $line) {
                        if (str_starts_with($line, 'FILES:')) {
                           $filesJson = substr($line, 6);
                        }
                        else if ($line === 'CHANGED:1') {
                           $changed = true;
                        }
                     }
                  }

                  $rawErrFd = '';
                  $reportedExit = null;
                  $cleanShutdown = false;
                  $rawErr = '';
                  $rawOut = '';
                  if ($ok === false) {
                     $errFdRaw = trim($heads[4]);
                     $shutdownSentinel = "SHUTDOWN:{$token}";
                     if ($errFdRaw !== '') {
                        $errFdLines = explode("\n", str_replace("\r\n", "\n", $errFdRaw));
                        $keptLines = [];
                        foreach ($errFdLines as $idx => $line) {
                           if ($line === $shutdownSentinel) {
                              $cleanShutdown = true;
                              continue;
                           }
                           if ($idx === 0 && preg_match('/^EXIT:(\d+)$/D', $line, $m) === 1) {
                              $reportedExit = (int) $m[1];
                              continue;
                           }
                           $keptLines[] = $line;
                        }
                        $rawErrFd = trim(implode("\n", $keptLines));
                     }
                     $rawErr = $tails[2] !== ''
                        ? "{$heads[2]}\n...\n{$tails[2]}"
                        : $heads[2];
                     $rawOut = $tails[1] !== ''
                        ? "{$heads[1]}\n...\n{$tails[1]}"
                        : $heads[1];
                  }

                  $report = json_encode([
                     'spawned' => true,
                     'exit' => $reportedExit ?? $childExit,
                     'signaled' => $reportedExit === null && $childSignaled,
                     'termsig' => $reportedExit === null ? $childTermSig : 0,
                     'shutdown' => $cleanShutdown,
                     'ok' => $ok,
                     'changed' => $changed,
                     'files' => $filesJson,
                     'errFd' => $rawErrFd !== '' ? base64_encode($rawErrFd) : '',
                     'err' => $rawErr !== '' ? base64_encode($rawErr) : '',
                     'out' => $rawOut !== '' ? base64_encode($rawOut) : ''
                  ]);
                  if (is_string($report)) {
                     self::write($Pair[1], $report);
                     @fflush($Pair[1]);
                  }
                  fclose($Pair[1]);
               })();
            }
            catch (Throwable) {
            }
            finally {
               if (function_exists('posix_kill') && function_exists('posix_getpid')) {
                  posix_kill(posix_getpid(), SIGKILL);
               }
            }
            exit(1);
         }

         fclose($Pair[1]);
         $Descendants?->close();
         stream_set_blocking($Pair[0], false);
         self::$Channel = $Pair[0];

         $raw = '';
         $rawCap = 1048576;
         $timedOut = false;
         $abortedByStop = false;

         try {
            $deadline = hrtime(true) + ($timeoutSeconds * 1_000_000_000);
            while (true) {
               pcntl_signal_dispatch();
               if ($Stopping()) {
                  $abortedByStop = true;
                  break;
               }
               if ($Pulse !== null) {
                  $Pulse();
               }

               for ($reads = 0; $reads < 8; $reads++) {
                  $chunk = @fread($Pair[0], 8192);
                  if (is_string($chunk) === false || $chunk === '') {
                     break;
                  }
                  $room = $rawCap - strlen($raw);
                  if ($room > 0) {
                     $raw .= substr($chunk, 0, $room);
                  }
               }

               if (feof($Pair[0])) {
                  break;
               }
               if ($hasWaitId) {
                  $waitInfo = [];
                  if (@pcntl_waitid(P_PID, $middlePID, $waitInfo, WEXITED | WNOHANG | WNOWAIT) && ! empty($waitInfo['pid'])) {
                     break;
                  }
               }
               if (hrtime(true) >= $deadline) {
                  $timedOut = true;
                  break;
               }

               usleep(10_000);
            }

            while (strlen($raw) < $rawCap && feof($Pair[0]) === false) {
               $chunk = @fread($Pair[0], 8192);
               if (is_string($chunk) === false || $chunk === '') {
                  break;
               }
               $room = $rawCap - strlen($raw);
               $raw .= substr($chunk, 0, $room);
            }
         }
         finally {
            self::$Channel = null;
            fclose($Pair[0]);
            if ($masterPgid === false || $middlePID !== $masterPgid) {
               @posix_kill(-$middlePID, SIGKILL);
            }
            @posix_kill($middlePID, SIGKILL);
            $Descendants?->kill(0.5);
            $hasErrno = function_exists('pcntl_get_last_error') && defined('PCNTL_EINTR');
            do {
               $reaped = pcntl_waitpid($middlePID, $status);
            } while ($reaped === -1 && $hasErrno && pcntl_get_last_error() === PCNTL_EINTR);
            $RemovePreflightDir();
         }

         if ($abortedByStop) {
            return null;
         }

         if ($timedOut) {
            $Log(
               "@\\;Reload aborted: preflight check of the new version timed out after {$timeoutSeconds}s (increase {$timeoutProperty} if startup needs longer; the running server's value applies, so stop and start once after changing it).@\\;"
            );
            return null;
         }

         $decoded = $raw !== '' ? json_decode($raw, true) : null;
         if (is_array($decoded) === false || ($decoded['spawned'] ?? false) !== true) {
            $Log('@\;Reload aborted: could not spawn preflight check process.@\;');
            return null;
         }

         if (($decoded['ok'] ?? false) === true) {
            if ($attempt === 0 && ($decoded['changed'] ?? false) === true) {
               pcntl_signal_dispatch();
               if ($Stopping()) {
                  return null;
               }
               $attempt = 1;
               continue;
            }

            /** @var array<string,array{mtime:int,size:int,ino:int,dev:int,hash:string}> $files */
            $files = [];
            $filesJson = is_string($decoded['files'] ?? null) ? $decoded['files'] : '';
            if ($filesJson !== '') {
               $parsed = json_decode($filesJson, true);
               if (is_array($parsed)) {
                  foreach ($parsed as $path => $entry) {
                     if (
                        is_string($path)
                        && is_array($entry)
                        && is_int($entry['mtime'] ?? null)
                        && is_int($entry['size'] ?? null)
                        && is_int($entry['ino'] ?? null)
                        && is_int($entry['dev'] ?? null)
                        && is_string($entry['hash'] ?? null)
                     ) {
                        $files[$path] = [
                           'mtime' => $entry['mtime'],
                           'size' => $entry['size'],
                           'ino' => $entry['ino'],
                           'dev' => $entry['dev'],
                           'hash' => $entry['hash']
                        ];
                     }
                  }
               }
            }

            return $files;
         }

         $exitCode = is_int($decoded['exit'] ?? null) ? $decoded['exit'] : -1;
         $signaled = ($decoded['signaled'] ?? false) === true;
         $termSig = is_int($decoded['termsig'] ?? null) ? $decoded['termsig'] : 0;
         $cleanShutdown = ($decoded['shutdown'] ?? false) === true;

         $Normalize = static function (string $encoded): string {
            if ($encoded === '') {
               return '';
            }
            $rawText = base64_decode($encoded, true);
            if (is_string($rawText) === false) {
               return '';
            }
            $plain = (string) preg_replace('/\e\[[0-9;?]*[ -\/]*[@-~]/', '', $rawText);
            $collapsed = (string) preg_replace('/\s*\|\s*(?:\|\s*)+/', ' | ', str_replace(["\r\n", "\r", "\n"], ' | ', $plain));
            return trim((string) preg_replace('/[ \t]{2,}/', ' ', $collapsed), " \t|");
         };
         $Trim = static function (string $text, int $budget, int $headPercent): string {
            if (strlen($text) <= $budget) {
               return $text;
            }
            $headLen = (int) (($budget - 5) * $headPercent / 100);
            $tailLen = ($budget - 5) - $headLen;
            $head = substr($text, 0, $headLen);
            $tail = substr($text, -$tailLen);
            return "{$head} ... {$tail}";
         };

         $errFdText = $Normalize(is_string($decoded['errFd'] ?? null) ? $decoded['errFd'] : '');
         $errText = $Normalize(is_string($decoded['err'] ?? null) ? $decoded['err'] : '');
         $outText = $Normalize(is_string($decoded['out'] ?? null) ? $decoded['out'] : '');

         // ! Dedicated error channel (FD 4) always takes priority over stdout/stderr
         //   so verbose startup output never buries syntax/fatal errors.
         if ($errFdText !== '') {
            $summary = $Trim($errFdText, 950, 75);
         }
         else if ($errText !== '' && $outText !== '') {
            $errSummary = $Trim($errText, 480, 25);
            $outSummary = $Trim($outText, 480, 75);
            $summary = "{$errSummary} | {$outSummary}";
         }
         else if ($errText !== '') {
            $summary = $Trim($errText, 1000, 35);
         }
         else if ($outText !== '') {
            $summary = $Trim($outText, 1000, 65);
         }
         else {
            $summary = '';
         }

         if ($summary !== '') {
            $detail = Reporter::defuse($summary);
            if ($exitCode >= 0) {
               $Log("@\\;Reload aborted: new version failed preflight check (exit {$exitCode}): {$detail}@\\;");
            }
            else if ($signaled && $termSig > 0 && $termSig !== SIGKILL) {
               $Log("@\\;Reload aborted: new version failed preflight check (signal {$termSig}): {$detail}@\\;");
            }
            else if ($signaled && $termSig === SIGKILL && $cleanShutdown === false) {
               $Log("@\\;Reload aborted: new version failed preflight check: {$detail} (signal 9)@\\;");
            }
            else if ($cleanShutdown) {
               $Log("@\\;Reload aborted: new version failed preflight check: {$detail} (exited before reaching Server::start())@\\;");
            }
            else {
               $Log("@\\;Reload aborted: new version failed preflight check: {$detail}@\\;");
            }
         }
         else if ($exitCode === 0 || $cleanShutdown) {
            $Log('@\;Reload aborted: new version exited before reaching Server::start() during preflight check.@\;');
         }
         else if ($signaled && $termSig > 0) {
            $Log("@\\;Reload aborted: new version failed preflight check (signal {$termSig}).@\\;");
         }
         else {
            $Log("@\\;Reload aborted: new version failed preflight check (exit {$exitCode}).@\\;");
         }

         return null;
      }
   }

   /**
    * Create a connected UNIX stream socket pair with `SOCK_CLOEXEC` when
    * ext-sockets provides it, falling back to `stream_socket_pair()`.
    *
    * @return array<int,resource>|false
    */
   private static function pair (): array|false
   {
      if (defined('SOCK_CLOEXEC') && function_exists('socket_create_pair')) {
         $Sockets = [];
         if (@socket_create_pair(AF_UNIX, SOCK_STREAM | constant('SOCK_CLOEXEC'), 0, $Sockets) === false) {
            return false;
         }
         $Parent = socket_export_stream($Sockets[0]);
         $Child = socket_export_stream($Sockets[1]);
         if ($Parent === false || $Child === false) {
            is_resource($Parent) && fclose($Parent);
            is_resource($Child) && fclose($Child);
            return false;
         }

         return [$Parent, $Child];
      }

      return @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
   }

   /**
    * Close open local `plainfile` and `TEMP` (`php://temp`) stream resources
    * (excluding standard streams and other `php://` streams) before
    * self-`SIGKILL` so `tmpfile()` and spilled `php://temp` temporary files
    * created during boot are unlinked cleanly instead of leaking.
    */
   private static function close (): void
   {
      if (function_exists('get_resources') === false) {
         return;
      }

      try {
         foreach (get_resources('stream') as $Stream) {
            if (
               is_resource($Stream) === false
               || (defined('STDIN') && $Stream === STDIN)
               || (defined('STDOUT') && $Stream === STDOUT)
               || (defined('STDERR') && $Stream === STDERR)
            ) {
               continue;
            }
            $meta = @stream_get_meta_data($Stream);
            // @phpstan-ignore nullCoalesce.offset (Socket/pipe/data: streams omit wrapper_type at runtime despite PHPStan's stub)
            $wrapper = $meta['wrapper_type'] ?? '';
            // @phpstan-ignore nullCoalesce.offset (Defensive against stream types omitting stream_type at runtime)
            $type = $meta['stream_type'] ?? '';
            $URI = is_string($meta['uri'] ?? null) ? $meta['uri'] : '';
            if (
               $type !== 'TEMP'
               && ($wrapper !== 'plainfile' || str_starts_with($URI, 'php://'))
            ) {
               continue;
            }
            @fclose($Stream);
         }
      }
      catch (Throwable) {
      }
   }

   /**
    * Write all bytes of `$payload` to a stream resource, handling short writes.
    *
    * @param resource $Stream
    */
   private static function write ($Stream, string $payload): void
   {
      $length = strlen($payload);
      $offset = 0;
      while ($offset < $length) {
         $written = @fwrite($Stream, substr($payload, $offset));
         if (is_int($written) === false || $written <= 0) {
            break;
         }
         $offset += $written;
      }
   }
}
