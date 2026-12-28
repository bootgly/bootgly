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
use function is_string;
use function max;
use function mb_scrub;
use function opcache_invalidate;
use function pcntl_async_signals;
use function time;
use function trim;
use Closure;
use RuntimeException;
use Throwable;

use const Bootgly\CLI;
use Bootgly\ABI\Code\__String\Controls;
use Bootgly\ABI\Data\URI;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Schedule;
use Bootgly\ACI\Schedule\Events as ScheduleEvents;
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
            $next = isSet($Job->Cron)
               ? date($Job->Cron->subminute === true ? 'Y-m-d H:i:s' : 'Y-m-d H:i', $Job->Cron->advance(time()))
               : '-';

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
         if (trim($message) === '') {
            $message = $this->clean(URI::redact($Throwable::class));
         }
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
    * Run the schedule worker loop on `ACI\Events\Watcher` until
    * SIGTERM/SIGINT/SIGQUIT, waking at minute boundaries for 5-field schedules
    * or the earliest matching second for 6-field sub-minute schedules, and
    * reloading `schedule.php` live on SIGHUP/SIGUSR2.
    */
   private function work (Schedule $Schedule, string $file, null|Watcher $Loop = null): bool
   {
      $Output = CLI->Terminal->Output;
      $Loop ??= new Watcher();
      $Active = $Schedule;
      $failed = false;
      $expected = 0;
      $timerId = null;
      $generation = 0;
      /** @var array<int,int> $nextDue Cached next-due unix timestamp per job index. */
      $nextDue = [];

      /** @var Closure(Schedule,int,null|int,int):array{0:int,1:array<int,int>} $nextTick */
      $nextTick = static function (Schedule $Target, int $fiveFrom, null|int $sixFrom, int $gen) use (&$nextDue, &$generation): array {
         if ($Target->subminute === false) {
            return [$fiveFrom - ($fiveFrom % 60) + 60, []];
         }

         $earliest = null;
         $fallback = $sixFrom ?? $fiveFrom;
         /** @var array<int,int> $pending */
         $pending = [];
         foreach ($Target->Jobs as $index => $Job) {
            if ($gen !== $generation) {
               return [$fallback + 1, []];
            }
            if (isSet($Job->Cron) === false) {
               continue;
            }

            // ? Advance 5-field jobs from the expected boundary so slow sub-minute jobs
            //   crossing a minute boundary never skip a 5-field minute tick
            $from = $Job->Cron->subminute === true ? $fallback : $fiveFrom;
            $candidate = $nextDue[$index] ?? null;
            if ($candidate === null || $candidate <= $from) {
               $candidate = $Job->Cron->advance($from);
               if ($gen !== $generation) { // @phpstan-ignore notIdentical.alwaysFalse (an async reload signal during advance() increments $generation)
                  return [$fallback + 1, []];
               }
               $pending[$index] = $candidate;
            }

            if ($candidate > $from && ($earliest === null || $candidate < $earliest)) {
               $earliest = $candidate;
            }
         }

         return [$earliest ?? ($fallback + 1), $pending];
      };

      $step = static function (int $scheduledGen) use (&$Active, $Loop, &$step, &$expected, &$timerId, &$generation, &$nextDue, $nextTick): void {
         $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
         try {
            if ($Loop->loop === false || $scheduledGen !== $generation) {
               return;
            }
            $timerId = null;
            $Target = $Active;
            $stepExpected = $expected;
         }
         finally {
            if ($async !== null) {
               pcntl_async_signals($async);
            }
         }
         $now = max($stepExpected, (int) $Loop->Clock->now);

         $Target->tick($now);
         if ($Loop->loop === false || $scheduledGen !== $generation) { // @phpstan-ignore booleanOr.alwaysFalse, identical.alwaysFalse, notIdentical.alwaysFalse (a re-entrant signal during tick() can stop the loop or increment $generation)
            return;
         }

         $sixFrom = $Target->subminute === true
            ? max($now, (int) $Loop->Clock->now)
            : null;
         [$nextExpected, $pending] = $nextTick($Target, $now, $sixFrom, $scheduledGen);

         $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
         try {
            if ($Loop->loop === false || $scheduledGen !== $generation) { // @phpstan-ignore booleanOr.alwaysFalse, identical.alwaysFalse, notIdentical.alwaysFalse (an async signal during nextTick() can stop the loop or increment $generation)
               return;
            }

            foreach ($pending as $index => $candidate) {
               $nextDue[$index] = $candidate;
            }
            $expected = $nextExpected;
            if ($timerId !== null) { // @phpstan-ignore notIdentical.alwaysFalse (a re-entrant signal handler can arm $timerId)
               $Loop->cancel($timerId);
            }
            $timerId = $Loop->defer((float) $expected, static fn () => $step($scheduledGen));
         }
         finally {
            if ($async !== null) {
               pcntl_async_signals($async);
            }
         }
      };

      // ! Record job and lock failures on STDERR (Schedule emits Failed and
      //   swallows the Throwable so one broken job never kills the worker)
      $onFailed = function (Emission $Emission): void {
         $id = $Emission->payload[0] ?? null;
         $Throwable = $Emission->payload[1] ?? null;
         if (is_string($id) && $Throwable instanceof Throwable) {
            $safeId = Controls::escape(mb_scrub(URI::redact($id), 'UTF-8'));
            $this->report("schedule.job {$safeId}", $Throwable);
         }
      };
      Emitter::$Instance->listen(ScheduleEvents::Failed, $onFailed);

      try {
         // ! Graceful shutdown (SIGTERM/SIGINT/SIGQUIT) and live reload (SIGHUP/SIGUSR2)
         if (function_exists('pcntl_signal')) {
            $stop = static function () use ($Loop): void {
               $Loop->destroy();
            };
            $reload = function () use (&$Active, $Loop, &$step, &$expected, &$timerId, &$generation, &$nextDue, $nextTick, $file, $Output): void {
               try {
                  $loadGen = $generation;
                  $Loaded = $this->load($file);

                  $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
                  try {
                     if ($Loop->loop === false || $loadGen !== $generation) { // @phpstan-ignore notIdentical.alwaysFalse (an async reload signal during load() increments $generation)
                        return;
                     }

                     $Active = $Loaded;
                     $gen = ++$generation;
                     $nextDue = [];

                     // ! Re-arm immediately so 5-field <-> 6-field transitions take effect without waiting
                     if ($timerId !== null) {
                        $Loop->cancel($timerId);
                        $timerId = null;
                     }
                  }
                  finally {
                     if ($async !== null) {
                        pcntl_async_signals($async);
                     }
                  }
                  if ($Loop->loop === true) { // @phpstan-ignore identical.alwaysTrue (an async signal after restoring async signals can stop the loop)
                     $now = (int) $Loop->Clock->now;
                     [$nextExpected, $pending] = $nextTick($Loaded, $now, $now, $gen);

                     $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
                     try {
                        if ($Loop->loop === false || $gen !== $generation) { // @phpstan-ignore booleanOr.alwaysFalse, identical.alwaysFalse, notIdentical.alwaysFalse (an async signal during nextTick() can stop the loop or increment $generation)
                           return;
                        }

                        foreach ($pending as $index => $candidate) {
                           $nextDue[$index] = $candidate;
                        }
                        $expected = $nextExpected;
                        if ($timerId !== null) { // @phpstan-ignore notIdentical.alwaysFalse (a re-entrant signal handler can arm $timerId)
                           $Loop->cancel($timerId);
                        }
                        $timerId = $Loop->defer((float) $expected, static fn () => $step($gen));
                     }
                     finally {
                        if ($async !== null) {
                           pcntl_async_signals($async);
                        }
                     }
                  }

                  $count = count($Loaded->Jobs);
                  $Output->render("@#green:Schedule reloaded@; @#Black:({$count} job(s))@;" . PHP_EOL);
               }
               catch (Throwable $Throwable) {
                  $message = $this->clean(URI::redact($Throwable->getMessage()));
                  if (trim($message) === '') {
                     $message = $this->clean(URI::redact($Throwable::class));
                  }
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

         // @ Dynamic tick scheduling (minute boundary for 5-field; earliest second for 6-field)
         $async = function_exists('pcntl_async_signals') ? pcntl_async_signals(false) : null;
         try {
            if ($Loop->loop === true && $timerId === null) {
               $gen = $generation;
               $timerId = $Loop->defer($Loop->Clock->tick, static fn () => $step($gen));
            }
         }
         finally {
            if ($async !== null) {
               pcntl_async_signals($async);
            }
         }
         $Loop->loop();
      }
      catch (Throwable $Throwable) {
         $failed = true;
         $message = $this->clean(URI::redact($Throwable->getMessage()));
         if (trim($message) === '') {
            $message = $this->clean(URI::redact($Throwable::class));
         }
         $Output->render(PHP_EOL . "@#red:Schedule worker failed:@; {$message}" . PHP_EOL);
         $this->report('schedule.worker', $Throwable);
      }
      finally {
         Emitter::$Instance->forget(ScheduleEvents::Failed, $onFailed);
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
         $class = Controls::escape(mb_scrub(URI::redact($Throwable::class), 'UTF-8'));
         $message = Controls::escape(mb_scrub(URI::redact($Throwable->getMessage()), 'UTF-8'));
         $file = Controls::escape(mb_scrub(URI::redact($Throwable->getFile()), 'UTF-8'));
         $line = $Throwable->getLine();

         $detail = trim($message) === ''
            ? "{$class} in {$file}:{$line}"
            : "{$class}: {$message} in {$file}:{$line}";

         @fwrite(STDERR, "[{$origin}] {$detail}" . PHP_EOL);
      }
   }
}
