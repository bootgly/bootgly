<?php

use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Process\State: root delegates one instance without granting its runtime UID the shared directory',
   skip: posix_geteuid() !== 0 || function_exists('pcntl_fork') === false,
   test: function () {
      $sandbox = sys_get_temp_dir() . '/bootgly-state-root-' . getmypid() . '-' . bin2hex(random_bytes(4));
      $directory = $sandbox . '/pids';
      mkdir($directory, 0755, true);
      chmod($sandbox, 0755);
      chmod($directory, 0755);

      $child = <<<'PHP'
      $sandbox = rtrim($argv[1], '/');
      $root = rtrim($argv[2], '/') . '/';
      $directory = $sandbox . '/pids';
      define('BOOTGLY_STORAGE_DIR', $sandbox . '/');
      require $root . 'Bootgly/ABI/Context.php';
      require $root . 'Bootgly/ACI/Process/State.php';

      use Bootgly\ACI\Process\State;

      $State = new State('StateRootHandoffTest', (string) getmypid());
      $State->pidFile = $directory . '/service.json';
      $State->pidLockFile = $directory . '/service.lock';
      $State->commandFile = $directory . '/service.command';

      $administrator = lstat($sandbox);
      // ? Linux reserves 65534 for the unprivileged overflow/nobody identity;
      //   select a distinct numeric identity even if storage itself uses it.
      $UID = ($administrator['uid'] ?? null) === 65534 ? 65533 : 65534;
      $GID = ($administrator['gid'] ?? null) === 65534 ? 65533 : 65534;

      $out = [];
      try {
         $State->lock(LOCK_EX);
         $State->lock(LOCK_UN);
         file_put_contents($State->commandFile, "stale-command\n");
         $State->save(['master' => getmypid()]);

         // ! Model the vulnerable ownership/mode left by the previous release.
         chown($directory, $UID);
         chgrp($directory, $GID);
         chmod($directory, 0777);
         $directoryBefore = lstat($directory);
         $handedOff = $State->own($UID, $GID);
         $directoryAfter = lstat($directory);
         $pid = lstat($State->pidFile);
         $lock = lstat($State->pidLockFile);
         $command = lstat($State->commandFile);

         $out['reclaim'] = $handedOff
            && is_array($directoryBefore)
            && is_array($directoryAfter)
            && is_array($administrator)
            && $directoryBefore['ino'] === $directoryAfter['ino']
            && $directoryBefore['uid'] === $UID
            && $directoryAfter['uid'] === $administrator['uid']
            && $directoryAfter['gid'] === $administrator['gid']
            && ((int) $directoryAfter['mode'] & 0777) === 0755
            && is_array($pid) && $pid['uid'] === $UID && $pid['gid'] === $GID
            && is_array($lock) && $lock['uid'] === $UID && $lock['gid'] === $GID
            && is_array($command) && $command['uid'] === $UID && $command['gid'] === $GID;

         $Child = pcntl_fork();
         if ($Child === 0) {
            try {
               if (posix_setgid($GID) === false || posix_setuid($UID) === false) {
                  exit(2);
               }
               if ($State->lock(LOCK_EX | LOCK_NB) === false) {
                  exit(6);
               }
               $State->save(['master' => getmypid(), 'demoted' => true]);
               if ($State->check() === false) {
                  exit(3);
               }
               $cleaned = $State->clean();
               exit($cleaned && $State->check() === false ? 0 : 4);
            }
            catch (Throwable) {
               exit(5);
            }
         }

         pcntl_waitpid($Child, $status);
         clearstatcache(true);
         $directoryAfterChild = lstat($directory);
         $out['demoted'] = $Child > 0
            && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === 0
            && is_array($directoryAfterChild)
            && $directoryAfterChild['uid'] === $administrator['uid']
            && $directoryAfterChild['gid'] === $administrator['gid']
            && filesize($State->pidFile) === 0
            && filesize($State->commandFile) === 0;

         $Reopened = new State('StateRootHandoffTest', (string) getmypid());
         $Reopened->pidFile = $directory . '/service.json';
         $Reopened->pidLockFile = $directory . '/service.lock';
         $Reopened->commandFile = $directory . '/service.command';
         $Protect = new ReflectionMethod(State::class, 'protect');
         $reopenedProtect = $Protect->invoke($Reopened, false);
         $reopenedHandedOff = $Reopened->own($UID, $GID);
         $directoryAfterReopen = lstat($directory);

         $out['reopen'] = $reopenedProtect === null
            && $reopenedHandedOff === true
            && is_array($directoryAfterReopen)
            && $directoryAfterReopen['uid'] === $administrator['uid']
            && $directoryAfterReopen['gid'] === $administrator['gid']
            && ((int) $directoryAfterReopen['mode'] & 0777) === 0755;

         // # A live demoted holder still blocks a root restart with LOCK_NB
         $lockBeforeReopen = lstat($Reopened->pidLockFile);
         $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $releasePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $Holder = $pair !== false && $releasePair !== false ? pcntl_fork() : -1;
         if ($Holder === 0) {
            fclose($pair[0]);
            fclose($releasePair[1]);
            try {
               if (posix_setgid($GID) === false || posix_setuid($UID) === false) {
                  exit(2);
               }
               if ($Reopened->lock(LOCK_EX | LOCK_NB) === false) {
                  exit(6);
               }
               fwrite($pair[1], 'L');
               fclose($pair[1]);
               fread($releasePair[0], 1);
               fclose($releasePair[0]);
               $Reopened->lock(LOCK_UN);
               exit(0);
            }
            catch (Throwable) {
               exit(5);
            }
         }
         $contended = null;
         $holderExit = -1;
         if ($Holder > 0 && $pair !== false && $releasePair !== false) {
            fclose($pair[1]);
            fclose($releasePair[0]);
            $signal = fread($pair[0], 1);
            fclose($pair[0]);
            $contended = $signal === 'L' ? $Reopened->lock(LOCK_EX | LOCK_NB) : null;
            fwrite($releasePair[1], 'G');
            fclose($releasePair[1]);
            pcntl_waitpid($Holder, $holderStatus);
            $holderExit = pcntl_wifexited($holderStatus) ? pcntl_wexitstatus($holderStatus) : -1;
         }

         $out['contended'] = $Holder > 0 && $contended === false && $holderExit === 0;

         // # LOCK_UN | LOCK_NB on a fresh State targeting an unlocked delegated .lock must NOT rotate or acquire
         $UnlockProbe = new State('StateRootHandoffTest', (string) getmypid());
         $UnlockProbe->pidFile = $directory . '/service.json';
         $UnlockProbe->pidLockFile = $directory . '/service.lock';
         $UnlockProbe->commandFile = $directory . '/service.command';
         $unlockNbResult = $UnlockProbe->lock(LOCK_UN | LOCK_NB);
         clearstatcache(true, $UnlockProbe->pidLockFile);
         $lockAfterUnlockNb = lstat($UnlockProbe->pidLockFile);

         $out['unlockNb'] = $unlockNbResult === true
            && $UnlockProbe->held === false
            && $UnlockProbe->export() === null
            && is_array($lockBeforeReopen)
            && is_array($lockAfterUnlockNb)
            && $lockAfterUnlockNb['ino'] === $lockBeforeReopen['ino']
            && (int) $lockAfterUnlockNb['uid'] === $UID;

         // # After the demoted holder exits, root rotates the delegated lock inode to root:root 0600, saves, hands off and cleans
         $reopenedLocked = $Reopened->lock(LOCK_EX | LOCK_NB);
         clearstatcache(true, $Reopened->pidLockFile);
         $lockAfterReopen = lstat($Reopened->pidLockFile);

         // ! Verify the rotated inode actually holds flock(LOCK_EX | LOCK_NB) before clean()
         $ProbeChild = pcntl_fork();
         if ($ProbeChild === 0) {
            try {
               $probeHandle = @fopen($Reopened->pidLockFile, 'r+b');
               if ($probeHandle === false) {
                  exit(2);
               }
               $acquired = flock($probeHandle, LOCK_EX | LOCK_NB);
               if ($acquired) {
                  flock($probeHandle, LOCK_UN);
               }
               fclose($probeHandle);
               exit($acquired === false ? 0 : 3);
            }
            catch (Throwable) {
               exit(4);
            }
         }
         $probeBlocked = false;
         if ($ProbeChild > 0) {
            pcntl_waitpid($ProbeChild, $probeStatus);
            $probeBlocked = pcntl_wifexited($probeStatus) && pcntl_wexitstatus($probeStatus) === 0;
         }

         $Reopened->save(['master' => getmypid()]);
         $reopenedDelegatedAgain = $Reopened->own($UID, $GID);
         $reopenedCleaned = $Reopened->clean();

         $out['rotate'] = $reopenedLocked === true
            && $probeBlocked === true
            && is_array($lockBeforeReopen)
            && is_array($lockAfterReopen)
            && $lockBeforeReopen['uid'] === $UID
            && $lockAfterReopen['ino'] !== $lockBeforeReopen['ino']
            && (int) $lockAfterReopen['uid'] === 0
            && (int) $lockAfterReopen['gid'] === 0
            && ((int) $lockAfterReopen['mode'] & 0777) === 0600
            && $reopenedDelegatedAgain === true
            && $reopenedCleaned === true
            && $Reopened->check() === false;

         // # Discovery-mode root State (project: '') also reclaims and locks an unlocked delegated .lock (e.g. scrub/stop)
         clearstatcache(true, $Reopened->pidLockFile);
         $lockBeforeDiscover = lstat($Reopened->pidLockFile);
         $Discover = new State('StateRootHandoffTest', (string) getmypid(), project: '');
         $Discover->pidFile = $directory . '/service.json';
         $Discover->pidLockFile = $directory . '/service.lock';
         $Discover->commandFile = $directory . '/service.command';
         $discoverLocked = $Discover->lock(LOCK_EX | LOCK_NB);
         clearstatcache(true, $Discover->pidLockFile);
         $lockAfterDiscover = lstat($Discover->pidLockFile);
         $discoverHeld = $Discover->held;
         $Discover->lock(LOCK_UN);

         $out['discover'] = $discoverLocked === true
            && $discoverHeld === true
            && is_array($lockBeforeDiscover)
            && is_array($lockAfterDiscover)
            && (int) $lockBeforeDiscover['uid'] === $UID
            && $lockAfterDiscover['ino'] !== $lockBeforeDiscover['ino']
            && (int) $lockAfterDiscover['uid'] === 0
            && (int) $lockAfterDiscover['gid'] === 0
            && ((int) $lockAfterDiscover['mode'] & 0777) === 0600;
      }
      finally {
         @unlink($State->pidFile);
         @unlink($State->pidLockFile);
         @unlink($State->commandFile);
      }

      echo json_encode($out);
      PHP;

      try {
         $pipes = [];
         $Process = proc_open(
            [PHP_BINARY, '-d', 'opcache.jit=0', '-r', $child, $sandbox, BOOTGLY_ROOT_DIR],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
         );
         $raw = '';
         $err = '';
         $exit = -1;
         if (is_resource($Process)) {
            fclose($pipes[0]);
            $raw = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($Process);
         }
         $data = json_decode($raw, true);
         $ok = $exit === 0 && is_array($data);

         yield assert(
            assertion: $ok && ($data['reclaim'] ?? false) === true,
            description: "root reclaims a legacy runtime-owned directory and delegates only per-instance files (exit={$exit} err={$err})"
         );
         yield assert(
            assertion: $ok && ($data['demoted'] ?? false) === true,
            description: 'the actually demoted UID republishes and cleans its files without directory authority'
         );
         yield assert(
            assertion: $ok && ($data['reopen'] ?? false) === true,
            description: 'a subsequent root State sharing the reclaimed directory with delegated files passes protect(false) and own()'
         );
         yield assert(
            assertion: $ok && ($data['contended'] ?? false) === true,
            description: 'root lock(LOCK_EX | LOCK_NB) returns false while a demoted child still holds the delegated lock inode'
         );
         yield assert(
            assertion: $ok && ($data['unlockNb'] ?? false) === true,
            description: 'lock(LOCK_UN | LOCK_NB) on a fresh State does not rotate or acquire an unlocked delegated .lock'
         );
         yield assert(
            assertion: $ok && ($data['rotate'] ?? false) === true,
            description: 'root restart atomically rotates a delegated .lock to a fresh root:root 0600 inode, holds flock, saves, hands off, and cleans'
         );
         yield assert(
            assertion: $ok && ($data['discover'] ?? false) === true,
            description: 'root discovery-mode State (project: \'\') reclaims and locks an unlocked delegated .lock'
         );
      }
      finally {
         @unlink($directory . '/service.json');
         @unlink($directory . '/service.lock');
         @unlink($directory . '/service.command');
         @rmdir($directory);
         @unlink($sandbox . '/.pids-reclaim/lock');
         @rmdir($sandbox . '/.pids-reclaim');
         @rmdir($sandbox);
      }
   }
);
