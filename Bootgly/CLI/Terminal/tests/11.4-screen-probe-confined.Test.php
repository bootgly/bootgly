<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\Terminal;


use const BOOTGLY_ROOT_BASE;
use const BOOTGLY_ROOT_DIR;
use const PATH_SEPARATOR;
use const PHP_BINARY;
use function array_filter;
use function assert;
use function explode;
use function fclose;
use function feof;
use function fread;
use function getenv;
use function hrtime;
use function is_executable;
use function is_file;
use function is_resource;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function stream_select;
use function stream_set_blocking;
use function trim;
use function usleep;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'The CLI boots under an open_basedir that hides the tput binaries: they count as absent',
   test: function () {
      // ! A child that boots Bootgly confined to the repository and measures without COLUMNS/LINES
      $Environment = getenv();
      unset($Environment['COLUMNS'], $Environment['LINES'], $Environment['BOOTGLY_STORAGE_DIR']);
      $Environment['TERM'] = 'xterm-256color';
      $Process = proc_open(
         [
            PHP_BINARY,
            '-d', 'open_basedir=' . BOOTGLY_ROOT_BASE,
            '-r', 'require $_SERVER["argv"][1]; [$c, $l] = \Bootgly\CLI\Terminal\Screen::measure(); echo "booted {$c}x{$l}";',
            BOOTGLY_ROOT_DIR . 'autoboot.php',
         ],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $Pipes,
         BOOTGLY_ROOT_BASE,
         $Environment
      );
      assert(is_resource($Process));
      fclose($Pipes[0]);
      stream_set_blocking($Pipes[1], false);
      stream_set_blocking($Pipes[2], false);

      // @@ Read stdout and stderr until both end, 20 seconds at most
      $output = '';
      $deadline = hrtime(true) + 20_000_000_000;
      $Open = [$Pipes[1], $Pipes[2]];
      while ($Open !== [] && hrtime(true) < $deadline) {
         $Readable = $Open;
         $write = null;
         $except = null;
         if (@stream_select($Readable, $write, $except, 0, 200_000) < 1) {
            continue;
         }
         foreach ($Readable as $Pipe) {
            $output .= (string) fread($Pipe, 65_536);
            if (feof($Pipe)) {
               $Open = array_filter($Open, static fn ($Other): bool => $Other !== $Pipe);
            }
         }
      }
      if ($Open !== []) {
         proc_terminate($Process);
      }
      fclose($Pipes[1]);
      fclose($Pipes[2]);
      proc_close($Process);

      // @
      yield assert(
         assertion: trim($output) === 'booted 80x30',
         description: "Confined boot measures with the fallback geometry: {$output}"
      );

      // ! A child with disable_functions=proc_close inside a real controlling PTY skips the tput probe cleanly
      $python = null;
      foreach (['/usr/bin/python3', '/bin/python3', '/usr/local/bin/python3'] as $candidate) {
         if (@is_file($candidate) && @is_executable($candidate)) {
            $python = $candidate;
            break;
         }
      }
      if ($python === null) {
         foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $pathDir) {
            $candidate = "{$pathDir}/python3";
            if ($pathDir !== '' && @is_file($candidate) && @is_executable($candidate)) {
               $python = $candidate;
               break;
            }
         }
      }
      $hasTput = (@is_file('/usr/bin/tput') && @is_executable('/usr/bin/tput'))
         || (@is_file('/bin/tput') && @is_executable('/bin/tput'));
      if ($python === null || $hasTput === false) {
         yield (new Assertion(description: 'disable_functions=proc_close PTY leg: python3 or tput unavailable here'))->skip();

         return;
      }

      $ptyWrapper = <<<'PY'
import fcntl, os, pty, signal, struct, subprocess, sys, termios
master, slave = pty.openpty()
proc = None
stopping = False
def kill_group(sig):
   if proc is None:
      return
   try:
      os.killpg(proc.pid, sig)
   except ProcessLookupError:
      pass
def forward(_sig, _frame):
   global stopping
   stopping = True
try:
   signal.signal(signal.SIGTERM, forward)
   fcntl.ioctl(slave, termios.TIOCSWINSZ, struct.pack('HHHH', 40, 100, 0, 0))
   def attach():
      os.setsid()
      fcntl.ioctl(0, termios.TIOCSCTTY, 0)
   proc = subprocess.Popen(sys.argv[1:], stdin=slave, preexec_fn=attach)
   os.close(slave)
   slave = -1
   while not stopping:
      try:
         raise SystemExit(proc.wait(timeout=0.05))
      except subprocess.TimeoutExpired:
         pass
   kill_group(signal.SIGTERM)
   try:
      raise SystemExit(proc.wait(timeout=1.0))
   except subprocess.TimeoutExpired:
      kill_group(signal.SIGKILL)
      raise SystemExit(proc.wait())
finally:
   if proc is not None and proc.poll() is None:
      kill_group(signal.SIGKILL)
      proc.wait()
   if slave >= 0:
      os.close(slave)
   os.close(master)
PY;

      $DisabledPipes = [];
      $DisabledProcess = proc_open(
         [
            $python,
            '-c', $ptyWrapper,
            PHP_BINARY,
            '-d', 'disable_functions=proc_close',
            '-r', 'require $_SERVER["argv"][1]; [$c, $l] = \Bootgly\CLI\Terminal\Screen::measure(); echo "booted {$c}x{$l}";',
            BOOTGLY_ROOT_DIR . 'autoboot.php',
         ],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
         $DisabledPipes,
         BOOTGLY_ROOT_BASE,
         $Environment
      );
      assert(is_resource($DisabledProcess));
      fclose($DisabledPipes[0]);
      stream_set_blocking($DisabledPipes[1], false);
      stream_set_blocking($DisabledPipes[2], false);

      // @@ Read stdout and stderr separately until both end, 20 seconds at most
      $disabledStdout = '';
      $disabledStderr = '';
      $disabledDeadline = hrtime(true) + 20_000_000_000;
      $DisabledOpen = [$DisabledPipes[1], $DisabledPipes[2]];
      while ($DisabledOpen !== [] && hrtime(true) < $disabledDeadline) {
         $Readable = $DisabledOpen;
         $write = null;
         $except = null;
         if (@stream_select($Readable, $write, $except, 0, 200_000) < 1) {
            continue;
         }
         foreach ($Readable as $Pipe) {
            $chunk = (string) fread($Pipe, 65_536);
            if ($Pipe === $DisabledPipes[1]) {
               $disabledStdout .= $chunk;
            }
            else {
               $disabledStderr .= $chunk;
            }
            if (feof($Pipe)) {
               $DisabledOpen = array_filter($DisabledOpen, static fn ($Other): bool => $Other !== $Pipe);
            }
         }
      }
      if ($DisabledOpen !== []) {
         proc_terminate($DisabledProcess);
         $killDeadline = hrtime(true) + 1_500_000_000;
         while (($disabledStatus = proc_get_status($DisabledProcess))['running'] && hrtime(true) < $killDeadline) {
            usleep(20_000);
         }
         if ($disabledStatus['running']) {
            proc_terminate($DisabledProcess, 9);
         }
      }
      fclose($DisabledPipes[1]);
      fclose($DisabledPipes[2]);
      $disabledExit = proc_close($DisabledProcess);

      // @
      yield assert(
         assertion: $disabledExit === 0 && $disabledStderr === '' && trim($disabledStdout) === 'booted 80x30',
         description: "Boot with disable_functions=proc_close exits 0 with empty stderr and fallback geometry: exit={$disabledExit} out={$disabledStdout} err={$disabledStderr}"
      );
   }
);
