<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Process;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Process::check() verifies live PIDs, EPERM, zombies, reaped PIDs and process groups',
   skip: function_exists('pcntl_fork') === false || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      // # Non-positive PIDs are always rejected; current process and PID 1 are alive
      $zero = Process::check(0);
      $negative = Process::check(-1);
      $self = Process::check(posix_getpid());
      $init = Process::check(1);

      // # Zombie detection on Linux: child exits immediately and is NOT yet reaped
      $zombie = pcntl_fork();
      if ($zombie === 0) {
         exit(0);
      }
      $zombieAlive = false;
      $deadAlive = null;
      try {
         if (PHP_OS_FAMILY === 'Linux') {
            // Wait until kernel marks child as zombie (or up to 1s)
            $deadline = hrtime(true) + 1_000_000_000;
            while (hrtime(true) < $deadline) {
               $stat = @file_get_contents("/proc/{$zombie}/stat");
               if (is_string($stat) && str_contains($stat, ') Z')) {
                  break;
               }
               usleep(5_000);
            }
            $zombieAlive = Process::check($zombie);
         }
      }
      finally {
         pcntl_waitpid($zombie, $status);
      }
      $deadAlive = Process::check($zombie);

      // # Process group liveness (`group: true`)
      [$Near, $Far] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      $leader = pcntl_fork();
      if ($leader === 0) {
         fclose($Near);
         posix_setsid();
         fwrite($Far, '1');
         fclose($Far);
         // Sleep until killed by parent
         pcntl_exec('/bin/sh', ['-c', 'exec sleep 30']);
         exit(0);
      }
      fclose($Far);
      $groupLive = false;
      $groupDead = true;
      try {
         // Wait until child created its own session/process group
         fread($Near, 1);
         fclose($Near);
         $groupLive = Process::check($leader, group: true);
      }
      finally {
         posix_kill(-$leader, SIGKILL);
         pcntl_waitpid($leader, $leaderStatus);
      }
      $groupDead = Process::check($leader, group: true);

      // # Subprocess probe without ext-posix AND under open_basedir excluding /proc (R2-M3 & R2-M5)
      $openBaseOk = true;
      if (function_exists('proc_open')) {
         $probeDir = Temporaries::reserve('check-openbase');
         $openBase = BOOTGLY_ROOT_DIR . PATH_SEPARATOR . $probeDir;
         $ownerUID = function_exists('posix_geteuid') ? posix_geteuid() : (int) @fileowner($probeDir);
         $probeCode = <<<'PHP'
$_SERVER['SCRIPT_FILENAME'] = '';
require $argv[1];
$dir = $argv[2];
$uid = (int) $argv[3];
$checkSelf = Bootgly\ACI\Process::check(getmypid());
$sweepBase = "{$dir}/sweep-base";
$liveRoot = "{$sweepBase}/bootgly-tests-{$uid}";
mkdir($liveRoot, 0700, true);
chmod($liveRoot, 0700);
$liveEntry = "{$liveRoot}/" . getmypid() . '-live-00000000';
mkdir($liveEntry, 0700);
chmod($liveEntry, 0700);
$orphanEntry = "{$liveRoot}/0-orphan-00000000";
mkdir($orphanEntry, 0700);
chmod($orphanEntry, 0700);
$swept = Bootgly\ACI\Tests\Temporaries::sweep($sweepBase);
$liveKept = is_dir($liveEntry);
$orphanGone = is_dir($orphanEntry) === false;
$L1 = new Bootgly\ADI\Databases\SQL\Lock("{$dir}/m.lock");
$L2 = new Bootgly\ADI\Databases\SQL\Lock("{$dir}/m.lock");
$a1 = $L1->acquire();
$a2 = $L2->acquire();
$L1->release();
echo json_encode(['check' => $checkSelf, 'swept' => $swept, 'liveKept' => $liveKept, 'orphanGone' => $orphanGone, 'a1' => $a1, 'a2' => $a2]);
PHP;
         $pp = [];
         $pEnv = getenv();
         unset($pEnv['BOOTGLY_STORAGE_DIR']);
         $pProc = proc_open(
            [PHP_BINARY, '-n', '-d', 'disable_functions=posix_kill', '-d', "sys_temp_dir={$probeDir}", '-d', "open_basedir={$openBase}", '-r', $probeCode, BOOTGLY_ROOT_DIR . 'autoboot.php', $probeDir, (string) $ownerUID],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pp,
            $probeDir,
            $pEnv
         );
         if (is_resource($pProc)) {
            $pOut = trim((string) stream_get_contents($pp[1]));
            $pErr = trim((string) stream_get_contents($pp[2]));
            fclose($pp[1]);
            fclose($pp[2]);
            $pCode = proc_close($pProc);
            $decoded = json_decode($pOut, true);
            $openBaseOk = $pCode === 0
               && $pErr === ''
               && is_array($decoded)
               && ($decoded['check'] ?? null) === false
               && ($decoded['swept'] ?? null) === 1
               && ($decoded['liveKept'] ?? null) === true
               && ($decoded['orphanGone'] ?? null) === true
               && ($decoded['a1'] ?? null) === true
               && ($decoded['a2'] ?? null) === false;
         }
      }

      yield new Assertion(description: 'Process::check() handles non-positive PIDs, self, PID 1 (EPERM), zombies, reaped PIDs, groups and open_basedir fail-closed semantics')
         ->expect([
            'zero' => $zero,
            'negative' => $negative,
            'self' => $self,
            'init' => $init,
            'zombie' => $zombieAlive,
            'dead' => $deadAlive,
            'groupLive' => $groupLive,
            'groupDead' => $groupDead,
            'openBaseOk' => $openBaseOk,
         ], Op::Identical, [
            'zero' => false,
            'negative' => false,
            'self' => true,
            'init' => true,
            'zombie' => false,
            'dead' => false,
            'groupLive' => true,
            'groupDead' => false,
            'openBaseOk' => true,
         ])
         ->assert();
   }),
);
