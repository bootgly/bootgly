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
use const SIGINT;
use const SIGQUIT;
use const SIGTERM;
use function date;
use function defined;
use function function_exists;
use function is_file;
use function max;
use function time;
use Closure;

use const Bootgly\CLI;
use Bootgly\ACI\Events\Watcher;
use Bootgly\ACI\Schedule;
use Bootgly\CLI\Command;


/**
 * Cron-style job scheduler worker.
 *
 * - `bootgly schedule run`  — start the minute-aligned worker loop on `ACI\Events\Watcher`.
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
         $Schedule = $this->boot();

         // :
         return $Schedule !== null && $this->work($Schedule);
      }

      // ? List registered jobs
      if ($action === 'list') {
         $Schedule = $this->boot();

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
    * Build the Schedule from the project's `schedule.php` definition file.
    */
   private function boot (): null|Schedule
   {
      $Output = CLI->Terminal->Output;

      // ! Resolve the definition file from the booted project, else the working dir
      $base = defined('BOOTGLY_PROJECT') ? BOOTGLY_PROJECT->path : BOOTGLY_WORKING_DIR;
      $file = "{$base}schedule.php";

      // ?
      if (is_file($file) === false) {
         $Output->render("@.;@#red:No schedule file found at@; @#cyan:{$file}@;@.;" . PHP_EOL);

         return null;
      }

      $definition = require $file;

      $Schedule = new Schedule();

      if ($definition instanceof Closure) {
         $definition($Schedule);
      }

      // :
      return $Schedule;
   }

   /**
    * Run the minute-aligned worker loop on `ACI\Events\Watcher` until SIGTERM/SIGINT/SIGQUIT.
    */
   private function work (Schedule $Schedule): bool
   {
      $Output = CLI->Terminal->Output;
      $Loop = new Watcher();

      try {
         // ! Graceful shutdown: destroy loop immediately on SIGTERM/SIGINT/SIGQUIT
         if (function_exists('pcntl_signal')) {
            $stop = static function () use ($Loop): void {
               $Loop->destroy();
            };

            $Loop->trap(SIGTERM, $stop);
            $Loop->trap(SIGINT, $stop);
            $Loop->trap(SIGQUIT, $stop);
         }

         $Output->render('@#green:Schedule worker started.@; @#Black:(Ctrl+C to stop)@;' . PHP_EOL);

         // ! Catch-up missed runs once on boot
         $Schedule->recover((int) $Loop->Clock->now);

         // @ One tick per wall-clock minute boundary (zero sleep() polling)
         $expected = 0;
         $step = static function () use ($Schedule, $Loop, &$step, &$expected): void {
            $now = max($expected, (int) $Loop->Clock->now);

            $Schedule->tick($now);
            if ($Loop->loop === false) {
               return;
            }

            $expected = $now - ($now % 60) + 60;
            $Loop->defer((float) $expected, $step);
         };

         $Loop->defer($Loop->Clock->tick, $step);
         $Loop->loop();
      }
      finally {
         $Loop->destroy();
      }

      $Output->render(PHP_EOL . '@#yellow:Schedule worker stopped.@;' . PHP_EOL);

      // :
      return true;
   }
}
