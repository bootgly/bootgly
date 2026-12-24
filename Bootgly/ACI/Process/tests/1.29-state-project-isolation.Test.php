<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Context;
use Bootgly\ABI\Resources\Storage;
use Bootgly\ACI\Process\State;
use Bootgly\ACI\Process\States;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'State writes to global storage/pids/, States checks global first then legacy storage/projects/<scope>/pids/, and legacy discovery keeps sticky-ACL/ownership guards',
   skip: function_exists('shell_exec') === false,
   test: function () {
      $storage = rtrim(BOOTGLY_STORAGE_DIR, '/');
      $PID = posix_getpid();
      $suffix = bin2hex(random_bytes(3));
      $slugA = "ProcIsoA~{$suffix}";
      $slugB = "ProcIsoB~{$suffix}";
      $legacyId = "ProcIsoLegacy~{$suffix}";
      $localRootA = Temporaries::reserve('state-local-root') . '/storage/';

      $purge = static function (string $path) use (&$purge): void {
         if (is_link($path)) {
            @unlink($path);
            return;
         }
         if (is_dir($path)) {
            @chmod($path, 0755);
            foreach (array_diff((array) @scandir($path), ['.', '..']) as $entry) {
               $purge("{$path}/{$entry}");
            }
            @rmdir($path);
            return;
         }
         @unlink($path);
      };

      $StateA = null;
      $StateB = null;
      $Legacy = null;
      $legacyLockHandle = null;

      try {
         // # 1. Mounted writers (even with Context::$root) keep pids/ global at BOOTGLY_STORAGE_DIR/pids/
         Context::bind($slugA, $localRootA);
         $StateA = new State($slugA, '8101');
         $heldA = $StateA->lock(LOCK_EX | LOCK_NB);
         $StateA->save([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8101,
         ]);

         Context::bind($slugB);
         $StateB = new State($slugB, '8102');
         $heldB = $StateB->lock(LOCK_EX | LOCK_NB);
         $StateB->save([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8102,
         ]);

         // @ Legacy per-project fixture under storage/projects/<legacyId>/pids/ (compatibility fallback)
         Context::reset();
         $legacyPids = "{$storage}/projects/{$legacyId}/pids";
         @mkdir($legacyPids, 0755, true);
         @chmod("{$storage}/projects/{$legacyId}", posix_geteuid() === 0 ? 0755 : 0700);
         @chmod($legacyPids, 0755);
         $Legacy = new State($legacyId, '8103', project: $legacyId);
         $legacyLockHandle = fopen($Legacy->pidLockFile, 'x+b');
         assert($legacyLockHandle !== false);
         chmod($Legacy->pidLockFile, 0600);
         $heldLegacy = flock($legacyLockHandle, LOCK_EX | LOCK_NB);
         file_put_contents($Legacy->pidFile, json_encode([
            'master' => $PID, 'workers' => [], 'started' => time(),
            'type' => 'WPI', 'host' => '127.0.0.1', 'port' => 8103,
         ]));

         yield assert(
            assertion: $heldA && $heldB && $heldLegacy
               && $StateA->pidFile === "{$storage}/pids/{$slugA}.8101.json"
               && $StateB->pidFile === "{$storage}/pids/{$slugB}.8102.json"
               && $Legacy->pidFile === "{$storage}/projects/{$legacyId}/pids/{$legacyId}.8103.json"
               && is_dir($localRootA) === false,
            description: 'mounted writers (even with Context::$root) store state in global storage/pids/ while legacy discovery still reads storage/projects/<scope>/pids/'
         );

         // # 2. Unmounted global discovery checks global storage/pids/ FIRST, then legacy storage/projects/<scope>/pids/
         $scanA = States::scan($slugA);
         $scanB = States::scan($slugB);
         $scanLegacy = States::scan($legacyId);
         $listedAll = States::list();
         $listedA = States::list($slugA);
         $listedLegacy = States::list($legacyId);
         $posA = array_search($StateA->pidFile, $listedAll, true);
         $posLegacy = array_search($Legacy->pidFile, $listedAll, true);

         yield assert(
            assertion: array_map('strval', array_keys($scanA)) === ['8101']
               && array_map('strval', array_keys($scanB)) === ['8102']
               && array_map('strval', array_keys($scanLegacy)) === ['8103']
               && (States::locate($slugA, '8101')['port'] ?? null) === 8101
               && (States::locate($slugB, '8102')['port'] ?? null) === 8102
               && (States::locate($legacyId, '8103')['port'] ?? null) === 8103
               && States::authenticate($slugA, '8101', $PID) === true
               && States::authenticate($slugB, '8102', $PID) === true
               && States::authenticate($legacyId, '8103', $PID) === true
               && States::resolve($slugA, '8101')?->tapFile === $StateA->tapFile
               && States::resolve($slugB, '8102')?->tapFile === $StateB->tapFile
               && States::resolve($legacyId, '8103')?->tapFile === $Legacy->tapFile
               && $posA !== false
               && $posLegacy !== false
               && $posA < $posLegacy
               && in_array($StateB->pidFile, $listedAll, true)
               && $listedA === [$StateA->pidFile]
               && $listedLegacy === [$Legacy->pidFile],
            description: 'States discovers, authenticates, resolves and lists global storage/pids/ before legacy storage/projects/<scope>/pids/'
         );
         flock($legacyLockHandle, LOCK_UN);
         fclose($legacyLockHandle);

         // # 3. Discovery over a non-existent project creates NO directories on disk
         $ghost = "ProcIsoGhost~{$suffix}";
         $ghostScan = States::scan($ghost);
         $ghostLocate = States::locate($ghost, '9999');
         $ghostResolve = States::resolve($ghost, '9999');
         yield assert(
            assertion: $ghostScan === [] && $ghostLocate === null && $ghostResolve === null
               && is_dir("{$storage}/projects/{$ghost}") === false,
            description: 'States discovery never creates directories for absent projects'
         );

         // # 4. Local::prepare() under umask(0002) keeps storage/projects/<scope> non-group-writable
         //   while State writes to global storage/pids/
         $storageSlug = "ProcIsoStore~{$suffix}";
         $savedUmask = umask(0002);
         try {
            Context::bind($storageSlug);
            $Disk = new Storage();
            $stream = fopen('php://memory', 'r+b');
            assert($stream !== false);
            fwrite($stream, 'payload');
            rewind($stream);
            $Disk->write('nested/file.txt', $stream);
            fclose($stream);

            $projectStat = @lstat("{$storage}/projects/{$storageSlug}");
            $StateAfterStorage = new State($storageSlug, '8104');
         }
         finally {
            umask($savedUmask);
            Context::reset();
         }
         yield assert(
            assertion: is_array($projectStat)
               && (((int) $projectStat['mode'] & 0022) === 0)
               && $StateAfterStorage->pidFile === "{$storage}/pids/{$storageSlug}.8104.json",
            description: 'Local::prepare() under umask(0002) leaves storage/projects/<scope> non-group-writable and State uses global storage/pids/ (mode='
               . (is_array($projectStat) ? decoct((int) $projectStat['mode'] & 0777) : 'none') . ')'
         );
         $purge("{$storage}/projects/{$storageSlug}");

         // # 5. Sticky-bit ACL policy: sticky 1775 kit storage passes State & Session\Handlers\File,
         //   while non-sticky 0775 is refused; discover:true never mutates directory mode/ownership
         $root = BOOTGLY_ROOT_BASE;
         $base = Temporaries::reserve('state-acl-policy');
         $child = "{$base}/child.php";
         @mkdir($base, 0755, true);
         chmod($base, 0755);
         file_put_contents($child, <<<'PHP'
         <?php
         define('BOOTGLY_STORAGE_DIR', rtrim($_SERVER['argv'][2], '/') . '/');
         require $_SERVER['argv'][3] . '/autoboot.php';
         $slug = $_SERVER['argv'][4];
         $mode = $_SERVER['argv'][5] ?? 'state';
         if ($slug !== '' && $mode !== 'discover' && $mode !== 'foreign-discover' && $mode !== 'foreign-ancestor-sweep') {
            Bootgly\ABI\Context::bind($slug);
         }
         try {
            if ($mode === 'discover') {
               new Bootgly\ACI\Process\State($slug, '1', project: $slug);
               echo 'OK';
            }
            elseif ($mode === 'discover-save') {
               $State = new Bootgly\ACI\Process\State($slug, '1', project: $slug);
               $State->save(['master' => 1]);
               echo 'OK';
            }
            elseif ($mode === 'reclaim') {
               $cwdBefore = getcwd();
               new Bootgly\ACI\Process\State($slug, '1', project: $slug);
               $cwdAfter = getcwd();
               echo $cwdBefore === $cwdAfter ? 'OK' : 'CWD_CHANGED';
            }
            elseif ($mode === 'reclaim-global') {
               $cwdBefore = getcwd();
               new Bootgly\ACI\Process\State($slug, '1');
               $cwdAfter = getcwd();
               echo $cwdBefore === $cwdAfter ? 'OK' : 'CWD_CHANGED';
            }
            elseif ($mode === 'reclaim-stat') {
               $cwdBefore = getcwd();
               new Bootgly\ACI\Process\State($slug, '1');
               $cwdAfter = getcwd();
               clearstatcache(true);
               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $pids = "{$storageDir}/pids";
               $lockDir = "{$storageDir}/.pids-reclaim";
               $lockPath = "{$lockDir}/lock";
               $stat = @lstat($pids);
               $dirStat = @lstat($lockDir);
               $lockStat = @lstat($lockPath);
               echo json_encode([
                  'ok' => true,
                  'cwdSame' => $cwdBefore === $cwdAfter,
                  'uid' => is_array($stat) ? (int) $stat['uid'] : -1,
                  'gid' => is_array($stat) ? (int) $stat['gid'] : -1,
                  'mode' => is_array($stat) ? ((int) $stat['mode'] & 07777) : -1,
                  'dirIsLink' => is_link($lockDir),
                  'dirUid' => is_array($dirStat) ? (int) $dirStat['uid'] : -1,
                  'dirMode' => is_array($dirStat) ? ((int) $dirStat['mode'] & 07777) : -1,
                  'dirMask5777' => is_array($dirStat) ? ((int) $dirStat['mode'] & 05777) : -1,
                  'lockIsLink' => is_link($lockPath),
                  'lockUid' => is_array($lockStat) ? (int) $lockStat['uid'] : -1,
                  'lockGid' => is_array($lockStat) ? (int) $lockStat['gid'] : -1,
                  'lockMode' => is_array($lockStat) ? ((int) $lockStat['mode'] & 07777) : -1,
                  'lockIno' => is_array($lockStat) ? (int) $lockStat['ino'] : -1,
               ]);
            }
            elseif ($mode === 'reclaim-wait-01700') {
               class_exists(Bootgly\ACI\Process\State::class);
               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $pids = "{$storageDir}/pids";
               $reclaimLockDir = "{$storageDir}/.pids-reclaim";
               $reclaimLockPath = "{$reclaimLockDir}/lock";
               $previousMask = umask(0077);
               try {
                  $made = mkdir($reclaimLockDir, 0700);
                  assert($made === true);
                  $holder = fopen($reclaimLockPath, 'x+b');
               }
               finally {
                  umask($previousMask);
               }
               assert($holder !== false);
               chmod($reclaimLockPath, 0600);
               $holderLocked = flock($holder, LOCK_EX | LOCK_NB);
               assert($holderLocked === true);
               $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               assert(is_array($sockets));
               $childPid = pcntl_fork();
               if ($childPid < 0) {
                  fclose($sockets[0]);
                  fclose($sockets[1]);
                  flock($holder, LOCK_UN);
                  fclose($holder);
                  throw new RuntimeException('pcntl_fork failed');
               }
               if ($childPid === 0) {
                  fclose($sockets[0]);
                  chmod($pids, 01700);
                  fwrite($sockets[1], 'go');
                  usleep(120_000);
                  clearstatcache(true, $pids);
                  $midStat = @lstat($pids);
                  $saw01700 = is_array($midStat) && ((int) $midStat['mode'] & 07777) === 01700;
                  $releaseNs = hrtime(true);
                  chmod($pids, 0755);
                  flock($holder, LOCK_UN);
                  fclose($holder);
                  fwrite($sockets[1], json_encode(['saw01700' => $saw01700, 'releaseNs' => $releaseNs]) ?: '{}');
                  fclose($sockets[1]);
                  exit(0);
               }
               $reaped = false;
               try {
                  fclose($sockets[1]);
                  fclose($holder);
                  $ready = fread($sockets[0], 2);
                  if ($ready !== 'go') {
                     fclose($sockets[0]);
                     throw new RuntimeException('holder did not signal ready');
                  }
                  $startedNs = hrtime(true);
                  new Bootgly\ACI\Process\State('Wait01700', '1');
                  $finishedNs = hrtime(true);
                  $childPayload = stream_get_contents($sockets[0]);
                  fclose($sockets[0]);
                  $childMeta = json_decode((string) $childPayload, true);
                  $status = 0;
                  pcntl_waitpid($childPid, $status);
                  $reaped = true;
                  $childExit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
                  $releaseNs = is_array($childMeta) ? (int) ($childMeta['releaseNs'] ?? 0) : 0;
                  clearstatcache(true, $pids);
                  $stat = @lstat($pids);
                  echo json_encode([
                     'ok' => true,
                     'childExit' => $childExit,
                     'saw01700' => is_array($childMeta) && ($childMeta['saw01700'] ?? false) === true,
                     'startedBeforeRelease' => $releaseNs > 0 && $startedNs < $releaseNs,
                     'finishedAfterRelease' => $releaseNs > 0 && $finishedNs >= $releaseNs,
                     'uid' => is_array($stat) ? (int) $stat['uid'] : -1,
                     'gid' => is_array($stat) ? (int) $stat['gid'] : -1,
                     'mode' => is_array($stat) ? ((int) $stat['mode'] & 07777) : -1,
                  ]);
               }
               finally {
                  if ($reaped === false) {
                     $status = 0;
                     pcntl_waitpid($childPid, $status);
                  }
               }
            }
            elseif ($mode === 'reclaim-persist') {
               $results = [];
               foreach (['first', 'second'] as $call) {
                  try {
                     new Bootgly\ACI\Process\State($slug, '1');
                     $results[$call] = 'OK';
                  }
                  catch (RuntimeException $Exception) {
                     $results[$call] = $Exception->getMessage();
                  }
               }
               echo json_encode($results);
            }
            elseif ($mode === 'reclaim-discover') {
               try {
                  new Bootgly\ACI\Process\State($slug, '1', project: $slug);
                  echo 'OK';
               }
               catch (RuntimeException $Exception) {
                  echo $Exception->getMessage();
               }
            }
            elseif ($mode === 'reclaim-lock-probe') {
               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $uncontendedFile = "{$storageDir}/pids/ReclaimProbe.1.lock";
               $contendedFile = "{$storageDir}/pids/ReclaimContended.1.lock";
               $beforeUncontended = @lstat($uncontendedFile);
               $beforeContended = @lstat($contendedFile);

               // Uncontended discover:false reclaim
               $StateUncontended = new Bootgly\ACI\Process\State('ReclaimProbe', '1');
               $uncontendedLocked = $StateUncontended->lock(LOCK_EX | LOCK_NB);
               $uncontendedHeld = $StateUncontended->held;
               $otherProbe = @fopen($uncontendedFile, 'r+b');
               $otherBlocked = false;
               if (is_resource($otherProbe)) {
                  $otherGot = flock($otherProbe, LOCK_EX | LOCK_NB);
                  if ($otherGot) {
                     flock($otherProbe, LOCK_UN);
                  }
                  fclose($otherProbe);
                  $otherBlocked = $otherGot === false;
               }
               clearstatcache(true, $uncontendedFile);
               $afterUncontended = @lstat($uncontendedFile);
               $StateUncontended->lock(LOCK_UN);

               // Contended discover:false + LOCK_UN | LOCK_NB non-rotation
               $holder = @fopen($contendedFile, 'r+b');
               $holderLocked = is_resource($holder) && flock($holder, LOCK_EX | LOCK_NB);
               $StateContended = new Bootgly\ACI\Process\State('ReclaimContended', '1');
               $contendedRefused = $StateContended->lock(LOCK_EX | LOCK_NB) === false;
               $StateUnlockNb = new Bootgly\ACI\Process\State('ReclaimContended', '1');
               $unlockNbOk = $StateUnlockNb->lock(LOCK_UN | LOCK_NB) === true && $StateUnlockNb->held === false;
               clearstatcache(true, $contendedFile);
               $midContended = @lstat($contendedFile);
               if (is_resource($holder)) {
                  flock($holder, LOCK_UN);
                  fclose($holder);
               }

               // Uncontended discover:true (project: '') reclaim after holder released
               $StateDiscover = new Bootgly\ACI\Process\State('ReclaimContended', '1', project: '');
               $discoverLocked = $StateDiscover->lock(LOCK_EX | LOCK_NB);
               $discoverHeld = $StateDiscover->held;
               clearstatcache(true, $contendedFile);
               $afterDiscover = @lstat($contendedFile);
               $StateDiscover->lock(LOCK_UN);

               echo json_encode([
                  'uncontendedLocked' => $uncontendedLocked,
                  'uncontendedHeld' => $uncontendedHeld,
                  'otherBlocked' => $otherBlocked,
                  'uncontendedRotated' => is_array($beforeUncontended) && is_array($afterUncontended)
                     && (int) $beforeUncontended['uid'] === 1
                     && $afterUncontended['ino'] !== $beforeUncontended['ino']
                     && (int) $afterUncontended['uid'] === 0
                     && (int) $afterUncontended['gid'] === 0
                     && ((int) $afterUncontended['mode'] & 07777) === 0600,
                  'holderLocked' => $holderLocked,
                  'contendedRefused' => $contendedRefused,
                  'unlockNbOk' => $unlockNbOk,
                  'contendedUnchanged' => is_array($beforeContended) && is_array($midContended)
                     && (int) $beforeContended['uid'] === 1
                     && $midContended['ino'] === $beforeContended['ino']
                     && (int) $midContended['uid'] === 1,
                  'discoverLocked' => $discoverLocked,
                  'discoverHeld' => $discoverHeld,
                  'discoverRotated' => is_array($beforeContended) && is_array($afterDiscover)
                     && $afterDiscover['ino'] !== $beforeContended['ino']
                     && (int) $afterDiscover['uid'] === 0
                     && (int) $afterDiscover['gid'] === 0
                     && ((int) $afterDiscover['mode'] & 07777) === 0600,
               ]);
            }
            elseif ($mode === 'reclaim-hardlink-probe') {
               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $lockFile = "{$storageDir}/pids/HardDelegated.1.lock";
               $extraFile = "{$storageDir}/pids/HardDelegated.1.extra";
               $before = @lstat($lockFile);
               $State = new Bootgly\ACI\Process\State('HardDelegated', '1');
               $locked = $State->lock(LOCK_EX | LOCK_NB);
               $held = $State->held;
               clearstatcache(true, $lockFile);
               $after = @lstat($lockFile);
               $State->lock(LOCK_UN);
               @unlink($extraFile);
               @unlink($lockFile);
               echo json_encode([
                  'beforeUid' => is_array($before) ? (int) $before['uid'] : -1,
                  'beforeNlink' => is_array($before) ? (int) $before['nlink'] : -1,
                  'locked' => $locked,
                  'held' => $held,
                  'replaced' => is_array($before) && is_array($after)
                     && $after['ino'] !== $before['ino']
                     && (int) $after['nlink'] === 1
                     && (int) $after['uid'] === 0
                     && (int) $after['gid'] === 0
                     && ((int) $after['mode'] & 07777) === 0600,
               ]);
            }
            elseif ($mode === 'lock-rotation-retry') {
               $State = new Bootgly\ACI\Process\State('RotateRetry', '1');
               $lockFile = $State->pidLockFile;
               $tmpFile = "{$lockFile}.new";
               $holder = fopen($lockFile, 'x+b');
               assert($holder !== false);
               $childPid = -1;
               $reaped = false;
               try {
                  chmod($lockFile, 0600);
                  $holderLocked = flock($holder, LOCK_EX | LOCK_NB);
                  assert($holderLocked === true);
                  $before = @lstat($lockFile);
                  $inode = is_array($before) ? (string) $before['ino'] : '';
                  $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  assert(is_array($sockets));
                  $parentPid = posix_getpid();
                  $childPid = pcntl_fork();
                  if ($childPid < 0) {
                     fclose($sockets[0]);
                     fclose($sockets[1]);
                     flock($holder, LOCK_UN);
                     fclose($holder);
                     throw new RuntimeException('pcntl_fork failed');
                  }
                  if ($childPid === 0) {
                     fclose($sockets[0]);
                     stream_get_contents($sockets[1], 2);
                     fclose($sockets[1]);
                     $waiting = false;
                     $deadline = hrtime(true) + 500_000_000;
                     while (hrtime(true) < $deadline) {
                        $wchan = @file_get_contents("/proc/{$parentPid}/wchan");
                        if (is_string($wchan) && (str_contains($wchan, 'locks_lock') || str_contains($wchan, 'flock_lock'))) {
                           $waiting = true;
                           break;
                        }
                        if ($inode !== '') {
                           $locks = @file_get_contents('/proc/locks');
                           if (is_string($locks)) {
                              foreach (explode("\n", $locks) as $line) {
                                 if (str_contains($line, '->') && str_contains($line, ":{$inode} ")) {
                                    $waiting = true;
                                    break 2;
                                 }
                              }
                           }
                        }
                        usleep(5_000);
                     }
                     if ($waiting === false) {
                        usleep(50_000);
                     }
                     $fresh = fopen($tmpFile, 'x+b');
                     if ($fresh === false) {
                        flock($holder, LOCK_UN);
                        fclose($holder);
                        exit(2);
                     }
                     chmod($tmpFile, 0600);
                     fclose($fresh);
                     $renamed = rename($tmpFile, $lockFile);
                     flock($holder, LOCK_UN);
                     fclose($holder);
                     exit($renamed ? 0 : 3);
                  }
                  fclose($sockets[1]);
                  fclose($holder);
                  $holder = null;
                  fwrite($sockets[0], 'go');
                  fclose($sockets[0]);
                  $locked = $State->lock(LOCK_EX);
                  $held = $State->held;
                  $status = 0;
                  pcntl_waitpid($childPid, $status);
                  $reaped = true;
                  $childExit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
                  clearstatcache(true, $lockFile);
                  $after = @lstat($lockFile);
                  $probeHandle = @fopen($lockFile, 'r+b');
                  $probeBlocked = false;
                  if (is_resource($probeHandle)) {
                     $probeGot = flock($probeHandle, LOCK_EX | LOCK_NB);
                     if ($probeGot) {
                        flock($probeHandle, LOCK_UN);
                     }
                     fclose($probeHandle);
                     $probeBlocked = $probeGot === false;
                  }
                  echo json_encode([
                     'locked' => $locked,
                     'held' => $held,
                     'childExit' => $childExit,
                     'rotated' => is_array($before) && is_array($after) && $after['ino'] !== $before['ino'],
                     'probeBlocked' => $probeBlocked,
                  ]);
               }
               finally {
                  if (is_resource($holder)) {
                     @flock($holder, LOCK_UN);
                     @fclose($holder);
                  }
                  if ($childPid > 0 && $reaped === false) {
                     $status = 0;
                     pcntl_waitpid($childPid, $status);
                  }
                  $State->lock(LOCK_UN);
                  @unlink($tmpFile);
                  @unlink($lockFile);
               }
            }
            elseif ($mode === 'lock-mode-retry') {
               $State = new Bootgly\ACI\Process\State('ModeRetry', '1');
               $lockFile = $State->pidLockFile;
               $holder = fopen($lockFile, 'x+b');
               assert($holder !== false);
               $childPid = -1;
               $reaped = false;
               try {
                  chmod($lockFile, 0600);
                  $holderLocked = flock($holder, LOCK_EX | LOCK_NB);
                  assert($holderLocked === true);
                  $before = @lstat($lockFile);
                  $inode = is_array($before) ? (string) $before['ino'] : '';
                  $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                  assert(is_array($sockets));
                  $parentPid = posix_getpid();
                  $childPid = pcntl_fork();
                  if ($childPid < 0) {
                     fclose($sockets[0]);
                     fclose($sockets[1]);
                     flock($holder, LOCK_UN);
                     fclose($holder);
                     throw new RuntimeException('pcntl_fork failed');
                  }
                  if ($childPid === 0) {
                     fclose($sockets[0]);
                     stream_get_contents($sockets[1], 2);
                     fclose($sockets[1]);
                     $waiting = false;
                     $deadline = hrtime(true) + 500_000_000;
                     while (hrtime(true) < $deadline) {
                        $wchan = @file_get_contents("/proc/{$parentPid}/wchan");
                        if (is_string($wchan) && (str_contains($wchan, 'locks_lock') || str_contains($wchan, 'flock_lock'))) {
                           $waiting = true;
                           break;
                        }
                        if ($inode !== '') {
                           $locks = @file_get_contents('/proc/locks');
                           if (is_string($locks)) {
                              foreach (explode("\n", $locks) as $line) {
                                 if (str_contains($line, '->') && str_contains($line, ":{$inode} ")) {
                                    $waiting = true;
                                    break 2;
                                 }
                              }
                           }
                        }
                        usleep(5_000);
                     }
                     if ($waiting === false) {
                        usleep(50_000);
                     }
                     $changed = chmod($lockFile, 0644);
                     flock($holder, LOCK_UN);
                     fclose($holder);
                     exit($changed ? 0 : 2);
                  }
                  fclose($sockets[1]);
                  fclose($holder);
                  $holder = null;
                  fwrite($sockets[0], 'go');
                  fclose($sockets[0]);
                  $locked = $State->lock(LOCK_EX);
                  $held = $State->held;
                  $status = 0;
                  pcntl_waitpid($childPid, $status);
                  $reaped = true;
                  $childExit = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : -1;
                  clearstatcache(true, $lockFile);
                  $perms = @fileperms($lockFile);
                  $modeBits = is_int($perms) ? ($perms & 0777) : -1;
                  $authenticated = $State->authenticate(posix_getpid());
                  echo json_encode([
                     'locked' => $locked,
                     'held' => $held,
                     'childExit' => $childExit,
                     'mode' => $modeBits,
                     'authenticated' => $authenticated,
                  ]);
               }
               finally {
                  if (is_resource($holder)) {
                     @flock($holder, LOCK_UN);
                     @fclose($holder);
                  }
                  if ($childPid > 0 && $reaped === false) {
                     $status = 0;
                     pcntl_waitpid($childPid, $status);
                  }
                  $State->lock(LOCK_UN);
                  @unlink($lockFile);
               }
            }
            elseif ($mode === 'lock-post-hardlink') {
               $State = new Bootgly\ACI\Process\State('PostHardlink', '1');
               $extra = "{$State->pidLockFile}.extra";
               $locked = $State->lock(LOCK_EX | LOCK_NB);
               $linked = false;
               $heldAfter = true;
               $exportNull = false;
               $cleanRefused = false;
               try {
                  $linked = link($State->pidLockFile, $extra);
                  $heldAfter = $State->held;
                  $Exported = $State->export();
                  $exportNull = $Exported === null;
                  $cleanRefused = $State->clean() === false;
               }
               finally {
                  @unlink($extra);
                  $State->lock(LOCK_UN);
                  @unlink($State->pidLockFile);
               }
               echo json_encode([
                  'locked' => $locked,
                  'linked' => $linked,
                  'heldAfter' => $heldAfter,
                  'exportNull' => $exportNull,
                  'cleanRefused' => $cleanRefused,
               ]);
            }
            elseif ($mode === 'sweep-reclaim-temp') {
               $State = new Bootgly\ACI\Process\State('SweepTmp', '1');
               $dir = dirname($State->pidLockFile);
               $aged = "{$dir}/SweepTmp.2.lock.reclaim-0000000000000001";
               $fresh = "{$dir}/SweepTmp.2.lock.reclaim-0000000000000002";
               $locked = "{$dir}/SweepTmp.2.lock.reclaim-0000000000000003";
               $target = "{$dir}/SweepTmp.2.target";
               $sym = "{$dir}/SweepTmp.2.lock.reclaim-0000000000000004";
               touch($aged);
               chmod($aged, 0600);
               touch($aged, time() - 600);
               touch($fresh);
               chmod($fresh, 0600);
               $heldHandle = fopen($locked, 'x+b');
               assert($heldHandle !== false);
               chmod($locked, 0600);
               flock($heldHandle, LOCK_EX | LOCK_NB);
               touch($locked, time() - 600);
               file_put_contents($target, 'keep');
               touch($target, time() - 600);
               symlink($target, $sym);
               $swept = $State->sweep(300);
               clearstatcache(true);
               $result = [
                  'swept' => $swept,
                  'agedGone' => file_exists($aged) === false,
                  'freshKept' => is_file($fresh),
                  'lockedKept' => is_file($locked),
                  'symKept' => is_link($sym),
                  'targetKept' => is_file($target) && file_get_contents($target) === 'keep',
               ];
               flock($heldHandle, LOCK_UN);
               fclose($heldHandle);
               @unlink($fresh);
               @unlink($locked);
               @unlink($sym);
               @unlink($target);
               echo json_encode($result);
            }
            elseif ($mode === 'swap-link') {
               $storageDir = rtrim(BOOTGLY_STORAGE_DIR, '/');
               $pids = "{$storageDir}/projects/{$slug}/pids";
               @mkdir($pids, 0755, true);
               @chmod("{$storageDir}/projects/{$slug}", 0700);
               @chmod($pids, 0755);
               $State = new Bootgly\ACI\Process\State($slug, '1', project: $slug);
               file_put_contents($State->pidFile, json_encode([
                  'master' => posix_getpid(), 'workers' => [], 'started' => time(),
                  'type' => 'CLI',
               ]));
               touch($State->pidLockFile);
               chmod($State->pidLockFile, 0600);
               $backup = "{$storageDir}/projects/{$slug}/pids.orig";
               $victim = dirname($storageDir) . '/swap-victim';
               @mkdir($victim, 0755, true);
               file_put_contents("{$victim}/{$slug}.1.json", 'victim-secret');
               file_put_contents("{$victim}/{$slug}.1.command", 'victim-cmd');

               Bootgly\ABI\Context::reset();
               $ResolvedA = Bootgly\ACI\Process\States::resolve($slug, '1');
               rename($pids, $backup);
               symlink($victim, $pids);
               $lockRefused = $ResolvedA !== null && $ResolvedA->lock(LOCK_EX | LOCK_NB) === false;
               $saveRefused = false;
               if ($ResolvedA !== null) {
                  try {
                     $ResolvedA->save(['master' => 1]);
                  }
                  catch (RuntimeException) {
                     $saveRefused = true;
                  }
               }
               $victimLockAbsent = file_exists("{$victim}/{$slug}.1.lock") === false;
               $victimIntactA = file_get_contents("{$victim}/{$slug}.1.json") === 'victim-secret';

               unlink($pids);
               rename($backup, $pids);

               $ResolvedB = Bootgly\ACI\Process\States::resolve($slug, '1');
               $acquired = $ResolvedB !== null && $ResolvedB->lock(LOCK_EX | LOCK_NB);
               rename($pids, $backup);
               symlink($victim, $pids);
               $hardlinked = link("{$backup}/{$slug}.1.lock", "{$victim}/{$slug}.1.lock");
               $cleanRefused = $ResolvedB !== null && $ResolvedB->clean() === false;
               $ResolvedB?->lock(LOCK_UN);
               @unlink("{$victim}/{$slug}.1.lock");
               $victimIntactB = file_get_contents("{$victim}/{$slug}.1.json") === 'victim-secret'
                  && file_get_contents("{$victim}/{$slug}.1.command") === 'victim-cmd';

               unlink($pids);
               rename($backup, $pids);

               // Swap project ancestor to a symlink pointing at a victim project with a real owned pids/
               // and a stale backdated sibling: sweep(0) must return 0 and preserve both sibling files
               $projectDir = "{$storageDir}/projects/{$slug}";
               $projectBackup = "{$storageDir}/projects/{$slug}.orig";
               $victimProject = dirname($storageDir) . '/swap-victim-proj';
               @mkdir("{$victimProject}/pids", 0755, true);
               chmod("{$victimProject}/pids", 0755);
               file_put_contents("{$victimProject}/pids/{$slug}.2.json", 'victim-sibling');
               touch("{$victimProject}/pids/{$slug}.2.lock");
               chmod("{$victimProject}/pids/{$slug}.2.lock", 0600);
               touch("{$victimProject}/pids/{$slug}.2.lock", time() - 600);
               touch("{$victimProject}/pids/{$slug}.2.json", time() - 600);

               rename($projectDir, $projectBackup);
               symlink($victimProject, $projectDir);
               $sweepSymDirectZero = $State->sweep(0) === 0;
               $sweepSymResolvedZero = $ResolvedB !== null && $ResolvedB->sweep(0) === 0;
               $victimSiblingIntact = is_file("{$victimProject}/pids/{$slug}.2.lock")
                  && is_file("{$victimProject}/pids/{$slug}.2.json")
                  && file_get_contents("{$victimProject}/pids/{$slug}.2.json") === 'victim-sibling';

               unlink($projectDir);
               rename($projectBackup, $projectDir);

               echo json_encode([
                  'lockRefused' => $lockRefused,
                  'saveRefused' => $saveRefused,
                  'victimLockAbsent' => $victimLockAbsent,
                  'victimIntactA' => $victimIntactA,
                  'acquired' => $acquired,
                  'hardlinked' => $hardlinked,
                  'cleanRefused' => $cleanRefused,
                  'victimIntactB' => $victimIntactB,
                  'sweepSymDirectZero' => $sweepSymDirectZero,
                  'sweepSymResolvedZero' => $sweepSymResolvedZero,
                  'victimSiblingIntact' => $victimSiblingIntact,
               ]);
            }
            elseif ($mode === 'foreign-ancestor-sweep') {
               $Resolved = Bootgly\ACI\Process\States::resolve($slug, '1');
               $swept = $Resolved !== null ? $Resolved->sweep(0) : -1;
               $pids = rtrim(BOOTGLY_STORAGE_DIR, '/') . "/projects/{$slug}/pids";
               echo json_encode([
                  'resolved' => $Resolved !== null,
                  'swept' => $swept,
                  'siblingLockIntact' => is_file("{$pids}/{$slug}.2.lock"),
                  'siblingJsonIntact' => is_file("{$pids}/{$slug}.2.json")
                     && file_get_contents("{$pids}/{$slug}.2.json") === '{"master":88888,"workers":[],"started":1,"type":"CLI"}',
               ]);
            }
            elseif ($mode === 'foreign-discover') {
               $Resolved = Bootgly\ACI\Process\States::resolve($slug, '1');
               $readData = $Resolved?->read();
               $lockRefused = $Resolved !== null && $Resolved->lock(LOCK_EX | LOCK_NB) === false;
               $saveRefused = false;
               if ($Resolved !== null) {
                  try {
                     $Resolved->save(['master' => 1]);
                  }
                  catch (RuntimeException) {
                     $saveRefused = true;
                  }
               }
               $ownRefused = $Resolved !== null && $Resolved->own(0, 0) === false;
               $sweepZero = $Resolved !== null && $Resolved->sweep(0) === 0;
               echo json_encode([
                  'resolved' => $Resolved !== null,
                  'readOk' => is_array($readData) && ($readData['type'] ?? null) === 'CLI',
                  'lockRefused' => $lockRefused,
                  'saveRefused' => $saveRefused,
                  'ownRefused' => $ownRefused,
                  'sweepZero' => $sweepZero,
               ]);
            }
            elseif ($mode === 'lock-guards') {
               $StateHard = new Bootgly\ACI\Process\State('HardlinkLock', '1');
               $extraLink = dirname(rtrim(BOOTGLY_STORAGE_DIR, '/')) . '/extra-lock-link';
               $Seal = new ReflectionMethod(Bootgly\ACI\Process\State::class, 'seal');

               $hardHandle = fopen($StateHard->pidLockFile, 'x+b');
               assert($hardHandle !== false);
               chmod($StateHard->pidLockFile, 0600);
               $linked = link($StateHard->pidLockFile, $extraLink);
               $hardOpenRefused = $StateHard->lock(LOCK_EX | LOCK_NB) === false;
               $hardSealRefused = $Seal->invoke($StateHard, $hardHandle) === false;
               fclose($hardHandle);
               @unlink($extraLink);
               @unlink($StateHard->pidLockFile);

               $StateForeign = new Bootgly\ACI\Process\State('ForeignUidLock', '1');
               $origForeignPath = $StateForeign->pidLockFile;
               $StateForeign->pidLockFile = dirname(rtrim(BOOTGLY_STORAGE_DIR, '/')) . '/ForeignUidLock.1.lock';
               $foreignOpenRefused = $StateForeign->lock(LOCK_EX | LOCK_NB) === false;
               $foreignHandle = @fopen($StateForeign->pidLockFile, 'r+b');
               $foreignSealRefused = is_resource($foreignHandle) && $Seal->invoke($StateForeign, $foreignHandle) === false;
               if (is_resource($foreignHandle)) {
                  fclose($foreignHandle);
               }
               $StateForeign->pidLockFile = $origForeignPath;

               // Non-0600 (0644) handle owned by EUID with nlink=1: swapping pidLockFile before seal()
               // must fail closed and leave each replacement untouched at 0644
               $StateSwap = new Bootgly\ACI\Process\State('SwapSealLock', '1');
               $origSwapPath = $StateSwap->pidLockFile;
               $swapHandle = fopen($origSwapPath, 'x+b');
               assert($swapHandle !== false);
               chmod($origSwapPath, 0644);
               $otherRegular = dirname($origSwapPath) . '/SwapRegular0644.1.lock';
               touch($otherRegular);
               chmod($otherRegular, 0644);
               $symTarget = dirname($origSwapPath) . '/SwapSymTarget0644.1.lock';
               $swapSymlink = dirname($origSwapPath) . '/SwapSymlink0644.1.lock';
               touch($symTarget);
               chmod($symTarget, 0644);
               symlink($symTarget, $swapSymlink);
               $foreign0644 = dirname(rtrim(BOOTGLY_STORAGE_DIR, '/')) . '/ForeignSeal0644.1.lock';

               $StateSwap->pidLockFile = $otherRegular;
               $swapRegRefused = $Seal->invoke($StateSwap, $swapHandle) === false;
               clearstatcache(true, $otherRegular);
               $regStat = @lstat($otherRegular);
               $swapRegMode = is_array($regStat) ? ((int) $regStat['mode'] & 07777) : -1;

               $StateSwap->pidLockFile = $swapSymlink;
               $swapSymRefused = $Seal->invoke($StateSwap, $swapHandle) === false;
               clearstatcache(true, $symTarget);
               $symStat = @lstat($symTarget);
               $swapSymMode = is_array($symStat) ? ((int) $symStat['mode'] & 07777) : -1;

               $StateSwap->pidLockFile = $foreign0644;
               $swapForeignRefused = $Seal->invoke($StateSwap, $swapHandle) === false;
               clearstatcache(true, $foreign0644);
               $foreign0644Stat = @lstat($foreign0644);
               $swapForeignMode = is_array($foreign0644Stat) ? ((int) $foreign0644Stat['mode'] & 07777) : -1;

               $StateSwap->pidLockFile = $origSwapPath;
               fclose($swapHandle);
               @unlink($origSwapPath);
               @unlink($otherRegular);
               @unlink($swapSymlink);
               @unlink($symTarget);

               echo json_encode([
                  'linked' => $linked,
                  'hardOpenRefused' => $hardOpenRefused,
                  'hardSealRefused' => $hardSealRefused,
                  'foreignOpenRefused' => $foreignOpenRefused,
                  'foreignSealRefused' => $foreignSealRefused,
                  'swapRegRefused' => $swapRegRefused,
                  'swapRegMode' => $swapRegMode,
                  'swapSymRefused' => $swapSymRefused,
                  'swapSymMode' => $swapSymMode,
                  'swapForeignRefused' => $swapForeignRefused,
                  'swapForeignMode' => $swapForeignMode,
               ]);
            }
            elseif ($mode === 'session') {
               $File = new Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\File();
               $sid = bin2hex(random_bytes(16));
               echo ($File->write($sid, 'ok') && $File->read($sid) === 'ok') ? 'OK' : 'FAIL';
            }
            else {
               new Bootgly\ACI\Process\State($slug !== '' ? $slug : 'AclTest', '1');
               echo 'OK';
            }
         }
         catch (RuntimeException $Exception) {
            echo $Exception->getMessage();
         }
         PHP);

         $probe = static function (string $dir, string $slug, string $mode = 'state') use ($root, $child): string {
            $command = escapeshellarg(PHP_BINARY)
               . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
               . ' ' . escapeshellarg($child)
               . ' ' . escapeshellarg($dir)
               . ' ' . escapeshellarg($root)
               . ' ' . escapeshellarg($slug)
               . ' ' . escapeshellarg($mode)
               . ' 2>&1';

            return trim((string) shell_exec($command));
         };

         try {
            // @ 5a0. Truly fresh kit where BOOTGLY_STORAGE_DIR does not exist yet
            mkdir("{$base}/fresh-kit", 0755, true);
            $freshStorage = "{$base}/fresh-kit/storage";
            $freshMountedResult = $probe($freshStorage, 'FreshApp');
            $freshStorageStat = @lstat($freshStorage);
            $freshPidsStat = @lstat("{$freshStorage}/pids");

            mkdir("{$base}/fresh-unmounted", 0755, true);
            $freshUnmountedStorage = "{$base}/fresh-unmounted/storage";
            $freshUnmountedResult = $probe($freshUnmountedStorage, '');
            $freshUnmountedStorageStat = @lstat($freshUnmountedStorage);
            $freshUnmountedPidsStat = @lstat("{$freshUnmountedStorage}/pids");

            yield assert(
               assertion: $freshMountedResult === 'OK'
                  && is_array($freshStorageStat) && (((int) $freshStorageStat['mode'] & 07777) === 0755)
                  && is_array($freshPidsStat) && (((int) $freshPidsStat['mode'] & 07777) === 0755)
                  && is_dir("{$freshStorage}/projects") === false
                  && $freshUnmountedResult === 'OK'
                  && is_array($freshUnmountedStorageStat) && (((int) $freshUnmountedStorageStat['mode'] & 07777) === 0755)
                  && is_array($freshUnmountedPidsStat) && (((int) $freshUnmountedPidsStat['mode'] & 07777) === 0755),
               description: "fresh kit without pre-created storage/ creates global storage/pids/ for both mounted and unmounted State (mounted={$freshMountedResult}, unmounted={$freshUnmountedResult})"
            );

            // @ 5a. Sticky 1775 kit storage: accepted for Session\Handlers\File and global State
            //   (while keeping storage/pids strictly non-group/world-writable 0755)
            mkdir("{$base}/acl", 0755, true);
            chmod("{$base}/acl", 01775);
            $mountedResult = $probe("{$base}/acl", 'AclApp');
            $sessionResult = $probe("{$base}/acl", 'AclApp', 'session');
            $unmountedResult = $probe("{$base}/acl", '');
            $aclProjectsStat = @lstat("{$base}/acl/projects");
            $aclProjectStat = @lstat("{$base}/acl/projects/AclApp");
            $aclPidsStat = @lstat("{$base}/acl/pids");

            yield assert(
               assertion: $mountedResult === 'OK'
                  && $sessionResult === 'OK'
                  && is_array($aclProjectsStat) && (((int) $aclProjectsStat['mode'] & 07777) === 01775)
                  && is_array($aclProjectStat) && (((int) $aclProjectStat['mode'] & 0022) === 0)
                  && is_array($aclPidsStat) && (((int) $aclPidsStat['mode'] & 07777) === 0755)
                  && $unmountedResult === 'OK',
               description: "sticky 1775 kit storage is accepted by Session\\Handlers\\File and global State with non-writable pids/ 0755 (mounted={$mountedResult}, session={$sessionResult}, unmounted={$unmountedResult})"
            );

            // @ 5a2. Non-sticky 0775 kit storage/ and legacy storage/projects/ are both refused
            mkdir("{$base}/nonsticky", 0755, true);
            chmod("{$base}/nonsticky", 0775);
            $nonStickyStorageResult = $probe("{$base}/nonsticky", 'NonStickyApp', 'discover');
            mkdir("{$base}/nonsticky-proj/projects", 0755, true);
            chmod("{$base}/nonsticky-proj/projects", 0775);
            $nonStickyProjectsResult = $probe("{$base}/nonsticky-proj", 'NonStickyApp', 'discover');

            yield assert(
               assertion: str_contains($nonStickyStorageResult, "group/world-writable without sticky bit (0775): {$base}/nonsticky")
                  && is_dir("{$base}/nonsticky/projects") === false
                  && str_contains($nonStickyProjectsResult, "group/world-writable without sticky bit (0775): {$base}/nonsticky-proj/projects"),
               description: "legacy discovery State refuses non-sticky 0775 storage/ and storage/projects/ without creating subdirs (storage={$nonStickyStorageResult}, projects={$nonStickyProjectsResult})"
            );

            // @ 5b. Symlinked kit storage/ is still refused when mounted
            mkdir("{$base}/real", 0755);
            symlink("{$base}/real", "{$base}/symstorage");
            $symResult = $probe("{$base}/symstorage", 'SymApp');
            yield assert(
               assertion: str_contains($symResult, "symbolic link: {$base}/symstorage"),
               description: "mounted State still refuses symlinked kit storage ({$symResult})"
            );

            // @ 5c. Symlinked project root is refused in legacy discovery
            mkdir("{$base}/symproj/projects", 0755, true);
            symlink("{$base}/real", "{$base}/symproj/projects/BadApp");
            $symProjResult = $probe("{$base}/symproj", 'BadApp', 'discover');
            yield assert(
               assertion: str_contains($symProjResult, "symbolic link: {$base}/symproj/projects/BadApp"),
               description: "legacy discovery State refuses symlinked project root ({$symProjResult})"
            );

            // @ 5d. World-writable kit storage/ and legacy storage/projects/ (0777 and sticky 01777) are refused
            mkdir("{$base}/world/projects", 0755, true);
            chmod("{$base}/world", 0777);
            $worldResult = $probe("{$base}/world", 'WorldApp', 'discover');

            mkdir("{$base}/world-sticky", 0755, true);
            chmod("{$base}/world-sticky", 01777);
            $worldStickyStorage = $probe("{$base}/world-sticky", 'WorldStickyApp', 'discover');

            mkdir("{$base}/world-sticky-proj/projects", 0755, true);
            chmod("{$base}/world-sticky-proj/projects", 01777);
            $worldStickyProjects = $probe("{$base}/world-sticky-proj", 'WorldStickyApp', 'discover');

            yield assert(
               assertion: str_contains($worldResult, "world-writable (0777): {$base}/world")
                  && str_contains($worldStickyStorage, "world-writable (01777): {$base}/world-sticky")
                  && is_dir("{$base}/world-sticky/projects") === false
                  && str_contains($worldStickyProjects, "world-writable (01777): {$base}/world-sticky-proj/projects")
                  && is_dir("{$base}/world-sticky-proj/projects/WorldStickyApp") === false,
               description: "legacy discovery State refuses world-writable storage/ and storage/projects/ even when sticky (0777={$worldResult}, 01777-storage={$worldStickyStorage}, 01777-projects={$worldStickyProjects})"
            );

            // @ 5d2. Global State (discover: false) refuses non-sticky 0775, 0777, and sticky 01777 kit storage/
            mkdir("{$base}/global-0775", 0755, true);
            chmod("{$base}/global-0775", 0775);
            $global0775 = $probe("{$base}/global-0775", '');

            mkdir("{$base}/global-0777", 0755, true);
            chmod("{$base}/global-0777", 0777);
            $global0777 = $probe("{$base}/global-0777", '');

            mkdir("{$base}/global-1777", 0755, true);
            chmod("{$base}/global-1777", 01777);
            $global1777 = $probe("{$base}/global-1777", '');

            yield assert(
               assertion: str_contains($global0775, "group-writable without sticky bit (0775; chmod +t {$base}/global-0775 (1775) or chmod g-w {$base}/global-0775)")
                  && is_dir("{$base}/global-0775/pids") === false
                  && str_contains($global0777, "world-writable (0777; chmod go-w {$base}/global-0777)")
                  && is_dir("{$base}/global-0777/pids") === false
                  && str_contains($global1777, "world-writable (01777; chmod o-w {$base}/global-1777)")
                  && is_dir("{$base}/global-1777/pids") === false,
               description: "global State (discover: false) refuses non-sticky 0775, 0777, and sticky 01777 kit storage/ without creating pids/ (0775={$global0775}, 0777={$global0777}, 01777={$global1777})"
            );

            // @ 5e. Group-writable legacy project root (0775) is refused
            mkdir("{$base}/badproj/projects/OpenApp/pids", 0755, true);
            chmod("{$base}/badproj", 01775);
            chmod("{$base}/badproj/projects", 01775);
            chmod("{$base}/badproj/projects/OpenApp", 0775);
            $openProjResult = $probe("{$base}/badproj", 'OpenApp', 'discover');
            yield assert(
               assertion: str_contains($openProjResult, "group/world-writable (0775): {$base}/badproj/projects/OpenApp"),
               description: "legacy discovery State refuses group-writable project root ({$openProjResult})"
            );

            // @ 5f. Group-writable legacy project pids/ (0775) is refused for non-root
            if (posix_geteuid() !== 0) {
               mkdir("{$base}/badpids/projects/App/pids", 0755, true);
               chmod("{$base}/badpids/projects/App", 0700);
               chmod("{$base}/badpids/projects/App/pids", 0775);
               $openPidsResult = $probe("{$base}/badpids", 'App', 'discover');
               yield assert(
                  assertion: str_contains($openPidsResult, "group/world-writable (0775): {$base}/badpids/projects/App/pids"),
                  description: "legacy discovery State refuses group-writable project pids/ ({$openPidsResult})"
               );
            }

            // @ 5g. discover:true mode never mutates pids/ mode or ownership (even as UID 0)
            mkdir("{$base}/disc/projects/DiscApp/pids", 0755, true);
            chmod("{$base}/disc/projects/DiscApp", 0755);
            chmod("{$base}/disc/projects/DiscApp/pids", 0775);
            $discResult = $probe("{$base}/disc", 'DiscApp', 'discover');
            $discStat = @lstat("{$base}/disc/projects/DiscApp/pids");
            $discMode = is_array($discStat) ? ((int) $discStat['mode'] & 07777) : -1;

            $rootDiscoverUnmutated = true;
            $rootDiscoverDetail = 'unshare-skipped';
            $canUnshare = trim((string) shell_exec('unshare --user --map-root-user true >/dev/null 2>&1 && echo yes')) === 'yes';
            if ($canUnshare) {
               $rootCmd = 'unshare --user --map-root-user '
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
                  . ' ' . escapeshellarg($child)
                  . ' ' . escapeshellarg("{$base}/disc")
                  . ' ' . escapeshellarg($root)
                  . ' ' . escapeshellarg('DiscApp')
                  . ' ' . escapeshellarg('discover')
                  . ' 2>&1';
               $rootDiscOut = trim((string) shell_exec($rootCmd));
               clearstatcache(true, "{$base}/disc/projects/DiscApp/pids");
               $afterRootStat = @lstat("{$base}/disc/projects/DiscApp/pids");
               $afterRootMode = is_array($afterRootStat) ? ((int) $afterRootStat['mode'] & 07777) : -1;
               $rootDiscoverUnmutated = str_contains($rootDiscOut, 'group/world-writable (0775)')
                  && $afterRootMode === 0775;
               $rootDiscoverDetail = "out={$rootDiscOut}, mode=" . decoct($afterRootMode);
            }

            yield assert(
               assertion: str_contains($discResult, 'group/world-writable (0775)')
                  && $discMode === 0775
                  && $rootDiscoverUnmutated === true,
               description: "State in discover:true mode never mutates pids/ mode or ownership (result={$discResult}, mode=" . decoct($discMode) . ", root={$rootDiscoverDetail})"
            );

            // @ 5g2. discover:false under UID 0 DOES reclaim 0775 global pids/ back to 0755 without changing getcwd()
            if ($canUnshare || posix_geteuid() === 0) {
               mkdir("{$base}/reclaim/pids", 0755, true);
               chmod("{$base}/reclaim", 0755);
               chmod("{$base}/reclaim/pids", 0775);
               $reclaimPrefix = posix_geteuid() === 0 ? '' : 'unshare --user --map-root-user ';
               $reclaimCmd = $reclaimPrefix
                  . escapeshellarg(PHP_BINARY)
                  . ' -d opcache.jit=0 -r ' . escapeshellarg('require $_SERVER["argv"][1];')
                  . ' ' . escapeshellarg($child)
                  . ' ' . escapeshellarg("{$base}/reclaim")
                  . ' ' . escapeshellarg($root)
                  . ' ' . escapeshellarg('ReclaimApp')
                  . ' ' . escapeshellarg('reclaim-global')
                  . ' 2>&1';
               $reclaimOut = trim((string) shell_exec($reclaimCmd));
               clearstatcache(true, "{$base}/reclaim/pids");
               $reclaimStat = @lstat("{$base}/reclaim/pids");
               $reclaimMode = is_array($reclaimStat) ? ((int) $reclaimStat['mode'] & 07777) : -1;

               yield assert(
                  assertion: $reclaimOut === 'OK' && $reclaimMode === 0755,
                  description: "discover:false under UID 0 reclaims 0775 global pids/ back to 0755 without changing getcwd() (out={$reclaimOut}, mode=" . decoct($reclaimMode) . ')'
               );
            }

            // @ 5h. Discovery-mode States::resolve() refuses lock()/save()/clean()/sweep() after pids/ or project ancestor is swapped to a symlink
            mkdir("{$base}/swap/storage", 0755, true);
            $swapOut = $probe("{$base}/swap/storage", 'SwapApp', 'swap-link');
            $swapData = json_decode($swapOut, true);
            yield assert(
               assertion: is_array($swapData)
                  && ($swapData['lockRefused'] ?? false) === true
                  && ($swapData['saveRefused'] ?? false) === true
                  && ($swapData['victimLockAbsent'] ?? false) === true
                  && ($swapData['victimIntactA'] ?? false) === true
                  && ($swapData['acquired'] ?? false) === true
                  && ($swapData['hardlinked'] ?? false) === true
                  && ($swapData['cleanRefused'] ?? false) === true
                  && ($swapData['victimIntactB'] ?? false) === true
                  && ($swapData['sweepSymDirectZero'] ?? false) === true
                  && ($swapData['sweepSymResolvedZero'] ?? false) === true
                  && ($swapData['victimSiblingIntact'] ?? false) === true,
               description: "State refuses lock()/save()/clean()/sweep() when pids/ or project ancestor is swapped to a symlink without touching victim files ({$swapOut})"
            );

            // @ 5i. Foreign-owned project/ancestors refuse discovery-mode mutation and mounted owner validation
            $probeNs = static function (array $command): bool {
               if (function_exists('proc_open') === false) {
                  return false;
               }
               $Process = @proc_open(
                  $command,
                  [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                  $pipes
               );
               if (is_resource($Process) === false) {
                  return false;
               }
               $deadline = microtime(true) + 5;
               do {
                  $status = proc_get_status($Process);
                  if ($status['running'] === false) {
                     proc_close($Process);
                     return $status['exitcode'] === 0;
                  }
                  usleep(10000);
               }
               while (microtime(true) < $deadline);
               proc_terminate($Process, 9);
               proc_close($Process);
               return false;
            };

            $nsPrefix = null;
            $chownProbe = "{$base}/chown-probe";
            mkdir($chownProbe, 0755);
            if (posix_geteuid() === 0 && $probeNs(['sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])) {
               $nsPrefix = [];
            }
            elseif (
               posix_geteuid() !== 0
               && $canUnshare
               && $probeNs(['unshare', '--user', '--map-root-user', '--map-auto', 'sh', '-c', 'chown 1 "$0" && chown 0 "$0"', $chownProbe])
            ) {
               $nsPrefix = ['unshare', '--user', '--map-root-user', '--map-auto'];
            }
            @rmdir($chownProbe);

            if ($nsPrefix !== null) {
               $foreignStorage = "{$base}/foreign";
               $foreignProject = "{$foreignStorage}/projects/ForeignApp";
               mkdir("{$foreignProject}/pids", 0755, true);
               chmod($foreignStorage, 0755);
               chmod("{$foreignStorage}/projects", 0755);
               chmod($foreignProject, 0755);
               chmod("{$foreignProject}/pids", 0755);
               file_put_contents("{$foreignProject}/pids/ForeignApp.1.json", '{"master":99999,"workers":[],"started":1,"type":"CLI"}');
               touch("{$foreignProject}/pids/ForeignApp.1.lock");
               chmod("{$foreignProject}/pids/ForeignApp.1.lock", 0600);

               $runChowned = static function (string $target, string $slug, string $mode) use ($nsPrefix, $child, $foreignStorage, $root): string {
                  $Process = proc_open(
                     [
                        ...$nsPrefix,
                        'sh', '-c',
                        'chown -R 1 "$0" || exit 99; "$@"; status=$?; chown -R 0 "$0"; exit $status',
                        $target,
                        PHP_BINARY, '-d', 'opcache.jit=0', '-r', 'require $_SERVER["argv"][1];',
                        $child, $foreignStorage, $root, $slug, $mode,
                     ],
                     [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return '';
                  }
                  $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  proc_close($Process);
                  return trim($out);
               };

               $foreignDiscOut = $runChowned($foreignProject, 'ForeignApp', 'foreign-discover');
               $foreignDisc = json_decode($foreignDiscOut, true);
               $foreignProjectsOut = $runChowned("{$foreignStorage}/projects", 'ForeignApp', 'discover-save');

               // UID-0-owned pids/ with stale sibling under a UID-1-owned storage/projects ancestor:
               // discovery-mode sweep(0) must return 0 and preserve both sibling files
               $ancestorSweepStorage = "{$base}/foreign-ancestor-sweep";
               $ancestorSweepPids = "{$ancestorSweepStorage}/projects/SweepApp/pids";
               mkdir($ancestorSweepPids, 0755, true);
               chmod($ancestorSweepStorage, 0755);
               chmod("{$ancestorSweepStorage}/projects", 0755);
               chmod("{$ancestorSweepStorage}/projects/SweepApp", 0755);
               chmod($ancestorSweepPids, 0755);
               file_put_contents("{$ancestorSweepPids}/SweepApp.1.json", '{"master":99999,"workers":[],"started":1,"type":"CLI"}');
               touch("{$ancestorSweepPids}/SweepApp.1.lock");
               chmod("{$ancestorSweepPids}/SweepApp.1.lock", 0600);
               file_put_contents("{$ancestorSweepPids}/SweepApp.2.json", '{"master":88888,"workers":[],"started":1,"type":"CLI"}');
               touch("{$ancestorSweepPids}/SweepApp.2.lock");
               chmod("{$ancestorSweepPids}/SweepApp.2.lock", 0600);
               touch("{$ancestorSweepPids}/SweepApp.2.lock", time() - 600);
               touch("{$ancestorSweepPids}/SweepApp.2.json", time() - 600);

               $ancestorSweepOut = '';
               $Process = proc_open(
                  [
                     ...$nsPrefix,
                     'sh', '-c',
                     'chown 1 "$0" || exit 99; "$@"; status=$?; chown 0 "$0"; exit $status',
                     "{$ancestorSweepStorage}/projects",
                     PHP_BINARY, '-d', 'opcache.jit=0', '-r', 'require $_SERVER["argv"][1];',
                     $child, $ancestorSweepStorage, $root, 'SweepApp', 'foreign-ancestor-sweep',
                  ],
                  [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                  $ancestorPipes
               );
               if (is_resource($Process)) {
                  $ancestorSweepOut = trim((string) stream_get_contents($ancestorPipes[1]) . (string) stream_get_contents($ancestorPipes[2]));
                  fclose($ancestorPipes[1]);
                  fclose($ancestorPipes[2]);
                  proc_close($Process);
               }
               $ancestorSweep = json_decode($ancestorSweepOut, true);

               yield assert(
                  assertion: is_array($foreignDisc)
                     && ($foreignDisc['resolved'] ?? false) === true
                     && ($foreignDisc['readOk'] ?? false) === true
                     && ($foreignDisc['lockRefused'] ?? false) === true
                     && ($foreignDisc['saveRefused'] ?? false) === true
                     && ($foreignDisc['ownRefused'] ?? false) === true
                     && ($foreignDisc['sweepZero'] ?? false) === true
                     && str_contains($foreignProjectsOut, "owner 1 is not root: {$foreignStorage}/projects")
                     && is_array($ancestorSweep)
                     && ($ancestorSweep['resolved'] ?? false) === true
                     && ($ancestorSweep['swept'] ?? -1) === 0
                     && ($ancestorSweep['siblingLockIntact'] ?? false) === true
                     && ($ancestorSweep['siblingJsonIntact'] ?? false) === true,
                  description: "discovery-mode State reads foreign-owned project without mutating it, refuses sweep() under a foreign-owned storage/projects/ ancestor, and mounted State rejects foreign-owned storage/projects/ (disc={$foreignDiscOut}, projects={$foreignProjectsOut}, ancestorSweep={$ancestorSweepOut})"
               );

               // @ 5j. discover:false refuses foreign-owned sticky 01775 storage/,
               //   root reclaim refuses foreign-owned pids/ with a non-root entry,
               //   and open()/seal() refuse 0600 lock files with nlink > 1 or uid !== EUID
               $runShell = static function (string $script, string $target, string $storageArg, string $slug, string $mode) use ($nsPrefix, $child, $root): string {
                  $Process = proc_open(
                     [
                        ...$nsPrefix,
                        'sh', '-c', $script,
                        $target,
                        PHP_BINARY, '-d', 'opcache.jit=0', '-r', 'require $_SERVER["argv"][1];',
                        $child, $storageArg, $root, $slug, $mode,
                     ],
                     [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                     $pipes
                  );
                  if (is_resource($Process) === false) {
                     return '';
                  }
                  $out = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
                  fclose($pipes[1]);
                  fclose($pipes[2]);
                  proc_close($Process);
                  return trim($out);
               };

               $foreignSticky = "{$base}/foreign-sticky";
               mkdir($foreignSticky, 0755, true);
               chmod($foreignSticky, 01775);
               $foreignStickyOut = $runShell(
                  'chown 1 "$0" || exit 99; "$@"; status=$?; chown 0 "$0"; exit $status',
                  $foreignSticky,
                  $foreignSticky,
                  '',
                  'state'
               );
               $foreignStickyNoPids = is_dir("{$foreignSticky}/pids") === false;

               // Non-root non-sticky 0755 storage/ without pre-created pids/: prepare() must not create pids/ and protect() must refuse
               $foreignNonSticky = "{$base}/foreign-nonsticky";
               mkdir($foreignNonSticky, 0755, true);
               chmod($foreignNonSticky, 0755);
               $foreignNonStickyOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  $foreignNonSticky,
                  $foreignNonSticky,
                  '',
                  'state'
               );
               $foreignNonStickyNoPids = is_dir("{$foreignNonSticky}/pids") === false;

               $foreignReclaim = "{$base}/foreign-reclaim";
               $foreignReclaimPids = "{$foreignReclaim}/pids";
               mkdir($foreignReclaimPids, 0755, true);
               chmod($foreignReclaim, 0755);
               chmod($foreignReclaimPids, 0775);
               touch("{$foreignReclaimPids}/evil.lock");
               chmod("{$foreignReclaimPids}/evil.lock", 0600);
               $foreignReclaimOut = $runShell(
                  'chown -R 1 "$0" || exit 99; "$@"; status=$?; chown -R 0 "$0"; exit $status',
                  $foreignReclaimPids,
                  $foreignReclaim,
                  'ReclaimBad',
                  'reclaim-global'
               );

               // Non-root storage/ (1:1 0755) + pids/ (1:1 0755) with evil.lock (1:1 0600) is refused by storage/ ownership guard
               $foreignBoth = "{$base}/foreign-both";
               $foreignBothPids = "{$foreignBoth}/pids";
               mkdir($foreignBothPids, 0755, true);
               chmod($foreignBoth, 0755);
               chmod($foreignBothPids, 0755);
               touch("{$foreignBothPids}/evil.lock");
               chmod("{$foreignBothPids}/evil.lock", 0600);
               $foreignBothOut = $runShell(
                  'chown -R 1:1 "$0" || exit 99; "$@"; status=$?; chown -R 0:0 "$0"; exit $status',
                  $foreignBoth,
                  $foreignBoth,
                  'ReclaimBothBad',
                  'reclaim-global'
               );

               // Root-owned (uid 0) 0775 pids/ containing a uid 1 entry isolates the 0022 audit trigger
               $root0775 = "{$base}/root-0775-reclaim";
               $root0775Pids = "{$root0775}/pids";
               mkdir($root0775Pids, 0755, true);
               chmod($root0775, 0755);
               chmod($root0775Pids, 0775);
               $root0775Entry = "{$root0775Pids}/evil.lock";
               touch($root0775Entry);
               chmod($root0775Entry, 0600);
               $root0775Out = $runShell(
                  'chown 1 "$0" || exit 99; "$@"; status=$?; chown 0 "$0"; exit $status',
                  $root0775Entry,
                  $root0775,
                  'Root0775Bad',
                  'reclaim-global'
               );

               // Clean reclaim: foreign-owned (uid 1) 0775 pids/ containing only a root-owned (uid 0) entry
               $cleanReclaim = "{$base}/clean-reclaim";
               $cleanReclaimPids = "{$cleanReclaim}/pids";
               mkdir($cleanReclaimPids, 0755, true);
               chmod($cleanReclaim, 0755);
               chmod($cleanReclaimPids, 0775);
               touch("{$cleanReclaimPids}/root.lock");
               chmod("{$cleanReclaimPids}/root.lock", 0600);
               $cleanReclaimOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  $cleanReclaimPids,
                  $cleanReclaim,
                  'ReclaimClean',
                  'reclaim-stat'
               );
               $cleanReclaimData = json_decode($cleanReclaimOut, true);
               clearstatcache(true, "{$cleanReclaim}/.pids-reclaim");
               $cleanReclaimDirStat = @lstat("{$cleanReclaim}/.pids-reclaim");
               clearstatcache(true, "{$cleanReclaim}/.pids-reclaim/lock");
               $cleanReclaimLockStat = @lstat("{$cleanReclaim}/.pids-reclaim/lock");

               // Guard directory (.pids-reclaim) validation: symlink, regular file, foreign-owned 0700, widened root 0755 refused
               $symDirStorage = "{$base}/reclaim-dir-sym";
               mkdir("{$symDirStorage}/pids", 0755, true);
               chmod($symDirStorage, 0755);
               chmod("{$symDirStorage}/pids", 0775);
               mkdir("{$symDirStorage}/target", 0700);
               symlink("{$symDirStorage}/target", "{$symDirStorage}/.pids-reclaim");
               $symDirOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$symDirStorage}/pids",
                  $symDirStorage,
                  'ReclaimDirSym',
                  'reclaim-global'
               );

               $fileDirStorage = "{$base}/reclaim-dir-file";
               mkdir("{$fileDirStorage}/pids", 0755, true);
               chmod($fileDirStorage, 0755);
               chmod("{$fileDirStorage}/pids", 0775);
               touch("{$fileDirStorage}/.pids-reclaim");
               chmod("{$fileDirStorage}/.pids-reclaim", 0600);
               $fileDirOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$fileDirStorage}/pids",
                  $fileDirStorage,
                  'ReclaimDirFile',
                  'reclaim-global'
               );

               $foreignDirStorage = "{$base}/reclaim-dir-foreign";
               mkdir("{$foreignDirStorage}/pids", 0755, true);
               mkdir("{$foreignDirStorage}/.pids-reclaim", 0700);
               chmod($foreignDirStorage, 0755);
               chmod("{$foreignDirStorage}/pids", 0775);
               chmod("{$foreignDirStorage}/.pids-reclaim", 0700);
               $foreignDirOut = $runShell(
                  'chown 1 "$0/.pids-reclaim" && chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0 "$0/.pids-reclaim"; chown 0:0 "$0/pids"; exit $status',
                  $foreignDirStorage,
                  $foreignDirStorage,
                  'ReclaimDirForeign',
                  'reclaim-global'
               );

               $wideDirStorage = "{$base}/reclaim-dir-wide";
               mkdir("{$wideDirStorage}/pids", 0755, true);
               mkdir("{$wideDirStorage}/.pids-reclaim", 0755);
               chmod($wideDirStorage, 0755);
               chmod("{$wideDirStorage}/pids", 0775);
               chmod("{$wideDirStorage}/.pids-reclaim", 0755);
               $wideDirOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$wideDirStorage}/pids",
                  $wideDirStorage,
                  'ReclaimDirWide',
                  'reclaim-global'
               );

               // Lock file (.pids-reclaim/lock) validation: symlink, foreign-owned, hardlinked refused; root 0644 sealed to 0600
               $symLockStorage = "{$base}/reclaim-lock-sym";
               mkdir("{$symLockStorage}/pids", 0755, true);
               mkdir("{$symLockStorage}/.pids-reclaim", 0700);
               chmod($symLockStorage, 0755);
               chmod("{$symLockStorage}/pids", 0775);
               chmod("{$symLockStorage}/.pids-reclaim", 0700);
               file_put_contents("{$symLockStorage}/target", 't');
               symlink("{$symLockStorage}/target", "{$symLockStorage}/.pids-reclaim/lock");
               $symLockOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$symLockStorage}/pids",
                  $symLockStorage,
                  'ReclaimSym',
                  'reclaim-global'
               );

               $foreignLockStorage = "{$base}/reclaim-lock-foreign";
               mkdir("{$foreignLockStorage}/pids", 0755, true);
               mkdir("{$foreignLockStorage}/.pids-reclaim", 0700);
               chmod($foreignLockStorage, 0755);
               chmod("{$foreignLockStorage}/pids", 0775);
               chmod("{$foreignLockStorage}/.pids-reclaim", 0700);
               touch("{$foreignLockStorage}/.pids-reclaim/lock");
               chmod("{$foreignLockStorage}/.pids-reclaim/lock", 0600);
               $foreignReclaimLockOut = $runShell(
                  'chown 1 "$0/.pids-reclaim/lock" && chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0 "$0/.pids-reclaim/lock"; chown 0:0 "$0/pids"; exit $status',
                  $foreignLockStorage,
                  $foreignLockStorage,
                  'ReclaimForeignLock',
                  'reclaim-global'
               );

               $hardLockStorage = "{$base}/reclaim-lock-hard";
               mkdir("{$hardLockStorage}/pids", 0755, true);
               mkdir("{$hardLockStorage}/.pids-reclaim", 0700);
               chmod($hardLockStorage, 0755);
               chmod("{$hardLockStorage}/pids", 0775);
               chmod("{$hardLockStorage}/.pids-reclaim", 0700);
               touch("{$hardLockStorage}/.pids-reclaim/lock");
               chmod("{$hardLockStorage}/.pids-reclaim/lock", 0600);
               link("{$hardLockStorage}/.pids-reclaim/lock", "{$hardLockStorage}/.pids-reclaim/extra");
               $hardReclaimLockOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$hardLockStorage}/pids",
                  $hardLockStorage,
                  'ReclaimHardLock',
                  'reclaim-global'
               );

               $clampLockStorage = "{$base}/reclaim-lock-0644";
               mkdir("{$clampLockStorage}/pids", 0755, true);
               mkdir("{$clampLockStorage}/.pids-reclaim", 0700);
               chmod($clampLockStorage, 0755);
               chmod("{$clampLockStorage}/pids", 0775);
               chmod("{$clampLockStorage}/.pids-reclaim", 0700);
               touch("{$clampLockStorage}/.pids-reclaim/lock");
               chmod("{$clampLockStorage}/.pids-reclaim/lock", 0644);
               $clampLockOut = $runShell(
                  'chown 1:1 "$0" || exit 99; "$@"; status=$?; chown 0:0 "$0"; exit $status',
                  "{$clampLockStorage}/pids",
                  $clampLockStorage,
                  'ReclaimClamp',
                  'reclaim-stat'
               );
               $clampLockData = json_decode($clampLockOut, true);
               clearstatcache(true, "{$clampLockStorage}/.pids-reclaim/lock");
               $clampLockStat = @lstat("{$clampLockStorage}/.pids-reclaim/lock");

               // Sticky 01775 and sticky+setgid 03775 storage/: clean creates root 0700/02700 .pids-reclaim + 0600 lock; squats fail closed
               $stickyCleanStorage = "{$base}/sticky-reclaim-clean";
               mkdir("{$stickyCleanStorage}/pids", 0755, true);
               chmod($stickyCleanStorage, 01775);
               chmod("{$stickyCleanStorage}/pids", 0775);
               $stickyCleanOut = $runShell(
                  'chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0:0 "$0/pids"; exit $status',
                  $stickyCleanStorage,
                  $stickyCleanStorage,
                  'ReclaimStickyClean',
                  'reclaim-stat'
               );
               $stickyCleanData = json_decode($stickyCleanOut, true);

               $setgidStickyStorage = "{$base}/sticky-setgid-reclaim-clean";
               mkdir("{$setgidStickyStorage}/pids", 0755, true);
               chmod($setgidStickyStorage, 03775);
               chmod("{$setgidStickyStorage}/pids", 0775);
               $setgidStickyOut = $runShell(
                  'chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0:0 "$0/pids"; exit $status',
                  $setgidStickyStorage,
                  $setgidStickyStorage,
                  'ReclaimSetgidSticky',
                  'reclaim-stat'
               );
               $setgidStickyData = json_decode($setgidStickyOut, true);

               $stickyPlantedStorage = "{$base}/sticky-reclaim-planted";
               mkdir("{$stickyPlantedStorage}/pids", 0755, true);
               chmod($stickyPlantedStorage, 01775);
               chmod("{$stickyPlantedStorage}/pids", 0775);
               touch("{$stickyPlantedStorage}/.pids-reclaim");
               chmod("{$stickyPlantedStorage}/.pids-reclaim", 0644);
               $stickyPlantedOut = $runShell(
                  'chown 1 "$0/.pids-reclaim" && chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0 "$0/.pids-reclaim"; chown 0:0 "$0/pids"; exit $status',
                  $stickyPlantedStorage,
                  $stickyPlantedStorage,
                  'ReclaimStickyPlanted',
                  'reclaim-global'
               );

               $stickySymStorage = "{$base}/sticky-reclaim-sym";
               mkdir("{$stickySymStorage}/pids", 0755, true);
               chmod($stickySymStorage, 01775);
               chmod("{$stickySymStorage}/pids", 0775);
               file_put_contents("{$stickySymStorage}/target", 'keep-target');
               symlink("{$stickySymStorage}/target", "{$stickySymStorage}/.pids-reclaim");
               $stickySymOut = $runShell(
                  'chown 1:1 "$0/pids" || exit 99; "$@"; status=$?; chown 0:0 "$0/pids"; exit $status',
                  $stickySymStorage,
                  $stickySymStorage,
                  'ReclaimStickySym',
                  'reclaim-global'
               );
               $stickySymTargetIntact = @file_get_contents("{$stickySymStorage}/target") === 'keep-target';

               $wait01700Ok = true;
               $wait01700Out = 'pcntl-skipped';
               if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
                  $wait01700Storage = "{$base}/reclaim-wait-01700";
                  mkdir("{$wait01700Storage}/pids", 0755, true);
                  chmod($wait01700Storage, 0755);
                  chmod("{$wait01700Storage}/pids", 0775);
                  $wait01700Out = $runShell(
                     '"$@"',
                     $wait01700Storage,
                     $wait01700Storage,
                     'Wait01700',
                     'reclaim-wait-01700'
                  );
                  $wait01700Data = json_decode($wait01700Out, true);
                  $wait01700Ok = is_array($wait01700Data)
                     && ($wait01700Data['ok'] ?? false) === true
                     && ($wait01700Data['childExit'] ?? -1) === 0
                     && ($wait01700Data['saw01700'] ?? false) === true
                     && ($wait01700Data['startedBeforeRelease'] ?? false) === true
                     && ($wait01700Data['finishedAfterRelease'] ?? false) === true
                     && ($wait01700Data['uid'] ?? -1) === 0
                     && ($wait01700Data['gid'] ?? -1) === 0
                     && ($wait01700Data['mode'] ?? -1) === 0755;
               }

               // State::reclaim() contended + uncontended (discover:false and discover:true) under UID 0
               $reclaimLockProbeStorage = "{$base}/reclaim-lock-probe";
               mkdir("{$reclaimLockProbeStorage}/pids", 0755, true);
               chmod($reclaimLockProbeStorage, 0755);
               chmod("{$reclaimLockProbeStorage}/pids", 0755);
               touch("{$reclaimLockProbeStorage}/pids/ReclaimProbe.1.lock");
               chmod("{$reclaimLockProbeStorage}/pids/ReclaimProbe.1.lock", 0600);
               touch("{$reclaimLockProbeStorage}/pids/ReclaimContended.1.lock");
               chmod("{$reclaimLockProbeStorage}/pids/ReclaimContended.1.lock", 0600);
               $reclaimLockProbeOut = $runShell(
                  'chown 1:1 "$0/pids/ReclaimProbe.1.lock" "$0/pids/ReclaimContended.1.lock" || exit 99; "$@"; status=$?; chown -R 0:0 "$0"; exit $status',
                  $reclaimLockProbeStorage,
                  $reclaimLockProbeStorage,
                  '',
                  'reclaim-lock-probe'
               );
               $reclaimLockProbeData = json_decode($reclaimLockProbeOut, true);

               // Hardlinked delegated lock (nlink === 2, uid 1) is reclaimed and replaced with nlink === 1, 0:0 0600
               $hardlinkDelegated = "{$base}/reclaim-hardlink-delegated";
               mkdir("{$hardlinkDelegated}/pids", 0755, true);
               chmod($hardlinkDelegated, 0755);
               chmod("{$hardlinkDelegated}/pids", 0755);
               $hardlinkTarget = "{$hardlinkDelegated}/pids/HardDelegated.1.lock";
               $hardlinkExtra = "{$hardlinkDelegated}/pids/HardDelegated.1.extra";
               touch($hardlinkTarget);
               chmod($hardlinkTarget, 0600);
               link($hardlinkTarget, $hardlinkExtra);
               $hardlinkDelegatedOut = $runShell(
                  'chown 1:1 "$0/pids/HardDelegated.1.lock" || exit 99; "$@"; status=$?; chown -R 0:0 "$0"; exit $status',
                  $hardlinkDelegated,
                  $hardlinkDelegated,
                  '',
                  'reclaim-hardlink-probe'
               );
               $hardlinkDelegatedData = json_decode($hardlinkDelegatedOut, true);

               // Delegated entry: clean root-owned 0755 pids/ with a uid 1, 0600 .lock file is allowed
               $delegatedReclaim = "{$base}/delegated-reclaim";
               $delegatedReclaimPids = "{$delegatedReclaim}/pids";
               mkdir($delegatedReclaimPids, 0755, true);
               chmod($delegatedReclaim, 0755);
               chmod($delegatedReclaimPids, 0755);
               $delegatedEntry = "{$delegatedReclaimPids}/worker.lock";
               touch($delegatedEntry);
               chmod($delegatedEntry, 0600);
               $delegatedOut = $runShell(
                  'chown 1 "$0" || exit 99; "$@"; status=$?; chown 0 "$0"; exit $status',
                  $delegatedEntry,
                  $delegatedReclaim,
                  'ReclaimDelegated',
                  'reclaim-global'
               );

               // Persistent quarantine: root-owned 0755 pids/ with a root-owned 0600 .reclaim-quarantine marker refuses both calls
               $persistReclaim = "{$base}/persist-reclaim";
               $persistReclaimPids = "{$persistReclaim}/pids";
               mkdir($persistReclaimPids, 0755, true);
               chmod($persistReclaim, 0755);
               chmod($persistReclaimPids, 0755);
               $quarantineMarker = "{$persistReclaimPids}/.reclaim-quarantine";
               touch($quarantineMarker);
               chmod($quarantineMarker, 0600);
               $persistOut = $runShell(
                  '"$@"',
                  $quarantineMarker,
                  $persistReclaim,
                  'ReclaimPersist',
                  'reclaim-persist'
               );
               $persistData = json_decode($persistOut, true);

               // Discovery mode must also honor .reclaim-quarantine
               $persistDiscover = "{$base}/persist-discover";
               $persistDiscoverPids = "{$persistDiscover}/projects/DiscQ/pids";
               mkdir($persistDiscoverPids, 0755, true);
               chmod($persistDiscover, 0755);
               chmod("{$persistDiscover}/projects", 0755);
               chmod("{$persistDiscover}/projects/DiscQ", 0755);
               chmod($persistDiscoverPids, 0755);
               touch("{$persistDiscoverPids}/.reclaim-quarantine");
               chmod("{$persistDiscoverPids}/.reclaim-quarantine", 0600);
               $persistDiscoverOut = $runShell(
                  '"$@"',
                  $persistDiscoverPids,
                  $persistDiscover,
                  'DiscQ',
                  'reclaim-discover'
               );

               // Sticky 01700 quarantine fallback refuses both non-discover and discovery modes without clearing 01000
               $stickyQuarantine = "{$base}/sticky-quarantine";
               $stickyQuarantinePids = "{$stickyQuarantine}/pids";
               $stickyQuarantineProjPids = "{$stickyQuarantine}/projects/StickyQ/pids";
               mkdir($stickyQuarantinePids, 0755, true);
               mkdir($stickyQuarantineProjPids, 0755, true);
               chmod($stickyQuarantine, 0755);
               chmod("{$stickyQuarantine}/projects", 0755);
               chmod("{$stickyQuarantine}/projects/StickyQ", 0755);
               chmod($stickyQuarantinePids, 01700);
               chmod($stickyQuarantineProjPids, 01700);
               $stickyQuarantineOut = $runShell(
                  '"$@"',
                  $stickyQuarantinePids,
                  $stickyQuarantine,
                  'StickyQ',
                  'reclaim-global'
               );
               $stickyQuarantineDiscoverOut = $runShell(
                  '"$@"',
                  $stickyQuarantineProjPids,
                  $stickyQuarantine,
                  'StickyQ',
                  'reclaim-discover'
               );
               clearstatcache(true, $stickyQuarantinePids);
               $stickyQuarantineStat = @lstat($stickyQuarantinePids);
               $stickyQuarantineMode = is_array($stickyQuarantineStat) ? ((int) $stickyQuarantineStat['mode'] & 07777) : -1;
               chmod($stickyQuarantinePids, 0755);
               chmod($stickyQuarantineProjPids, 0755);

               $lockGuardStorage = "{$base}/lock-guards/storage";
               mkdir("{$lockGuardStorage}/pids", 0755, true);
               chmod("{$base}/lock-guards", 0755);
               chmod($lockGuardStorage, 0755);
               chmod("{$lockGuardStorage}/pids", 0755);
               $foreignLockFile = "{$base}/lock-guards/ForeignUidLock.1.lock";
               touch($foreignLockFile);
               chmod($foreignLockFile, 0600);
               $foreign0644File = "{$base}/lock-guards/ForeignSeal0644.1.lock";
               touch($foreign0644File);
               chmod($foreign0644File, 0644);
               $lockGuardsOut = $runShell(
                  'chown 1 "$0" "$(dirname "$0")/ForeignSeal0644.1.lock" || exit 99; "$@"; status=$?; chown 0 "$0" "$(dirname "$0")/ForeignSeal0644.1.lock"; exit $status',
                  $foreignLockFile,
                  $lockGuardStorage,
                  '',
                  'lock-guards'
               );
               $lockGuards = json_decode($lockGuardsOut, true);

               yield assert(
                  assertion: str_contains($foreignStickyOut, "owner 1 is not root: {$foreignSticky}")
                     && $foreignStickyNoPids === true
                     && str_contains($foreignNonStickyOut, "owner 1 is not root: {$foreignNonSticky}")
                     && $foreignNonStickyNoPids === true
                     && str_contains($foreignReclaimOut, 'contains non-root entry before reclaim')
                     && str_contains($foreignBothOut, "owner 1 is not root: {$foreignBoth}")
                     && str_contains($root0775Out, 'contains non-root entry before reclaim')
                     && is_array($cleanReclaimData)
                     && ($cleanReclaimData['ok'] ?? false) === true
                     && ($cleanReclaimData['cwdSame'] ?? false) === true
                     && ($cleanReclaimData['uid'] ?? -1) === 0
                     && ($cleanReclaimData['gid'] ?? -1) === 0
                     && ($cleanReclaimData['mode'] ?? -1) === 0755
                     && $delegatedOut === 'OK'
                     && is_array($persistData)
                     && str_contains((string) ($persistData['first'] ?? ''), 'quarantined after failed reclaim')
                     && str_contains((string) ($persistData['second'] ?? ''), 'quarantined after failed reclaim')
                     && str_contains($persistDiscoverOut, 'quarantined after failed reclaim')
                     && str_contains($stickyQuarantineOut, 'quarantined after failed reclaim')
                     && str_contains($stickyQuarantineDiscoverOut, 'quarantined after failed reclaim')
                     && $stickyQuarantineMode === 01700
                     && is_array($lockGuards)
                     && ($lockGuards['linked'] ?? false) === true
                     && ($lockGuards['hardOpenRefused'] ?? false) === true
                     && ($lockGuards['hardSealRefused'] ?? false) === true
                     && ($lockGuards['foreignOpenRefused'] ?? false) === true
                     && ($lockGuards['foreignSealRefused'] ?? false) === true
                     && ($lockGuards['swapRegRefused'] ?? false) === true
                     && ($lockGuards['swapRegMode'] ?? -1) === 0644
                     && ($lockGuards['swapSymRefused'] ?? false) === true
                     && ($lockGuards['swapSymMode'] ?? -1) === 0644
                     && ($lockGuards['swapForeignRefused'] ?? false) === true
                     && ($lockGuards['swapForeignMode'] ?? -1) === 0644,
                  description: "discover:false refuses foreign-owned sticky 01775 and non-sticky 0755 storage/ (without creating pids/), root reclaim enforces before audit and clean 0:0 0755 reclaim, allows delegated uid 1 files in clean root:root 0755 pids/, refuses .reclaim-quarantine persistently, and open()/seal() refuse nlink > 1, uid !== EUID, or swapped 0644 lock paths (sticky={$foreignStickyOut}, nonSticky={$foreignNonStickyOut}, reclaim={$foreignReclaimOut}, both={$foreignBothOut}, root0775={$root0775Out}, clean={$cleanReclaimOut}, delegated={$delegatedOut}, persist={$persistOut}, lockGuards={$lockGuardsOut})"
               );

               yield assert(
                  assertion: is_array($cleanReclaimDirStat)
                     && is_link("{$cleanReclaim}/.pids-reclaim") === false
                     && ((int) $cleanReclaimDirStat['mode'] & 0170000) === 0040000
                     && (int) $cleanReclaimDirStat['uid'] === posix_geteuid()
                     && ((int) $cleanReclaimDirStat['mode'] & 05777) === 0700
                     && is_array($cleanReclaimLockStat)
                     && is_link("{$cleanReclaim}/.pids-reclaim/lock") === false
                     && (int) $cleanReclaimLockStat['uid'] === posix_geteuid()
                     && (int) $cleanReclaimLockStat['gid'] === posix_getegid()
                     && ((int) $cleanReclaimLockStat['mode'] & 07777) === 0600
                     && str_contains($symDirOut, 'cannot serialize reclaim (symbolic link)')
                     && str_contains($fileDirOut, 'cannot serialize reclaim')
                     && str_contains($foreignDirOut, 'cannot serialize reclaim')
                     && str_contains($wideDirOut, 'cannot serialize reclaim')
                     && str_contains($symLockOut, 'cannot serialize reclaim (symbolic link)')
                     && str_contains($foreignReclaimLockOut, 'cannot lock reclaim sibling')
                     && str_contains($hardReclaimLockOut, 'cannot lock reclaim sibling')
                     && is_array($clampLockData)
                     && ($clampLockData['ok'] ?? false) === true
                     && ($clampLockData['dirIsLink'] ?? true) === false
                     && ($clampLockData['dirUid'] ?? -1) === 0
                     && ($clampLockData['dirMask5777'] ?? -1) === 0700
                     && ($clampLockData['lockIsLink'] ?? true) === false
                     && ($clampLockData['lockUid'] ?? -1) === 0
                     && ($clampLockData['lockMode'] ?? -1) === 0600
                     && is_array($clampLockStat)
                     && (int) $clampLockStat['uid'] === posix_geteuid()
                     && ((int) $clampLockStat['mode'] & 07777) === 0600
                     && is_array($stickyCleanData)
                     && ($stickyCleanData['ok'] ?? false) === true
                     && ($stickyCleanData['uid'] ?? -1) === 0
                     && ($stickyCleanData['gid'] ?? -1) === 0
                     && ($stickyCleanData['mode'] ?? -1) === 0755
                     && ($stickyCleanData['dirIsLink'] ?? true) === false
                     && ($stickyCleanData['dirUid'] ?? -1) === 0
                     && ($stickyCleanData['dirMask5777'] ?? -1) === 0700
                     && ($stickyCleanData['lockIsLink'] ?? true) === false
                     && ($stickyCleanData['lockUid'] ?? -1) === 0
                     && ($stickyCleanData['lockGid'] ?? -1) === 0
                     && ($stickyCleanData['lockMode'] ?? -1) === 0600
                     && is_array($setgidStickyData)
                     && ($setgidStickyData['ok'] ?? false) === true
                     && ($setgidStickyData['uid'] ?? -1) === 0
                     && ($setgidStickyData['gid'] ?? -1) === 0
                     && ($setgidStickyData['mode'] ?? -1) === 0755
                     && ($setgidStickyData['dirUid'] ?? -1) === 0
                     && ($setgidStickyData['dirMask5777'] ?? -1) === 0700
                     && ($setgidStickyData['lockUid'] ?? -1) === 0
                     && ($setgidStickyData['lockMode'] ?? -1) === 0600
                     && str_contains($stickyPlantedOut, 'cannot serialize reclaim')
                     && str_contains($stickySymOut, 'cannot serialize reclaim (symbolic link)')
                     && $stickySymTargetIntact === true
                     && $wait01700Ok === true,
                  description: "legacy reclaim creates/validates root 0700 .pids-reclaim/ + 0600 lock on 0755, 01775, and 03775 storage/, seals permissive root lock inside 0700 dir, refuses rogue .pids-reclaim or lock squats, and waits for concurrent 01700 reclaim holders (symDir={$symDirOut}, fileDir={$fileDirOut}, foreignDir={$foreignDirOut}, wideDir={$wideDirOut}, symLock={$symLockOut}, foreignLock={$foreignReclaimLockOut}, hardLock={$hardReclaimLockOut}, clamp={$clampLockOut}, stickyClean={$stickyCleanOut}, setgidSticky={$setgidStickyOut}, stickyPlanted={$stickyPlantedOut}, stickySym={$stickySymOut}, wait01700={$wait01700Out})"
               );

               yield assert(
                  assertion: is_array($reclaimLockProbeData)
                     && ($reclaimLockProbeData['uncontendedLocked'] ?? false) === true
                     && ($reclaimLockProbeData['uncontendedHeld'] ?? false) === true
                     && ($reclaimLockProbeData['otherBlocked'] ?? false) === true
                     && ($reclaimLockProbeData['uncontendedRotated'] ?? false) === true
                     && ($reclaimLockProbeData['holderLocked'] ?? false) === true
                     && ($reclaimLockProbeData['contendedRefused'] ?? false) === true
                     && ($reclaimLockProbeData['unlockNbOk'] ?? false) === true
                     && ($reclaimLockProbeData['contendedUnchanged'] ?? false) === true
                     && ($reclaimLockProbeData['discoverLocked'] ?? false) === true
                     && ($reclaimLockProbeData['discoverHeld'] ?? false) === true
                     && ($reclaimLockProbeData['discoverRotated'] ?? false) === true
                     && is_array($hardlinkDelegatedData)
                     && ($hardlinkDelegatedData['beforeUid'] ?? -1) === 1
                     && ($hardlinkDelegatedData['beforeNlink'] ?? -1) === 2
                     && ($hardlinkDelegatedData['locked'] ?? false) === true
                     && ($hardlinkDelegatedData['held'] ?? false) === true
                     && ($hardlinkDelegatedData['replaced'] ?? false) === true,
                  description: "State::reclaim() rotates uncontended delegated locks (including discover:true and hardlinked nlink=2), refuses contended ones, and LOCK_UN | LOCK_NB never rotates ({$reclaimLockProbeOut}, hardlink={$hardlinkDelegatedOut})"
               );
            }
            else {
               yield (new Assertion(description: 'unshare --user --map-root-user --map-auto unavailable for foreign-ownership, reclaim-audit, and lock-guard probes'))->skip();
            }

            // @ 5k. State::sweep() reaps aged unlocked regular *.lock.reclaim-* temp files while keeping fresh, locked, and symlinked ones
            mkdir("{$base}/sweep-reclaim-temp/pids", 0755, true);
            chmod("{$base}/sweep-reclaim-temp", 0755);
            chmod("{$base}/sweep-reclaim-temp/pids", 0755);
            $sweepTempOut = $probe("{$base}/sweep-reclaim-temp", '', 'sweep-reclaim-temp');
            $sweepTempData = json_decode($sweepTempOut, true);
            yield assert(
               assertion: is_array($sweepTempData)
                  && ($sweepTempData['swept'] ?? -1) === 1
                  && ($sweepTempData['agedGone'] ?? false) === true
                  && ($sweepTempData['freshKept'] ?? false) === true
                  && ($sweepTempData['lockedKept'] ?? false) === true
                  && ($sweepTempData['symKept'] ?? false) === true
                  && ($sweepTempData['targetKept'] ?? false) === true,
               description: "State::sweep() reaps aged unlocked regular *.lock.reclaim-* files and skips fresh, locked, and symlinked ones ({$sweepTempOut})"
            );

            // @ 5l. Non-root post-flock() rotation retry and post-lock hardlink invalidation
            if (function_exists('pcntl_fork') && function_exists('pcntl_waitpid')) {
               mkdir("{$base}/lock-rotation-retry/pids", 0755, true);
               chmod("{$base}/lock-rotation-retry", 0755);
               chmod("{$base}/lock-rotation-retry/pids", 0755);
               $rotationOut = $probe("{$base}/lock-rotation-retry", '', 'lock-rotation-retry');
               $rotationData = json_decode($rotationOut, true);
               yield assert(
                  assertion: is_array($rotationData)
                     && ($rotationData['locked'] ?? false) === true
                     && ($rotationData['held'] ?? false) === true
                     && ($rotationData['childExit'] ?? -1) === 0
                     && ($rotationData['rotated'] ?? false) === true
                     && ($rotationData['probeBlocked'] ?? false) === true,
                  description: "State::lock(LOCK_EX) retries after post-flock() inode rotation and locks the live replacement inode ({$rotationOut})"
               );

               mkdir("{$base}/lock-mode-retry/pids", 0755, true);
               chmod("{$base}/lock-mode-retry", 0755);
               chmod("{$base}/lock-mode-retry/pids", 0755);
               $modeRetryOut = $probe("{$base}/lock-mode-retry", '', 'lock-mode-retry');
               $modeRetryData = json_decode($modeRetryOut, true);
               yield assert(
                  assertion: is_array($modeRetryData)
                     && ($modeRetryData['locked'] ?? false) === true
                     && ($modeRetryData['held'] ?? false) === true
                     && ($modeRetryData['childExit'] ?? -1) === 0
                     && ($modeRetryData['mode'] ?? -1) === 0600
                     && ($modeRetryData['authenticated'] ?? false) === true,
                  description: "State::lock(LOCK_EX) retries and re-seals to 0600 when a peer chmods the lock to 0644 before releasing flock() ({$modeRetryOut})"
               );
            }
            else {
               yield (new Assertion(description: 'pcntl unavailable for post-flock() rotation and mode-retry probes'))->skip();
            }

            mkdir("{$base}/lock-post-hardlink/pids", 0755, true);
            chmod("{$base}/lock-post-hardlink", 0755);
            chmod("{$base}/lock-post-hardlink/pids", 0755);
            $postHardlinkOut = $probe("{$base}/lock-post-hardlink", '', 'lock-post-hardlink');
            $postHardlinkData = json_decode($postHardlinkOut, true);
            yield assert(
               assertion: is_array($postHardlinkData)
                  && ($postHardlinkData['locked'] ?? false) === true
                  && ($postHardlinkData['linked'] ?? false) === true
                  && ($postHardlinkData['heldAfter'] ?? true) === false
                  && ($postHardlinkData['exportNull'] ?? false) === true
                  && ($postHardlinkData['cleanRefused'] ?? false) === true,
               description: "State invalidates held, export(), and clean() after post-lock hardlink raises nlink above 1 ({$postHardlinkOut})"
            );
         }
         finally {
            $purge($base);
         }
      }
      finally {
         Context::reset();
         if (is_resource($legacyLockHandle)) {
            @flock($legacyLockHandle, LOCK_UN);
            @fclose($legacyLockHandle);
         }
         $StateA?->clean();
         $StateB?->clean();
         $Legacy?->clean();
         foreach ([$StateA, $StateB] as $ActiveState) {
            if ($ActiveState !== null) {
               @unlink($ActiveState->pidFile);
               @unlink($ActiveState->pidLockFile);
               @unlink($ActiveState->commandFile);
            }
         }
         $purge("{$storage}/projects/{$slugA}");
         $purge("{$storage}/projects/{$slugB}");
         $purge("{$storage}/projects/{$legacyId}");
         $purge(dirname(rtrim($localRootA, '/')));
         @unlink("{$storage}/pids/{$legacyId}.8103.json");
         @unlink("{$storage}/pids/{$legacyId}.8103.command");
         @unlink("{$storage}/pids/{$legacyId}.8103.lock");
      }
   }
);
