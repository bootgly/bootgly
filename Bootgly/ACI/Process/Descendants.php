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


use const LOCK_EX;
use const LOCK_NB;
use const LOCK_SH;
use const SIGKILL;
use const SIGTERM;
use function closedir;
use function count;
use function ctype_digit;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function flock;
use function fopen;
use function fstat;
use function function_exists;
use function getmypid;
use function microtime;
use function opendir;
use function posix_getpgid;
use function posix_kill;
use function readdir;
use function readlink;
use function realpath;
use function strrpos;
use function substr;
use function usleep;
use RuntimeException;


/**
 * Every process that came from one start, whatever became of it since.
 *
 * A process group loses what calls `setsid()`, and a parent loses what outlives
 * the process between them. Neither closes a file: a start that opens the mark
 * in the new process (`$descriptor`, in the descriptors of `proc_open()`) finds
 * whatever still has it open, since a fork and an exec keep it.
 *
 * A search reads the whole `/proc`. When every descendant got the mark from the
 * one that this process opened (`open()`), they share its lock too, and the
 * kernel tells at once that none is left.
 *
 * It needs the `/proc` of this very process (Linux). Elsewhere, where `/proc` is
 * the one of another PID namespace, and for a process that closed the mark or
 * belongs to another user, nothing is found.
 */
class Descendants
{
   // * Config
   /**
    * The file whose open descriptor marks a descendant.
    */
   public private(set) string $mark;

   // * Data
   /**
    * The mark as this process has it open, from `open()` to `close()`: what it
    * starts meanwhile inherits it.
    *
    * @var null|resource
    */
   public private(set) mixed $Stream = null;

   // * Metadata
   /**
    * The file that was locked, by its device and inode, `''` for none.
    */
   private string $locked = '';
   /**
    * The process that made the mark, the only one that may end what has it: a
    * fork of it has the mark too, and would end the ones beside it.
    */
   private int $owner;
   /**
    * What a start gives `proc_open()` for the new process to have the mark open.
    *
    * @var array{0:string,1:string,2:string}
    */
   public array $descriptor {
      get => ['file', $this->mark, 'r'];
   }


   /**
    * @param string $mark Path of the file to create, in a directory of this process only.
    *
    * @throws RuntimeException When the mark cannot be created.
    */
   public function __construct (string $mark)
   {
      if (@file_put_contents($mark, '') === false) {
         throw new RuntimeException("Could not create the mark of a process start: {$mark}");
      }

      // * Config
      // ! The kernel names an open file by its canonical path
      $this->mark = realpath($mark) ?: $mark;

      // * Metadata
      $this->owner = (int) getmypid();
   }

   /**
    * Open the mark in this process, for all that it starts to inherit it, and
    * lock what they share. Only for a mark that no process gets by `$descriptor`:
    * the lock tells nothing of a process that opened the mark by itself.
    *
    * @return bool Whether it is open.
    */
   public function open (): bool
   {
      // ?:
      if ($this->Stream !== null) {
         return true;
      }

      $Stream = @fopen($this->mark, 'r');
      if ($Stream === false) {
         return false;
      }
      $this->Stream = $Stream;
      // ? A file system without locks: every search is a whole one
      if (@flock($Stream, LOCK_SH)) {
         $this->locked = self::identify($Stream);
      }

      // :
      return true;
   }

   /**
    * Close the mark in this process: from then on, only descendants have it.
    */
   public function close (): void
   {
      // ?
      if ($this->Stream === null) {
         return;
      }

      // ! Not unlocked: the lock is of all who share the open file
      @fclose($this->Stream);
      $this->Stream = null;
   }

   /**
    * Find the descendants that are alive, this process apart.
    *
    * @return list<int> Their process IDs.
    */
   public function find (): array
   {
      // ?: Nobody has it
      if ($this->check()) {
         return [];
      }

      $PIDs = [];
      $self = getmypid();
      // ? The `/proc` of another PID namespace: its numbers name other processes here
      if (@readlink('/proc/self') !== (string) $self) {
         return [];
      }
      // ! None is older than the process that started it
      $oldest = self::date('self');
      if ($oldest === null) {
         return [];
      }

      $Processes = @opendir('/proc');
      if ($Processes === false) {
         return [];
      }

      // @@
      while (($entry = readdir($Processes)) !== false) {
         if (ctype_digit($entry) === false || (int) $entry === $self) {
            continue;
         }
         if ((self::date($entry) ?? -1) < $oldest) {
            continue;
         }

         // ? Another user's, or gone meanwhile
         $Files = @opendir("/proc/{$entry}/fd");
         if ($Files === false) {
            continue;
         }
         while (($file = readdir($Files)) !== false) {
            // ! ` (deleted)` follows the path of a file that was removed
            $path = @readlink("/proc/{$entry}/fd/{$file}");
            if ($path === $this->mark || $path === "{$this->mark} (deleted)") {
               $PIDs[] = (int) $entry;
               break;
            }
         }
         closedir($Files);
      }
      closedir($Processes);

      // :
      return $PIDs;
   }

   /**
    * End the descendants that are alive, and the ones they start meanwhile: each
    * is asked to with a SIGTERM, and what is still there after that is killed.
    * Nothing happens in a fork of the process that made the mark.
    *
    * @param float $patience How many seconds they have to end by themselves, from
    *        the moment the first ones were asked.
    * @param int $group A process group that was asked already, `0` for none.
    *
    * @return int How many were asked, the ones of that group included.
    */
   public function end (float $patience = 2.0, int $group = 0): int
   {
      // ?
      if (function_exists('posix_kill') === false || getmypid() !== $this->owner) {
         return 0;
      }

      // ! Asked once: for many programs, a second SIGTERM means not to clean up
      $asked = [];
      $deadline = null;
      // @@
      while (($PIDs = $this->find()) !== []) {
         foreach ($PIDs as $PID) {
            if (isSet($asked[$PID])) {
               continue;
            }
            $asked[$PID] = true;
            if ($group === 0 || @posix_getpgid($PID) !== $group) {
               @posix_kill($PID, SIGTERM);
            }
         }

         // ! From here: a machine that paused during the search took no time from them
         $deadline ??= microtime(true) + $patience;
         // ?:
         if (microtime(true) >= $deadline) {
            $this->kill($patience);

            break;
         }

         // ! The next search costs more than all of these looks at the lock
         for ($look = 0; $look < 5 && $this->check() === false; $look++) {
            usleep(10_000);
         }
      }

      // :
      return count($asked);
   }

   /**
    * Kill the descendants that are alive, and the ones they start meanwhile.
    * Nothing happens in a fork of the process that made the mark.
    *
    * @param float $patience How many seconds to wait until none is left: a
    *        SIGKILL returns before its target released what it held.
    *
    * @return int How many were found alive.
    */
   public function kill (float $patience = 0.5): int
   {
      // ?
      if (function_exists('posix_kill') === false || getmypid() !== $this->owner) {
         return 0;
      }

      $killed = [];
      $deadline = microtime(true) + $patience;
      // @@
      while (($PIDs = $this->find()) !== []) {
         foreach ($PIDs as $PID) {
            @posix_kill($PID, SIGKILL);
            $killed[$PID] = true;
         }
         if (microtime(true) >= $deadline) {
            break;
         }
         usleep(2_000);
      }

      // :
      return count($killed);
   }

   /**
    * Check whether the lock tells that no descendant is left.
    *
    * @return bool `false` when one is, or when only a search can tell.
    */
   private function check (): bool
   {
      // ? It was never locked, or this process has it too
      if ($this->locked === '' || $this->Stream !== null) {
         return false;
      }

      // ? The mark was removed, or another file is in its place
      $Stream = @fopen($this->mark, 'r');
      if ($Stream === false) {
         return false;
      }
      $free = self::identify($Stream) === $this->locked && @flock($Stream, LOCK_EX | LOCK_NB);
      fclose($Stream);

      // :
      return $free;
   }

   /**
    * Identify an open file, whatever its path became.
    *
    * @param resource $Stream
    */
   private static function identify (mixed $Stream): string
   {
      $state = fstat($Stream);

      // :
      return $state === false ? '' : "{$state['dev']}:{$state['ino']}";
   }

   /**
    * Date the start of a process, in clock ticks since the machine booted.
    *
    * @param string $process A process ID, or `self`.
    *
    * @return null|int `null` when it is gone, or there is no `/proc`.
    */
   private static function date (string $process): null|int
   {
      $status = @file_get_contents("/proc/{$process}/stat", false, null, 0, 1024);
      if ($status === false) {
         return null;
      }

      // ! The name of the program is in parentheses and may hold anything: the
      //   fields are counted after it, and the start is the 22nd of them all
      $end = strrpos($status, ')');
      $fields = $end === false ? [] : explode(' ', substr($status, $end + 2));

      // :
      return isSet($fields[19]) ? (int) $fields[19] : null;
   }
}
