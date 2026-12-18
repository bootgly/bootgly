<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\commands;


use const BOOTGLY_PROJECT;
use const BOOTGLY_WORKING_DIR;
use const PHP_EOL;
use const SIGHUP;
use const SIGINT;
use const SIGQUIT;
use const SIGTERM;
use const SIGUSR2;
use const STDERR;
use function clearstatcache;
use function count;
use function date;
use function defined;
use function function_exists;
use function fwrite;
use function is_file;
use function is_resource;
use function max;
use function mb_scrub;
use function opcache_invalidate;
use function time;
use Closure;
use RuntimeException;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Schedule;
use Bootgly\CLI\Command;


/**
 * Cron-style job scheduler worker.
 *
 * - `bootgly schedule run`  — start the minute-aligned worker loop on `ACI\Events\Watcher`
 *                             (traps `SIGHUP`/`SIGUSR2` to live-reload `schedule.php`).
 * - `bootgly schedule list` — print registered jobs and their next run.
 *
 * Jobs are declared in `<project>/schedule.php`, which returns a
 * `Closure(Schedule $Schedule): void`.
 */
class ScheduleCommand extends Command
{
   // * Config
   public int $group = 1;

   public string $name = 'schedule';
   public string $description = 'Run cron-style scheduled jobs';


   public function run (array $arguments = [], array $options = []): bool
   {
      $Output = CLI->Terminal->Output;

      $action = $arguments[0] ?? null;

      // ? Worker loop
      if ($action === 'run') {
         $file = $this->resolve();
         $Schedule = $this->boot($file);

         // :
         return $Schedule !== null && $this->work($Schedule, $file);
      }

      // ? List registered jobs
      if ($action === 'list') {
         $file = $this->resolve();
         $Schedule = $this->boot($file);

         if ($Schedule === null) {
            return false;
         }

         // ? A scaffolded schedule.php starts with every example commented out
         if ($Schedule->Jobs === []) {
            $Output->render(
               '@#black:No jobs registered — declare them in schedule.php'
               . ' (`$Schedule->add(...)->repeat(...)`).@;' . PHP_EOL
            );

            return true;
         }

         foreach ($Schedule->Jobs as $Job) {
            $expression = isSet($Job->Cron) ? $Job->Cron->expression : '(no cadence)';
            $next = isSet($Job->Cron) ? date('Y-m-d H:i', $Job->Cron->advance(time())) : '-';

            $Output->render("@#cyan:{$Job->id}@;\t{$expression}\t@#Black:next: {$next}@;" . PHP_EOL);
         }

         // :
         return true;
      }

      // : Usage
      $Output->render('@.;@#green:Usage:@; bootgly schedule @#cyan:run@;|@#cyan:list@;@.;' . PHP_EOL);

      return true;
   }

   /**
    * Resolve the active `schedule.php` definition path from the booted project,
    * else the working directory.
    */
   private function resolve (): string
   {
      $base = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->path : BOOTGLY_WORKING_DIR;

      // :
      return "{$base}schedule.php";
   }

   /**
    * Build the Schedule from the definition file, reporting boot errors cleanly
    * and returning `null` (causing a non-zero exit) on failure.
    */
   private function boot (string $file): null|Schedule
   {
      $Output = CLI->Terminal->Output;

      // ?
      if (is_file($file) === false) {
         $Output->render("@.;@#red:No schedule file found at@; @#cyan:{$file}@;@.;" . PHP_EOL);

         return null;
      }

      try {
         // :
         return $this->load($file);
      }
      catch (Throwable $Throwable) {
         $message = $this->clean(URI::redact($Throwable->getMessage()));
         $Output->render("@.;@#red:Failed to load schedule:@; {$message}@.;" . PHP_EOL);
         $this->report('schedule.boot', $Throwable);

         return null;
      }
   }

   /**
    * Load (or reload) a fresh `Schedule` instance from `$file`.
    *
    * Clears stat/OPcache state before requiring so live edits on disk take
    * effect immediately on `SIGHUP`/`SIGUSR2`.
    *
    * @throws RuntimeException When the definition file is missing or does not return a `Closure`.
    */
   private function load (string $file): Schedule
   {
      clearstatcache(true, $file);
      if (is_file($file) === false) {
         throw new RuntimeException("No schedule file found at {$file}.");
      }

      if (function_exists('opcache_invalidate') === true) {
         @opcache_invalidate($file, true);
      }

      $definition = require $file;
      if (($definition instanceof Closure) === false) {
         throw new RuntimeException("Schedule file at {$file} must return a Closure.");
      }

      $Schedule = new Schedule();
      $definition($Schedule);

      // :
      return $Schedule;
   }

   /**
    * Run the minute-aligned worker loop on `ACI\Events\Watcher` until
    * SIGTERM/SIGINT/SIGQUIT, reloading `schedule.php` live on SIGHUP/SIGUSR2.
    */
   private function work (Schedule $Schedule, string $file, null|Watcher $Loop = null): bool
   {
      $Output = CLI->Terminal->Output;
      $Loop ??= new Watcher();
      $Active = $Schedule;
      $failed = false;

      try {
         // ! Graceful shutdown (SIGTERM/SIGINT/SIGQUIT) and live reload (SIGHUP/SIGUSR2)
         if (function_exists('pcntl_signal')) {
            $stop = static function () use ($Loop): void {
               $Loop->destroy();
            };
            $reload = function () use (&$Active, $file, $Output): void {
               try {
                  $Active = $this->load($file);
                  $count = count($Active->Jobs);
                  $Output->render("@#green:Schedule reloaded@; @#Black:({$count} job(s))@;" . PHP_EOL);
               }
               catch (Throwable $Throwable) {
                  $message = $this->clean(URI::redact($Throwable->getMessage()));
                  $Output->render(
                     "@#red:Schedule reload failed:@; {$message} @#Black:(keeping previous schedule)@;" . PHP_EOL
                  );
                  $this->report('schedule.reload', $Throwable);
               }
            };

            $Loop->trap(SIGTERM, $stop);
            $Loop->trap(SIGINT, $stop);
            $Loop->trap(SIGQUIT, $stop);
            $Loop->trap(SIGHUP, $reload);
            $Loop->trap(SIGUSR2, $reload);
         }

         $Output->render('@#green:Schedule worker started.@; @#Black:(Ctrl+C to stop)@;' . PHP_EOL);

         // ! Catch-up missed runs once on boot
         $Active->recover((int) $Loop->Clock->now);

         // @ One tick per wall-clock minute boundary (zero sleep() polling)
         $expected = 0;
         $step = static function () use (&$Active, $Loop, &$step, &$expected): void {
            $now = max($expected, (int) $Loop->Clock->now);

            $Active->tick($now);
            if ($Loop->loop === false) {
               return;
            }

            $expected = $now - ($now % 60) + 60;
            $Loop->defer((float) $expected, $step);
         };

         $Loop->defer($Loop->Clock->tick, $step);
         $Loop->loop();
      }
      catch (Throwable $Throwable) {
         $failed = true;
         $message = $this->clean(URI::redact($Throwable->getMessage()));
         $Output->render(PHP_EOL . "@#red:Schedule worker failed:@; {$message}" . PHP_EOL);
         $this->report('schedule.worker', $Throwable);
      }
      finally {
         $Loop->destroy();
      }

      if ($failed === true) {
         return false;
      }

      $Output->render(PHP_EOL . '@#yellow:Schedule worker stopped.@;' . PHP_EOL);

      // :
      return true;
   }

   /**
    * Write a sanitized, URI-redacted diagnostic line to STDERR.
    */
   private function report (string $origin, Throwable $Throwable): void
   {
      if (defined('STDERR') && is_resource(STDERR)) {
         $message = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
         @fwrite(STDERR, "[{$origin}] {$message}" . PHP_EOL);
      }
   }
}
