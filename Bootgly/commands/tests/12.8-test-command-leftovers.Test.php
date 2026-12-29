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


use const FILE_IGNORE_NEW_LINES;
use const PHP_BINARY;
use const SIGKILL;
use function array_filter;
use function array_map;
use function assert;
use function basename;
use function explode;
use function file;
use function file_get_contents;
use function function_exists;
use function glob;
use function is_dir;
use function is_file;
use function json_encode;
use function microtime;
use function mkdir;
use function posix_kill;
use function preg_match;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function str_contains;
use function substr;
use function trim;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A serial run ends what its suites left, whatever they left and however it ends:
 * after everything of theirs had its turn, before the verdict, with no effect on
 * the verdict nor on the status, and with nothing done to a process of another.
 */
return new Test(
   description: 'test: a serial run ends every process its suites left, after their own shutdown and before the verdict',

   test: function () {
      if (is_dir('/proc/self/fd') === false || function_exists('pcntl_fork') === false || function_exists('posix_kill') === false) {
         yield (new Assertion(description: 'what a serial run leaves: no /proc here to find it'))->skip();

         return;
      }

      $directory = Temporaries::reserve('test-leftovers');
      $left = [];
      $Stranger = null;

      try {
         ['state' => $state, 'run' => $run] = (require __DIR__ . '/fixtures/retry_kit.php')($directory);
         // ! A temporary directory of its own: what the run keeps there is all of it
         mkdir("{$directory}/tmp", 0o700);
         $environment = ['TMPDIR' => "{$directory}/tmp"];

         // ! One that ended and that its new parent did not reap yet is no longer alive
         $live = static fn (int $PID): bool => $PID > 0
            && preg_match('/\) [^ZX] /', (string) @file_get_contents("/proc/{$PID}/stat")) === 1;

         // ! It is of nobody that runs here, and has the program and the arguments of what a suite leaves
         $null = ['file', '/dev/null', 'r+'];
         mkdir("{$directory}/stranger", 0o700);
         $Stranger = proc_open([PHP_BINARY, "{$directory}/left.php", "{$directory}/stranger", 'child'], [$null, $null, $null], $pipes);

         // @@ However the run ends: what is left of it, how it was ended, and what the run says
         $all = ['child', 'heed', 'server', 'fork'];
         $polite = ['ended-heed', 'ended-server'];
         foreach ([
            'a run that passed' => [[], ['Two' => ['leave']], 0, 'PASSED', $all, $polite],
            'one suite alone' => [['2'], ['Two' => ['leave']], 0, 'PASSED', $all, $polite],
            'a run that failed' => [[], ['Two' => ['leave'], 'Two/3' => ['fail']], 1, 'FAILED', $all, $polite],
            'a run stopped by --fail-fast' => [['--fail-fast'], ['Two' => ['leave'], 'Two/3' => ['fail']], 1, 'FAILED', $all, $polite],
            'a run that a case ended' => [[], ['Two' => ['leave'], 'Three' => ['exit']], 1, 'INCOMPLETE', $all, $polite],
            'a run that a fatal error ended' => [[], ['Two' => ['leave'], 'Three' => ['fatal']], 1, 'INCOMPLETE', $all, $polite],
            'a run that ended badly after its last suite' => [[], ['Two' => ['leave'], 'Three' => ['late']], 1, 'FAILED', $all, $polite],
            'a process that ignores the request' => [
               [], ['Two' => ['leave-deaf']], 0, 'PASSED', ['child', 'heed', 'server', 'deaf', 'fork'], $polite,
            ],
            // ? A handler gets the errors that are suppressed too, and the search and the cleanup are made of them
            'a run whose suite left an error handler that throws' => [[], ['Two' => ['leave-thrower']], 0, 'PASSED', $all, $polite],
            // ? With its process as the master of a server, whose handler starts a worker again: a case
            //   that ends the run leaves the handler there
            'a worker of the process of the run' => [[], ['Two' => ['master']], 0, 'PASSED', ['worker'], []],
            'a worker of a process that a case ended' => [[], ['Two' => ['master'], 'Two/3' => ['exit']], 1, 'INCOMPLETE', ['worker'], []],
            // ? Its suite ends the server itself, and has an object that needs a child until its destructor ran
            'a suite that cleans up' => [[], ['Two' => ['mine']], 0, 'PASSED', ['child', 'heed', 'server'], $polite],
         ] as $what => [$arguments, $plan, $code, $verdict, $kinds, $ended]) {
            foreach ([true, false] as $agent) {
               // ? An agent has no document of a run that never got to its end
               $result = ['PASSED' => 'passed', 'FAILED' => 'failed', 'INCOMPLETE' => null][$verdict];
               $ran = $run($arguments, $plan, agent: $agent, environment: $environment);

               $found = [];
               foreach (is_file("{$state}/left") ? (array) file("{$state}/left", FILE_IGNORE_NEW_LINES) : [] as $line) {
                  [$kind, $PID] = explode(' ', (string) $line);
                  $found[] = $kind;
                  $left[] = (int) $PID;
               }
               $alive = array_filter($left, $live);
               $byThemselves = array_map(basename(...), glob("{$state}/ended-*") ?: []);
               $order = is_file("{$state}/mine") ? file_get_contents("{$state}/mine") : 'in order';
               $marks = glob("{$directory}/tmp/*/*") ?: [];

               yield assert(
                  assertion: $alive === [] && $found === $kinds && $byThemselves === $ended && $order === 'in order' && $marks === []
                     && $ran['exit'] === $code
                     && ($agent
                        ? ($ran['document']['result'] ?? null) === $result
                        : str_contains($ran['stderr'], "[test] {$verdict} — ")
                     ),
                  description: "{$what}: " . substr((string) json_encode([
                     'agent' => $agent, 'exit' => $ran['exit'], 'alive' => $alive, 'found' => $found, 'ended' => $byThemselves,
                     'order' => $order, 'marks' => $marks, 'result' => $ran['document']['result'] ?? null, 'stderr' => trim($ran['stderr']),
                  ]), 0, 1_200)
               );
               $left = $alive;
            }
         }

         // ? Only one that ignores the request takes all of the time it is given. Again when this one did:
         //   the machine may have paused
         for ($attempt = 0; $attempt < 5; $attempt++) {
            $started = microtime(true);
            $run([], ['Two' => ['leave']], agent: false, environment: $environment);
            $seconds = microtime(true) - $started;
            if ($seconds < 2.0) {
               break;
            }
         }
         yield assert(
            assertion: $seconds < 2.0,
            description: "a run waits no longer than what it ends does: {$seconds} s"
         );

         // ? A run inside a suite, in the same process, and a fork of it: neither owns what the suite left
         $nested = $run(['2'], ['Two' => ['nest-run']], agent: false, environment: $environment);
         $left = [(int) (explode(' ', trim((string) file_get_contents("{$state}/left")))[1] ?? 0)];
         $order = @file_get_contents("{$state}/mine");
         yield assert(
            assertion: $nested['exit'] === 0 && $order === 'in order' && $left[0] > 0 && $live($left[0]) === false,
            description: "a run inside a suite ends nothing of the run around it, which ends it then: {$order} {$nested['exit']} {$nested['stderr']} {$nested['stdout']}"
         );
         $left = [];

         yield assert(
            assertion: proc_get_status($Stranger)['running'],
            description: 'a process that no suite started is still there'
         );
      }
      finally {
         // ? A red leg leaves the processes it is about
         foreach ($left as $PID) {
            if ($PID > 1) {
               @posix_kill($PID, SIGKILL);
            }
         }
         if ($Stranger !== null && $Stranger !== false) {
            proc_terminate($Stranger, SIGKILL);
            proc_close($Stranger);
         }
         remove_recursively($directory);
      }
   }
);
