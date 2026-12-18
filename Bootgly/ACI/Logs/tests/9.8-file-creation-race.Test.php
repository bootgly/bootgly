<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A File sink that loses the creation race never creates a file through a dangling link.
 *
 * A missing log file is created under a temporary name and `link()`ed into
 * place. Whoever can write the log directory can make that `link()` fail — a
 * name already there, the temporary taken away or swapped for a directory —
 * then take the name away and plant a dangling link: a writer that went on
 * to create the file in place with `fopen()`'s `x` would create the link's
 * target, since PHP resolves the pathname before its O_EXCL. In each of
 * three phases one child flips the log name between absent and a dangling
 * link while another, on every temporary it sees, takes it away, swaps it for
 * a directory, or plants a second name beside it where a guessable probe
 * would look — one attack a phase, so none spoils another — while fresh
 * writers log, each its own process, so none has seen `link()` work in the
 * directory yet; the target must never appear.
 */
return new Test(
   description: 'File handler never creates a file through a dangling link planted while it loses the creation race',
   skip: function_exists('pcntl_fork') === false || function_exists('posix_kill') === false,
   test: function () {
      $dir = Temporaries::reserve('logs-creation-race');
      $logs = "$dir/logs";
      $path = "$logs/app.log";
      $victim = "$dir/victim";
      $target = "$victim/created";
      $stop = "$dir/stop";
      $parent = getmypid();
      $deadline = microtime(true) + 30.0;
      $Attackers = [];
      $Phases = [];
      $planted = 0;
      $created = false;
      mkdir($logs);
      mkdir($victim);
      // ! Empty the log directory between phases: names, links and swapped-in directories
      $empty = static function () use ($logs): void {
         foreach ((array) @scandir($logs) as $name) {
            if ($name !== '.' && $name !== '..') {
               @unlink("$logs/$name") || @rmdir("$logs/$name");
            }
         }
      };

      try {
         // @@ One attack on the temporary a phase, each with its attackers and
         //    seconds — the swap and the second name, the slowest to land from
         //    a directory scan, by three attackers at once
         foreach (['unlink' => [1, 1.0], 'swap' => [3, 2.5], 'beside' => [3, 1.5]] as $phase => [$count, $seconds]) {
            // ! The attackers, until stopped, orphaned or out of time: one flips the
            //   name between absent and a dangling link, the others take every
            //   creator's temporary away, swap it for a directory, or plant
            //   `<temporary>.link` beside it
            $Attackers = [];
            foreach (['plant', ...array_fill(0, $count, $phase)] as $role) {
               $attacker = pcntl_fork();
               if ($attacker === 0) {
                  while (file_exists($stop) === false && posix_getppid() === $parent && microtime(true) < $deadline) {
                     if ($role === 'plant') {
                        @unlink($path);
                        @symlink($target, $path);
                        continue;
                     }
                     foreach ((array) @scandir($logs) as $name) {
                        // ? A creator's temporary: `.app.log.` and 16 hexadecimal digits
                        if (strlen((string) $name) !== 25 || str_starts_with((string) $name, '.app.log.') === false) {
                           continue;
                        }
                        match ($role) {
                           'unlink' => @unlink("$logs/$name"),
                           'swap' => @unlink("$logs/$name") && @mkdir("$logs/$name"),
                           default => @touch("$logs/$name.link")
                        };
                     }
                  }
                  // ! Hard exit — no shutdown handlers, no inherited output flush
                  posix_kill(posix_getpid(), SIGKILL);
               }
               if ($attacker > 0) {
                  $Attackers[] = $attacker;
               }
            }

            // @@ Log from fresh writers until the target appears or the phase's budget runs out
            $writers = 0;
            $until = microtime(true) + $seconds;
            while (microtime(true) < $until) {
               $writer = pcntl_fork();
               if ($writer === -1) {
                  break;
               }
               if ($writer === 0) {
                  try {
                     $File = new File($path);
                     for ($record = 0; $record < 4; $record++) {
                        $File->handle(new Record(Levels::Info, 'race', "record-$record"));
                     }
                  }
                  catch (Throwable) {
                     // ? A writer that throws still exits hard, never into the runner
                  }
                  finally {
                     posix_kill(posix_getpid(), SIGKILL);
                  }
               }
               pcntl_waitpid($writer, $status);
               $writers++;
               clearstatcache();
               if (is_link($path) === true) {
                  $planted++;
               }
               if (file_exists($target) === true) {
                  $created = true;
                  break;
               }
            }

            // @ Stop this phase's attackers, then start the next one on an empty directory
            foreach ($Attackers as $attacker) {
               posix_kill($attacker, SIGKILL);
               pcntl_waitpid($attacker, $status);
            }
            $Phases[$phase] = count($Attackers) === $count + 1 ? $writers : 0;
            $Attackers = [];
            $empty();
            if ($created) {
               break;
            }
         }
      }
      finally {
         @touch($stop);
         foreach ($Attackers as $attacker) {
            posix_kill($attacker, SIGKILL);
            pcntl_waitpid($attacker, $status);
         }
         $empty();
         @unlink($target);
         @unlink($stop);
         @rmdir($logs);
         @rmdir($victim);
         @rmdir($dir);
      }

      $ran = json_encode($Phases);
      yield assert(
         assertion: $created || (count($Phases) === 3 && min($Phases) > 0 && $planted > 0),
         description: "every phase ran with all its attackers while fresh writers logged (writers per phase: $ran, the name seen as a link $planted times)"
      );
      yield assert(
         assertion: $created === false,
         description: 'a dangling link planted while the handler loses the creation race — or has its temporary taken away or swapped — never has its target created'
            . ($created ? " (created in the phases $ran)" : '')
      );
   }
);
