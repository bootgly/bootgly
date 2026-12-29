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


/**
 * `Signals->send()` reaches every child of the Process: the children that
 * serve a slot and the retirees still finishing their work
 * (`Children->retire()`). A retiree's delivery is best-effort — one that is
 * already gone never fails the dispatch — while a serving child that cannot
 * be reached still does. Retirees are signalled at once: the 0.1 s spacing
 * between serving children is never paid per retiree, so a fan-out never
 * holds the master's loop for them.
 */
return new Test(
   description: 'Process\Signals: send() reaches the serving children and the retirees; a gone retiree never fails it',
   skip: function_exists('pcntl_fork') === false || function_exists('posix_kill') === false,
   test: new Assertions(Case: function (): Generator {
      $Process = new Process('SignalsSendTest', (string) getmypid());
      // ! Outside the checkout: a directory the suites leave in storage/ changes
      //   its source state while other suites run (a benchmark rejects its round)
      $marks = Temporaries::reserve('signals-send');
      /** Wait until each of these shells has set its trap, within a hard deadline. */
      $Trapped = static function (array $PIDs) use ($marks): bool {
         $deadline = hrtime(true) + 10_000_000_000;
         foreach ($PIDs as $PID) {
            while (is_file("{$marks}/{$PID}.trapped") === false) {
               if (hrtime(true) > $deadline) {
                  return false;
               }
               usleep(5_000);
            }
         }

         return true;
      };

      // @ Two children that note every SIGUSR1 they receive
      $Process->fork(2, static function (Process $Worker, int $index) use ($marks): void {
         // ! Out without this runner's shutdown functions: a fresh image
         pcntl_exec('/bin/sh', ['-c', "trap 'echo x >> {$marks}/{$index}' USR1; : > {$marks}/\$\$.trapped; while :; do sleep 0.05; done"]);
      });
      $PIDs = $Process->Children->PIDs;
      // ! A SIGUSR1 that comes before the trap ends the child, unnoted
      $trapped = $Trapped($PIDs);

      // @ Slot 0 is retired: it keeps working, out of its slot
      $Process->Children->retire($PIDs[0]);
      $sent = $Process->Signals->send(SIGUSR1, master: false);
      /** How many SIGUSR1 a child noted. */
      $Noted = static function (int $index) use ($marks): int {
         $deadline = hrtime(true) + 10_000_000_000;
         do {
            clearstatcache();
            $count = substr_count((string) @file_get_contents("{$marks}/{$index}"), 'x');
            if ($count > 0) {
               return $count;
            }
            usleep(20_000);
         } while (hrtime(true) < $deadline);

         return 0;
      };
      $Reached = [
         'trapped' => $trapped,
         'sent' => $sent,
         'the serving child' => $Noted(1),
         'the retiree' => $Noted(0),
      ];

      // @ The retiree is gone (reaped by someone else, still listed)
      posix_kill($PIDs[0], SIGKILL);
      pcntl_waitpid($PIDs[0], $status);
      $Reached['a gone retiree never fails it'] = $Process->Signals->send(SIGUSR1, master: false);

      // @ A serving child that cannot be reached still fails it
      posix_kill($PIDs[1], SIGKILL);
      pcntl_waitpid($PIDs[1], $status);
      $Reached['a gone serving child fails it'] = $Process->Signals->send(SIGUSR1, master: false) === false;

      // @ Three retirees and no serving child: signalled at once
      $Retiring = new Process('SignalsSendTest', (string) getmypid());
      $Retiring->fork(3, static function (Process $Worker, int $index) use ($marks): void {
         // ! Out without this runner's shutdown functions: a fresh image
         pcntl_exec('/bin/sh', ['-c', "trap '' USR1; : > {$marks}/\$\$.trapped; while :; do sleep 0.05; done"]);
      });
      $Retired = $Retiring->Children->PIDs;
      $Spaced = ['trapped' => $Trapped($Retired), 'sent' => true];
      foreach ($Retired as $PID) {
         $Retiring->Children->retire($PID);
      }
      // ! The fastest of three: a stall of the host slows one down, a spacing
      //   slows down every one
      $elapsed = INF;
      for ($round = 0; $round < 3; $round++) {
         $started = hrtime(true);
         $Spaced['sent'] = $Retiring->Signals->send(SIGUSR1, master: false) && $Spaced['sent'];
         $elapsed = min($elapsed, (hrtime(true) - $started) / 1_000_000_000);
      }
      $Spaced['under 0.1 s'] = $elapsed < 0.1;
      foreach ($Retired as $PID) {
         posix_kill($PID, SIGKILL);
         pcntl_waitpid($PID, $status);
         $Retiring->Children->remove($PID);
      }
      $seconds = round($elapsed, 3);

      // ! Nothing left behind
      foreach ((array) glob("{$marks}/*") as $file) {
         @unlink((string) $file);
      }
      @rmdir($marks);

      yield new Assertion(description: 'send() reaches the serving children and the retirees')
         ->expect($Reached, Op::Identical, [
            'trapped' => true,
            'sent' => true,
            'the serving child' => 1,
            'the retiree' => 1,
            'a gone retiree never fails it' => true,
            'a gone serving child fails it' => true,
         ])
         ->assert();

      yield new Assertion(
         description: 'send() never spaces out the retirees',
         fallback: "The fastest of three sends took {$seconds} s",
      )
         ->expect($Spaced, Op::Identical, ['trapped' => true, 'sent' => true, 'under 0.1 s' => true])
         ->assert();
   }),
);
