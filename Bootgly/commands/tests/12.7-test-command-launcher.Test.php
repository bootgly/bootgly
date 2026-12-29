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


use const SIG_IGN;
use const SIGCONT;
use const SIGHUP;
use const SIGINT;
use const SIGKILL;
use const SIGQUIT;
use const SIGSTOP;
use const SIGTERM;
use function array_column;
use function array_filter;
use function array_unique;
use function assert;
use function explode;
use function file_get_contents;
use function function_exists;
use function glob;
use function is_dir;
use function is_file;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function posix_kill;
use function preg_match;
use function proc_get_status;
use function str_contains;
use function stream_get_contents;
use function strlen;
use function substr;
use function trim;
use function usleep;
use Closure;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * The launcher an agent's run starts in: the runner is a child in a session of
 * its own, so a signal that ends the launcher (a `timeout`, a Ctrl+C, a terminal
 * that closes) reaches it only because the launcher passes it on. Every process a
 * suite started has to be gone when the launcher answers.
 */
return new Test(
   description: 'test: for an agent, a signal that ends its launcher ends the whole run, with all it started, and the code is 128 + signal',

   test: function () {
      if (function_exists('posix_kill') === false || function_exists('pcntl_signal') === false) {
         yield (new Assertion(description: 'an interrupted launcher: no process control here'))->skip();

         return;
      }

      $directory = Temporaries::reserve('test-launcher');
      $left = [];

      try {
         ['state' => $state, 'run' => $run] = (require __DIR__ . '/fixtures/retry_kit.php')($directory);

         // ! A temporary directory of its own: what a run keeps there is all of it
         mkdir("{$directory}/tmp", 0o700);
         $environment = ['TMPDIR' => "{$directory}/tmp"];
         // ! One that ended and that its new parent did not reap yet is no longer alive
         $live = static function (int $PID): bool {
            $status = @file_get_contents("/proc/{$PID}/stat");

            return $status === false ? is_dir('/proc/self') === false && posix_kill($PID, 0) : preg_match('/\) [^ZX] /', $status) === 1;
         };

         // ! Signals the launcher once the case waits
         $interrupt = static fn (int $signal): Closure => static function ($Process, string $state) use ($signal): void {
            $deadline = microtime(true) + 60.0;
            while (is_file("{$state}/waiting") === false && proc_get_status($Process)['running'] && microtime(true) < $deadline) {
               usleep(10_000);
            }
            posix_kill(proc_get_status($Process)['pid'], $signal);
         };

         // ! Waits until the second suite is under way
         $begin = static function (string $state): void {
            $deadline = microtime(true) + 60.0;
            while (str_contains((string) @file_get_contents("{$state}/events"), 'begin Two') === false && microtime(true) < $deadline) {
               usleep(10_000);
            }
         };

         foreach ([
            'a serial run' => ['', ['Two' => ['wait']], SIGTERM],
            'a serial run, by a Ctrl+C' => ['', ['Two' => ['wait']], SIGINT],
            'a serial run, by a terminal that closes' => ['', ['Two' => ['wait']], SIGHUP],
            'a serial run, by a Ctrl+\\' => ['', ['Two' => ['wait']], SIGQUIT],
            'a pool' => ['--parallel=2', ['Two' => ['wait']], SIGTERM],
            'the retry of a suite' => ['2 --retry=1', ['Two' => ['fail', 'wait']], SIGTERM],
            // ? The runner that ends leaves them: one is in its group, the other in none
            'a process a suite left' => ['', ['One' => ['orphan'], 'Two' => ['wait']], SIGTERM],
            // ? Only `/proc` tells whose the second one is
            ...(is_dir('/proc/self/fd')
               ? ['a process in a session of its own' => ['', ['One' => ['detach'], 'Two' => ['wait']], SIGTERM]]
               : []
            ),
            // ? As a server that a suite runs in the runner's own process may do
            'a runner that ignores the signal' => ['', ['Two' => ['deaf']], SIGTERM],
         ] as $what => [$arguments, $plan, $signal]) {
            $interrupted = $run(
               array_filter(explode(' ', $arguments)),
               $plan,
               environment: $environment,
               While: $interrupt($signal)
            );
            $left = array_unique(array_column($interrupted['acts'], 'PID'));
            if (is_file("{$state}/orphan")) {
               $left[] = (int) file_get_contents("{$state}/orphan");
            }
            $ran = $left !== [];
            $left = array_filter($left, $live);
            // ? What marked its processes goes away with it. The runner that is killed cannot remove its own
            $marks = glob("{$directory}/tmp/*/*-launcher-*") ?: [];

            yield assert(
               assertion: $ran && $left === [] && $marks === [] && $interrupted['exit'] === 128 + $signal
                  && $interrupted['stdout'] === '' && str_contains($interrupted['stderr'], "[test] INTERRUPTED — signal {$signal}"),
               description: "{$what}: nothing is left of it: " . substr(
                  json_encode(['left' => $left, 'marks' => $marks, 'exit' => $interrupted['exit'], 'stderr' => trim($interrupted['stderr'])]) ?: '', 0, 600
               )
            );
         }

         // ? What the launcher ends by force had no turn to clean up: the signal itself has to arrive
         foreach ([SIGTERM, SIGINT] as $signal) {
            $run([], ['Two' => ['heed']], While: $interrupt($signal));
            $heard = (int) @file_get_contents("{$state}/heard");
            yield assert(
               assertion: $heard === $signal,
               description: "the runner hears the signal that the launcher got: {$heard}, not {$signal}"
            );
         }

         // ? So does what a suite left: a server gets the time to end by itself, asked once
         if (is_dir('/proc/self/fd')) {
            foreach ([SIGTERM, SIGINT] as $signal) {
               $interrupted = $run([], ['Two' => ['leave-wait']], While: $interrupt($signal));
               $heard = [@file_get_contents("{$state}/ended-heed"), @file_get_contents("{$state}/ended-server")];
               yield assert(
                  assertion: $interrupted['exit'] === 128 + $signal && $heard === [(string) $signal, (string) SIGTERM],
                  description: "the processes a suite left hear it too, in the group of the runner or out of it: {$interrupted['exit']} " . json_encode($heard)
               );
            }
         }

         // ? One that the caller ignores: a job in the background of a script, which a Ctrl+C is not for
         //   `nohup`, which a terminal that closes is not for. Who ignores SIGINT ignores SIGQUIT too
         if (is_file('/proc/self/status')) {
            foreach ([[SIGHUP], [SIGINT, SIGQUIT], [SIGTERM]] as $sent) {
               $previous = [];
               foreach ($sent as $signal) {
                  $previous[$signal] = pcntl_signal_get_handler($signal);
                  pcntl_signal($signal, SIG_IGN);
               }
               try {
                  $ignored = $run([], ['Two' => ['slow']], While: static function ($Process, string $state) use ($sent, $begin): void {
                     $begin($state);
                     foreach ($sent as $signal) {
                        posix_kill(proc_get_status($Process)['pid'], $signal);
                     }
                  });
               }
               finally {
                  foreach ($previous as $signal => $handler) {
                     pcntl_signal($signal, $handler);
                  }
               }
               yield assert(
                  assertion: $ignored['exit'] === 0 && ($ignored['document']['result'] ?? null) === 'passed',
                  description: "a signal that the caller ignores ({$sent[0]}) does not end the run: {$ignored['exit']} {$ignored['stderr']}"
               );
            }
         }

         // ? What is left and does not answer has less than the whole time: a caller that waits as long,
         //   as `timeout -k 5` does, would kill the launcher first, and nobody would end it
         if (is_dir('/proc/self/fd')) {
            // ! Again when it took too long: the machine may have paused
            for ($attempt = 0; $attempt < 3; $attempt++) {
               $sent = 0.0;
               $interrupted = $run([], ['Two' => ['leave-deaf-wait']], While: static function ($Process, string $state) use ($interrupt, &$sent): void {
                  $interrupt(SIGTERM)($Process, $state);
                  $sent = microtime(true);
               });
               $seconds = microtime(true) - $sent;
               $left = [(int) (explode(' ', trim((string) @file_get_contents("{$state}/left")))[1] ?? 0)];
               $alive = array_filter($left, $live);
               if ($alive !== [] || $seconds < 4.0) {
                  break;
               }
            }
            yield assert(
               assertion: $interrupted['exit'] === 128 + SIGTERM && $left[0] > 0 && $alive === [] && $seconds < 4.0,
               description: "a process that ignores the signal is killed soon after the runner ended: {$interrupted['exit']}, {$seconds} s " . json_encode($alive)
            );
            $left = [];
         }

         // ? The runner is over, and nobody reads the document
         $stalled = 0;
         $run([], ['Two' => ['bulk']], output: ['pipe', 'w'], While: static function ($Process, string $state) use (&$stalled): void {
            $deadline = microtime(true) + 60.0;
            while (str_contains((string) @file_get_contents("{$state}/events"), 'end Isolated') === false && microtime(true) < $deadline) {
               usleep(10_000);
            }
            // ! Past the end of the runner, and into the write that waits for the reader
            usleep(500_000);
            $status = proc_get_status($Process);
            $stalled = $status['running'] ? $status['pid'] : 0;
            posix_kill($status['pid'], SIGTERM);
            $deadline = microtime(true) + 3.0;
            while (($status = proc_get_status($Process))['running'] && microtime(true) < $deadline) {
               usleep(10_000);
            }
            if ($status['running']) {
               $stalled = -1;
               posix_kill($status['pid'], SIGKILL);
            }
         });
         yield assert(
            assertion: $stalled > 0,
            description: "a launcher that waits for its reader still ends by a SIGTERM: {$stalled}"
         );

         // ? One pipe for both outputs, and a suite that left the errors non-blocking: the document is whole
         $read = '';
         $run([], ['Two' => ['wide-errors']], output: ['pipe', 'w'], joined: true, While: static function ($Process, string $state, array $pipes) use (&$read): void {
            // ! A pipe holds much less than the document, and is full when the reader comes
            $deadline = microtime(true) + 60.0;
            while (str_contains((string) @file_get_contents("{$state}/events"), 'end Isolated') === false && microtime(true) < $deadline) {
               usleep(10_000);
            }
            usleep(500_000);
            $read = (string) stream_get_contents($pipes[1]);
         });
         yield assert(
            assertion: (json_decode($read, true)['result'] ?? null) === 'passed',
            description: 'the document goes whole to a slow reader that also gets the errors: ' . strlen($read) . ' bytes'
         );

         // ? The runner ends while the launcher does not run: what it wrote is still read
         $late = $run([], ['Two' => ['slow'], 'Three' => ['page']], While: static function ($Process, string $state) use ($begin): void {
            $begin($state);
            $PID = proc_get_status($Process)['pid'];
            posix_kill($PID, SIGSTOP);
            $deadline = microtime(true) + 60.0;
            while (str_contains((string) @file_get_contents("{$state}/events"), 'end Isolated') === false && microtime(true) < $deadline) {
               usleep(10_000);
            }
            usleep(500_000);
            posix_kill($PID, SIGCONT);
         });
         yield assert(
            assertion: $late['exit'] === 0 && ($late['document']['result'] ?? null) === 'passed',
            description: "the document of a runner that ended before it was read: {$late['exit']} {$late['stderr']}"
         );

         // ? The output of a run is of any size, in lines or not, and the launcher does not keep it. The
         //   newest line that is a results document is the one
         $noisy = $run([], ['Two' => ['noise-document']], settings: ['memory_limit' => '24M']);
         yield assert(
            assertion: $noisy['exit'] === 0 && ($noisy['document']['result'] ?? null) === 'passed',
            description: "48 MB of output, with a memory limit of 24 MB: {$noisy['exit']} " . substr($noisy['stderr'], 0, 600)
         );
         // ? With no document its two ends are told, and how much was between them
         $noisy = $run([], ['Two' => ['noise'], 'Three' => ['crash']], settings: ['memory_limit' => '24M']);
         yield assert(
            assertion: $noisy['exit'] === 128 + SIGKILL && $noisy['stdout'] === '' && strlen($noisy['stderr']) < 10_000
               && preg_match('/n{2000}\s+… \d{8} bytes elided …\s+m{4000}/', $noisy['stderr']) === 1,
            description: "the two ends of an output with no document: {$noisy['exit']} " . strlen($noisy['stderr']) . ' bytes'
         );

         // ? A runner that ends abruptly: what it started ends, and its code says the signal as a shell does
         $crashed = $run([], ['Two' => [is_dir('/proc/self/fd') ? 'crash-detach' : 'crash']], environment: $environment);
         $left = is_file("{$state}/orphan") ? [(int) file_get_contents("{$state}/orphan")] : [];
         $left = array_filter($left, $live);
         yield assert(
            assertion: $crashed['exit'] === 128 + SIGKILL && $crashed['document'] === null && $left === [],
            description: "a runner that a SIGKILL ended: {$crashed['exit']} " . json_encode($left)
         );

         // ? A process that nothing ties to the run, with its output: nobody waits for it, nor touches it
         $started = microtime(true);
         $hidden = $run([], ['Two' => ['leave-hidden']]);
         $seconds = microtime(true) - $started;
         $left = [(int) (explode(' ', trim((string) @file_get_contents("{$state}/left")))[1] ?? 0)];
         yield assert(
            assertion: $hidden['exit'] === 0 && ($hidden['document']['result'] ?? null) === 'passed' && $live($left[0]) && $seconds < 10.0,
            description: "whoever else holds the output of the runner is not waited for: {$hidden['exit']}, {$seconds} s"
         );
         posix_kill($left[0], SIGKILL);
         $left = [];

         // ? A run that nobody interrupts answers as it always did
         $passed = $run([]);
         $failed = $run([], ['Two' => ['fail']]);
         yield assert(
            assertion: $passed['exit'] === 0 && $passed['document']['result'] === 'passed'
               && $failed['exit'] === 1 && $failed['document']['result'] === 'failed' && $failed['document']['suites']['failed'] === 1,
            description: "without a signal: the document and the code of the runner: {$passed['exit']} {$failed['exit']}"
         );
      }
      finally {
         // ? A red leg leaves the process it is about
         foreach ($left as $PID) {
            if ($PID > 1) {
               @posix_kill($PID, SIGKILL);
            }
         }
         remove_recursively($directory);
      }
   }
);
