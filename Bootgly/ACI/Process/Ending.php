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


use const DEBUG_BACKTRACE_IGNORE_ARGS;
use const PHP_OUTPUT_HANDLER_FINAL;
use function count;
use function debug_backtrace;
use function getmypid;
use function ob_end_flush;
use function ob_get_level;
use function ob_start;
use function register_shutdown_function;
use function spl_object_id;
use Closure;
use LogicException;


/**
 * The end of this process, seen from inside it.
 *
 * PHP runs the shutdown functions before it destroys what a static or a global
 * still holds, so none of them can tell whether a destructor will throw or exit.
 * It flushes the output buffers after the last destructor: a report that comes
 * from a buffer knows, and it comes after a fatal error too, which skips both.
 *
 * Nothing is reported when a signal kills the process, when what ended it had
 * closed every output buffer just before, or when it went over the memory limit
 * at that point: PHP drops the buffers then.
 */
final class Ending
{
   /**
    * How many times the last shutdown function goes to the end of the queue
    * again: each one lets the functions that the others registered meanwhile run.
    */
   private const int PASSES = 8;

   // * Data
   /** @var Closure(bool): void */
   private Closure $Report;

   // * Metadata
   /** The process that is observed: a fork of it has all of this too, and its buffer says nothing */
   private static int $owner = 0;
   /** The one that waits for the destructors: the objects are destroyed in the order of their creation */
   private static null|self $Sentinel = null;
   /** Whether the last shutdown function ran */
   private static bool $queued = false;
   /** Whether every destructor returned */
   private static bool $destroyed = false;
   /** Whether the buffer that reports is there */
   private static bool $armed = false;
   /** How many output buffers there were with it */
   private static int $level = 0;
   /** Whether this is a sentinel created after every other object of the process */
   private bool $last;


   /**
    * @param Closure(bool): void $Report
    */
   private function __construct (Closure $Report, bool $last = false)
   {
      // * Data
      $this->Report = $Report;

      // * Metadata
      $this->last = $last;
   }
   public function __destruct ()
   {
      // ? The one that the last sentinel left
      if (self::$destroyed) {
         return;
      }

      // ? What ran until here may have closed every buffer
      self::arm($this->Report);

      // ! PHP numbers its objects in order by now, and destroys them in it too
      $Sentinel = new self($this->Report, last: true);
      // ? The number after this one: a destructor created no object since, so none is left
      if ($this->last && spl_object_id($Sentinel) === spl_object_id($this) + 1) {
         // ! PHP ends the buffers above the one that reports first, and the handler of one may exit
         while (ob_get_level() > self::$level && @ob_end_flush());
         self::$destroyed = true;
      }
      self::$Sentinel = $Sentinel;
   }

   /**
    * Report how this process ended, once nothing of the program is left to run.
    * To be called from a shutdown function, once.
    *
    * @param Closure(bool): void $Report Receives `true` when every shutdown
    *        function and every destructor returned, `false` when one of them threw
    *        or exited, or when a fatal error skipped the others. Shutdown functions
    *        that are registered by one another more than `PASSES` levels deep are
    *        not told apart. It cannot print to the output (`STDOUT` and `STDERR`
    *        are still open, unless the program closed them), and may exit to change
    *        the status of the process. A fork of this process reports nothing.
    *
    * @throws LogicException When something else observes it already.
    */
   public static function observe (Closure $Report): void
   {
      $owner = (int) getmypid();
      // ? A process ends once
      if (self::$Sentinel !== null && self::$owner === $owner) {
         throw new LogicException('The end of this process is observed already.');
      }

      // ! In a fork that observes its own end: the ones of its parent say nothing here
      self::$Sentinel = null;
      self::$owner = $owner;
      self::$queued = false;
      self::$destroyed = false;
      // ! From now on: a fatal error skips the other functions and every destructor
      self::$armed = false;
      self::arm($Report);
      self::$Sentinel = new self($Report);

      self::queue($Report, self::PASSES);
   }

   /**
    * Queue the last shutdown function: it runs after all that were registered,
    * and gives way to the ones that they register.
    *
    * @param Closure(bool): void $Report
    */
   private static function queue (Closure $Report, int $passes): void
   {
      register_shutdown_function(static function () use ($Report, $passes): void {
         self::arm($Report);
         if ($passes > 0) {
            self::queue($Report, $passes - 1);

            return;
         }
         self::$queued = true;
      });
   }

   /**
    * Open the buffer that reports, unless it is there.
    *
    * @param Closure(bool): void $Report
    */
   private static function arm (Closure $Report): void
   {
      // ?
      if (self::$armed) {
         return;
      }
      self::$armed = true;

      // ! It holds nothing back, and may be closed like any other: a program that
      //   closes every buffer would never end, or fail, at one that refuses it
      ob_start(static function (string $output, int $phase) use ($Report): string {
         // ? Another process, or not the end of the buffer
         if (getmypid() !== self::$owner || ($phase & PHP_OUTPUT_HANDLER_FINAL) === 0) {
            return $output;
         }
         self::$armed = false;

         // ? Something called for it: only PHP itself, at the end, has no caller
         if (count(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)) > 1) {
            return $output;
         }

         $Report(self::$queued && self::$destroyed);

         return $output;
      }, 1);
      self::$level = ob_get_level();
   }
}
