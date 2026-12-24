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


use const SIGKILL;
use const SIGTERM;
use function array_column;
use function array_filter;
use function array_keys;
use function assert;
use function count;
use function explode;
use function file_get_contents;
use function function_exists;
use function is_dir;
use function is_file;
use function json_encode;
use function microtime;
use function posix_kill;
use function proc_get_status;
use function str_contains;
use function str_ends_with;
use function strlen;
use function substr;
use function trim;
use function unlink;
use function usleep;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Coverage\Snapshot;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * What a retry must not inherit from the attempt before it: a process that
 * still holds a port, a run somebody asked to stop, and the lines only the
 * dropped attempt covered. And what a process must not take with it when it
 * dies: the failure that its death is.
 */
return new Test(
   description: 'test: a retry starts with no process of the attempt before it, never after an interruption, and drops its coverage',

   test: function () {
      if (function_exists('posix_kill') === false || function_exists('pcntl_signal') === false) {
         yield (new Assertion(description: 'a retry inherits nothing: no process control here'))->skip();

         return;
      }

      $directory = Temporaries::reserve('test-retry-processes');
      $report = static fn (array $run): string => substr(
         json_encode(['exit' => $run['exit'], 'document' => $run['document'], 'stderr' => trim($run['stderr']), 'events' => $run['events']]) ?: '',
         0,
         1_200
      );
      $orphan = 0;

      try {
         ['app' => $app, 'state' => $state, 'run' => $run] = (require __DIR__ . '/fixtures/retry_kit.php')($directory);

         // ! The runner isolates a `JIT: false` suite when its JIT is on. With
         //   no threshold it compiles nothing, so no miscompiled code runs
         $JIT = [
            'opcache.enable' => '1',
            'opcache.enable_cli' => '1',
            'opcache.jit' => 'tracing',
            'opcache.jit_buffer_size' => '64M',
            'opcache.jit_hot_func' => '0',
            'opcache.jit_hot_loop' => '0',
            'opcache.jit_hot_return' => '0',
            'opcache.jit_hot_side_exit' => '0',
         ];

         // ? Built without the JIT, or turned off by Xdebug or PCOV: nothing is isolated
         $alone = $run(['6', '--retry=1'], ['Isolated' => ['pass']], settings: $JIT);
         $capable = $alone['exit'] === 0 && $run(['6'], ['Isolated' => ['crash']], settings: $JIT)['document'] !== null;

         // # 1. A process the first attempt left would hold its port
         $Legs = [
            ['--retry=1', 'Two', 'orphan', []],
            ['--retry=1 --parallel=3', 'Two', 'orphan', []],
            ['2 --retry=1', 'Two', 'orphan', []],
            ['--retry=1 --shard=1/1', 'Two', 'crash-orphan', []],
            ['6 --retry=1', 'Isolated', 'orphan', $JIT],
            ['--retry=1 --parallel=2', 'Isolated', 'crash-orphan', $JIT],
            // ? The worker that ran the isolated process died: only the pool is left to end it.
            //   With the JIT off the suite runs in the worker, and its parent is the run itself
            ['6 --parallel=1 --retry=1', 'Isolated', 'crash-parent', $JIT],
            // ? In a session of its own it is in no group that the run ends: only Linux tells whose it is
            ...(is_dir('/proc/self/fd') ? [
               ['--retry=1 --parallel=3', 'Two', 'detach', []],
               ['2 --retry=1', 'Two', 'crash-detach', []],
               ['6 --retry=1', 'Isolated', 'detach', $JIT],
               ['6 --retry=1', 'Isolated', 'crash-detach', $JIT],
            ] : []),
         ];
         foreach ($Legs as [$arguments, $suite, $action, $settings]) {
            if ($action === 'crash-parent' && $capable === false) {
               yield (new Assertion(description: 'the pool ends an isolated process whose worker died: the JIT cannot be turned on here'))->skip();

               continue;
            }

            $flaky = $run(explode(' ', $arguments), [$suite => [$action, 'bind']], settings: $settings);
            $orphan = is_file("{$state}/orphan") ? (int) file_get_contents("{$state}/orphan") : 0;
            yield assert(
               assertion: $flaky['exit'] === 0 && $orphan > 0
                  && ($flaky['document']['suites']['flaky'] ?? null) === 1
                  && ($flaky['document']['suites']['failed'] ?? null) === 0,
               description: "{$arguments} ({$action} in {$suite}): the port the first attempt left busy is free for the retry: {$report($flaky)}"
            );
            $orphan = 0;
         }
         // ? Nobody knows in which case of the isolated process its worker died: no case may be skipped then
         if ($capable) {
            $skipped = $run(['6', '--retry=1'], ['Isolated' => ['crash-parent', 'skip']], settings: $JIT);
            yield assert(
               assertion: $skipped['exit'] === 1 && ($skipped['document']['suites']['failed'] ?? null) === 1 && isset($skipped['document']['flaky']) === false,
               description: "a retry without the case that an isolated process was in when its worker died is not a pass: {$report($skipped)}"
            );
         }
         // ? The same for a case that declares its retry, when its suite ran in a pool
         $flaky = $run(['--parallel=2'], ['Two' => ['orphan', 'bind']], environment: ['RETRY' => '{"Two":1}']);
         $orphan = is_file("{$state}/orphan") ? (int) file_get_contents("{$state}/orphan") : 0;
         yield assert(
            assertion: $flaky['exit'] === 0 && $orphan > 0 && ($flaky['document']['suites']['flaky'] ?? null) === 1,
            description: "--parallel=2 (orphan in Two, which declares a retry): the port is free for it: {$report($flaky)}"
         );
         $orphan = 0;

         // ? And when its suite ran in the process of the run itself, which ends nothing by a group
         if (is_dir('/proc/self/fd')) {
            foreach (['orphan', 'detach'] as $action) {
               $flaky = $run([], ['Two' => [$action, 'bind']], environment: ['RETRY' => '{"Two":1}']);
               $orphan = is_file("{$state}/orphan") ? (int) file_get_contents("{$state}/orphan") : 0;
               yield assert(
                  assertion: $flaky['exit'] === 0 && $orphan > 0 && ($flaky['document']['suites']['flaky'] ?? null) === 1,
                  description: "a serial run ({$action} in Two, which declares a retry): the port is free for it: {$report($flaky)}"
               );
               $orphan = 0;
            }
            // ? Whatever a suite did to the handling of errors: the search for it is made of suppressed ones
            $flaky = $run([], ['Two' => ['detach', 'bind'], 'Two/3' => ['leave-thrower']], environment: ['RETRY' => '{"Two":1}']);
            $orphan = is_file("{$state}/orphan") ? (int) file_get_contents("{$state}/orphan") : 0;
            yield assert(
               assertion: $flaky['exit'] === 0 && $orphan > 0 && ($flaky['document']['suites']['flaky'] ?? null) === 1,
               description: "a serial run with an error handler that throws, left by a suite: {$report($flaky)}"
            );
            $orphan = 0;
            // ? Nor does it outlive a run that retries nothing
            foreach ([
               'a worker' => [['--parallel=2'], ['Two' => ['detach']], []],
               'an isolated suite' => [['6'], ['Isolated' => ['detach']], $JIT],
            ] as $where => [$arguments, $plan, $settings]) {
               if ($settings !== [] && $capable === false) {
                  continue;
               }
               $left = $run($arguments, $plan, settings: $settings);
               $orphan = is_file("{$state}/orphan") ? (int) file_get_contents("{$state}/orphan") : 0;
               yield assert(
                  assertion: $left['exit'] === 1 && $orphan > 0 && posix_kill($orphan, 0) === false,
                  description: "{$where} leaves no process, whatever its session is: {$report($left)}"
               );
               $orphan = 0;
            }
         }
         else {
            yield (new Assertion(description: 'a process that started a session of its own: no /proc here to find it'))->skip();
         }

         // ? A killed process that nobody reaped yet keeps the group from being gone
         if (function_exists('pcntl_fork')) {
            foreach (['2 --retry=1', '--retry=1 --parallel=3'] as $arguments) {
               $lingered = $run(explode(' ', $arguments), ['Two' => ['linger', 'pass']]);
               $order = [];
               foreach ($lingered['events'] as $event) {
                  if ($event['suite'] === 'Two') {
                     $order[] = "{$event['event']} {$event['attempt']}";
                  }
               }
               yield assert(
                  assertion: $lingered['exit'] === 0 && $order === ['begin 0', 'end 0', 'gone 0', 'begin 1', 'end 1'],
                  description: "{$arguments}: the retry waits until every process of the first attempt is gone: {$report($lingered)}"
               );
               // ! Its helper writes `gone`: never in the events of the next leg
               $deadline = microtime(true) + 10.0;
               while (str_contains((string) @file_get_contents("{$state}/events"), 'gone ') === false && microtime(true) < $deadline) {
                  usleep(10_000);
               }
            }
         }

         // ? Nor a file: what names the isolated process, and the storage of an attempt
         foreach ([
            'a suite after an isolated one' => [['Constant' => ['tidy']], $JIT, 0],
            'a retry' => [['Constant' => ['fail', 'tidy']], [], 1],
         ] as $moment => [$plan, $settings, $flakies]) {
            $tidy = $run(['--retry=1'], $plan, settings: $settings, project: 'Odd');
            yield assert(
               assertion: $tidy['exit'] === 0 && $tidy['document']['suites']['flaky'] === $flakies,
               description: "{$moment} finds nothing of the ones before it: {$report($tidy)}"
            );
         }

         // ? A number no PID can be ends the suite that wrote it, not the pool
         $misnamed = $run(['--parallel=2'], ['Two' => ['misname']]);
         yield assert(
            assertion: $misnamed['exit'] === 1 && ($misnamed['document']['suites'] ?? null) === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 5]
               && str_contains($misnamed['document']['failures'][0]['message'], 'killed by signal 9'),
            description: "a PID that is not one is refused: {$report($misnamed)}"
         );

         // # 2. A process that dies after its suite reported: a failure of its own, always named
         foreach ([
            'in a pool' => [['--parallel=2'], ['Two' => ['destruct']], '', [], 'Worker process exited abruptly (code 7) after it ran projects/App/tests/Two/'],
            // ? Beside a declared failure, which alone would run again and pass
            'beside a declared failure' => [
               ['--parallel=2'], ['Two' => ['fail', 'pass'], 'Two/3' => ['destruct', 'pass']], '{"Two":1}', [], 'after it ran projects/App/tests/Two/',
            ],
            ...($capable ? [
               'isolated' => [['6'], ['Isolated' => ['destruct']], '', $JIT, 'child exited 7 after it ran projects/App/tests/Isolated/'],
               'isolated, by a signal' => [
                  ['6'], ['Isolated' => ['late-kill']], '', $JIT, 'child killed by signal 9 after it ran projects/App/tests/Isolated/',
               ],
               'isolated, in a pool' => [['--parallel=2'], ['Isolated' => ['destruct']], '', $JIT, 'child exited 7 after it ran projects/App/tests/Isolated/'],
               // ? Its code is the one of a run that failed
               'isolated, beside a declared failure' => [
                  ['6'], ['Isolated' => ['fail', 'pass'], 'Isolated/3' => ['destruct-one', 'pass']], '{"Isolated":1}', $JIT, 'child exited 1 after it ran',
               ],
            ] : []),
         ] as $where => [$arguments, $plan, $declared, $settings, $reason]) {
            $dead = $run($arguments, $plan, environment: ['RETRY' => $declared], settings: $settings);
            $human = $run($arguments, $plan, agent: false, environment: ['RETRY' => $declared], settings: $settings);
            $messages = array_column($dead['document']['failures'] ?? [], 'message');
            yield assert(
               assertion: $dead['exit'] === 1 && $human['exit'] === 1
                  && ($dead['document']['suites']['failed'] ?? null) === 1 && isset($dead['document']['flaky']) === false
                  && str_contains($messages[count($messages) - 1] ?? '', $reason) && str_contains($human['stdout'], $reason)
                  // ? Nothing ran again: each planned case acted once
                  && array_filter(array_column($dead['acts'], 'attempt')) === [],
               description: "{$where}: a process that dies after its report fails its suite, which is final without --retry: {$report($dead)} {$human['stdout']}"
            );
         }
         if ($capable === false) {
            yield (new Assertion(description: 'an isolated process that dies after its report: the JIT cannot be turned on here'))->skip();
         }
         // ? With --retry the suite runs again whole, not the declared case alone
         $whole = $run(['2', '--retry=1'], ['Two' => ['fail', 'pass'], 'Two/3' => ['destruct', 'pass']], environment: ['RETRY' => '{"Two":1}']);
         yield assert(
            assertion: $whole['exit'] === 0 && count($whole['events']) === 4
               && array_column($whole['document']['flaky'], 'declared') === [false]
               && str_contains($whole['document']['flaky'][0]['message'], 'attempt 0 of Two failed — then: Worker process exited abruptly (code 7)'),
            description: "with --retry a suite whose process died runs again whole, and both failures are named: {$report($whole)}"
         );
         // ? An isolated process names its own too, in the case after the failure
         if ($capable) {
            $isolated = $run(['6', '--retry=1'], ['Isolated' => ['fail', 'pass'], 'Isolated/3' => ['exit', 'pass']], settings: $JIT);
            yield assert(
               assertion: $isolated['exit'] === 0
                  && str_contains($isolated['document']['flaky'][0]['message'], 'attempt 0 of Isolated failed — then: Isolated JIT: false child exited abruptly'),
               description: "an isolated process that died is named beside the failure before it: {$report($isolated)}"
            );
            // ? And only the case it died in has to run again: one it never reached may skip
            foreach (['exit', 'crash'] as $end) {
               $named = $run(['6', '--retry=1'], ['Isolated' => [$end, 'pass'], 'Isolated/3' => ['skip']], settings: $JIT);
               yield assert(
                  assertion: $named['exit'] === 0 && ($named['document']['suites']['flaky'] ?? 0) === 1,
                  description: "{$end}: an isolated process names the case it died in: {$report($named)}"
               );
            }
         }
         // ? One that dies when its suites are over: no suite to blame, so the run failed
         foreach ([
            'a pool' => [['--parallel=2'], ['Two' => ['late']], '', 0],
            'a pool, by a signal' => [['--parallel=2'], ['Two' => ['late-kill']], '', 0],
            'a run' => [['--retry=1'], ['Two' => ['late']], '', 0],
            'a retry' => [['--retry=1', '--parallel=2'], ['Two' => ['fail', 'late']], '', 1],
            'the retry of a case' => [['2'], ['Two' => ['fail', 'late']], '{"Two":1}', 1],
         ] as $moment => [$arguments, $plan, $declared, $flakies]) {
            $reason = 'A worker process ' . ($plan['Two'] === ['late-kill'] ? 'was killed by signal 9' : 'exited with code 7') . ' after its last suite';
            $late = $run($arguments, $plan, environment: ['RETRY' => $declared]);
            $human = $run($arguments, $plan, agent: false, environment: ['RETRY' => $declared]);
            yield assert(
               assertion: $late['exit'] === 1 && $late['document']['result'] === 'failed' && ($late['document']['suites']['flaky'] ?? 0) === $flakies
                  && $late['document']['suites']['failed'] === 0 && count($late['document']['failures']) === 1
                  && str_contains($late['document']['failures'][0]['message'], $reason)
                  && $human['exit'] === 1 && str_contains($human['stdout'], $reason)
                  && str_contains($human['stderr'], '[test] FAILED — ') && str_contains($human['stderr'], ' 0 failed, ')
                  && str_contains($human['stderr'], ', 1 worker died'),
               description: "{$moment}: a worker that dies after its last suite fails the run: {$report($late)} {$human['stderr']}"
            );
         }

         // ? A run that needs no worker dies itself, after everything it reports: it says so instead of `passed`
         //   And its code is its own: one that exits gives another, which may be 0
         foreach ([
            'late' => [1, 'it exited'],
            'late-zero' => [1, 'it exited'],
            'late-handled' => [1, 'it exited'],
            'late-throw' => [255, 'RuntimeException: Two left this'],
            'late-fatal' => [255, 'Class Twice cannot implement previously implemented interface Once'],
         ] as $action => [$code, $reason]) {
            $late = $run([], ['Two' => [$action]]);
            $human = $run([], ['Two' => [$action]], agent: false);
            yield assert(
               assertion: $late['exit'] === $code && $late['document']['result'] === 'failed' && $late['document']['suites']['failed'] === 0
                  && array_column($late['document']['failures'], 'suite') === ['(runner)']
                  && str_contains($late['document']['failures'][0]['message'], "in what the suites left behind: {$reason}")
                  && $human['exit'] === $late['exit'] && str_contains($human['stderr'], "in what the suites left behind: {$reason}")
                  && str_contains($human['stderr'], '[test] FAILED — 6 suites: 0 failed, 0 skipped, 6 passed, the runner died')
                  && str_contains($human['stderr'], 'PASSED') === false,
               description: "a serial run that dies after its last suite is not a pass ({$action}): {$report($late)} {$human['stderr']}"
            );
         }
         // ? One that did not pass until then keeps its verdict, and never ends with the 0 of an `exit(0)`
         foreach ([
            'a run that failed, exit(0)' => [['Two' => ['fail'], 'Three' => ['late-zero']], 1, 'FAILED — 6 suites: 1 failed, 0 skipped, 5 passed'],
            'a run that failed, a Throwable' => [['Two' => ['fail'], 'Three' => ['late-throw']], 255, 'FAILED — 6 suites: 1 failed, 0 skipped, 5 passed'],
            'a run that a case ended, exit(0)' => [['Three' => ['late-zero'], 'Four' => ['exit']], 1, 'INCOMPLETE — '],
         ] as $what => [$plan, $code, $line]) {
            $late = $run([], $plan);
            $human = $run([], $plan, agent: false);
            yield assert(
               assertion: $late['exit'] === $code && $human['exit'] === $code
                  // ? An agent has no document of a run that never got to its end
                  && ($late['document']['result'] ?? null) === ($line === 'INCOMPLETE — ' ? null : 'failed')
                  && str_contains($human['stderr'], "[test] {$line}") && str_contains($human['stderr'], 'the runner died') === false,
               description: "{$what} in what the suites left: the status is not the one of a pass: {$report($late)} {$human['exit']} {$human['stderr']}"
            );
         }
         // ? And it is told before that end too, which may skip everything
         $human = $run([], ['Two' => ['fail'], 'Three' => ['late-kill']], agent: false);
         yield assert(
            assertion: $human['exit'] > 0 && str_contains($human['stderr'], '[test] Ending (FAILED) — 6 suites: 1 failed, 0 skipped, 5 passed'),
            description: "a run that failed says it whatever ends its process: {$human['exit']} {$human['stderr']}"
         );

         // ? Nothing ended badly: a line that was not finished does not hide the document
         foreach ([
            'passed' => [['Two' => ['late-echo']], 0],
            'failed' => [['Two' => ['fail'], 'Five' => ['echo']], 1],
         ] as $result => [$plan, $code]) {
            $echoed = $run([], $plan);
            yield assert(
               assertion: $echoed['exit'] === $code && ($echoed['document']['result'] ?? null) === $result,
               description: "a line with no line feed goes before the document of a run that {$result}: {$report($echoed)}"
            );
         }
         // ? Nor does what a suite did to the output cut or lose the document, nor a limit that it left
         foreach ([
            'its output is non-blocking' => 'wide-output',
            'it closed its output' => 'late-closed',
            'the memory limit is what the process already has' => 'late-full',
            'the time limit is over soon' => 'late-burn',
         ] as $what => $action) {
            $whole = $run([], ['Two' => [$action]]);
            yield assert(
               assertion: $whole['exit'] === 0 && ($whole['document']['result'] ?? null) === 'passed',
               description: "{$what}: the whole document of a run that passed: {$whole['exit']}, " . strlen($whole['stdout']) . ' bytes, ' . substr($whole['stderr'], 0, 600)
            );
         }
         $killed = [$run([], ['Two' => ['late-kill']]), $run([], ['Two' => ['late-kill']], agent: false)];
         yield assert(
            assertion: $killed[0]['exit'] > 0 && $killed[0]['document'] === null
               && $killed[1]['exit'] > 0 && str_contains($killed[1]['stderr'], 'PASSED') === false,
            description: "nor one that a SIGKILL ends there: {$report($killed[0])} {$killed[1]['stderr']}"
         );

         // ? The end the pool itself gives a worker is not a death: it stops the others at the first failure
         $stopped = $run(['--fail-fast', '--parallel=3'], ['One' => ['late'], 'Two' => ['fail'], 'Three' => ['slow'], 'Four' => ['slow'], 'Five' => ['slow']]);
         yield assert(
            assertion: $stopped['exit'] === 1 && array_column($stopped['document']['failures'], 'message') === ['attempt 0 of Two failed'],
            description: "a worker stopped by --fail-fast did not die: {$report($stopped)}"
         );
         // ? Nor is the one an interrupt gives it, which may reach it while the pool waits for it to end
         $signaled = $run(['--parallel=2'], ['Two' => ['late-signal']], agent: false);
         yield assert(
            assertion: $signaled['exit'] === 128 + SIGTERM && str_contains($signaled['stderr'], '[test] INTERRUPTED')
               && str_contains($signaled['stdout'], 'A worker process') === false,
            description: "a worker that an interrupt ended did not die: {$report($signaled)} {$signaled['stdout']}"
         );

         // # 3. An interrupted run starts no retry
         $interrupt = static function ($Process, string $state): void {
            $deadline = microtime(true) + 60.0;
            while (is_file("{$state}/waiting") === false && proc_get_status($Process)['running'] && microtime(true) < $deadline) {
               usleep(10_000);
            }
            posix_kill(proc_get_status($Process)['pid'], SIGTERM);
         };
         foreach ([
            'the plan' => [['--retry=2'], '', ['One' => ['fail', 'pass'], 'Two' => ['wait']], 1, 1],
            'a retry' => [['--retry=2'], '', ['One' => ['fail', 'wait'], 'Two' => ['fail', 'pass']], 2, 1],
            'the retry of a case' => [[], '{"One":2,"Two":2}', ['One' => ['fail', 'wait'], 'Two' => ['fail', 'pass']], 2, 1],
         ] as $moment => [$arguments, $declared, $plan, $first, $second]) {
            $interrupted = $run($arguments, $plan, agent: false, environment: ['RETRY' => $declared], While: $interrupt);
            $begun = static fn (string $suite): int => count(array_filter(
               $interrupted['acts'],
               static fn (array $act): bool => $act['suite'] === $suite
            ));
            yield assert(
               assertion: $interrupted['exit'] === 128 + SIGTERM
                  && $begun('One') === $first && $begun('Two') === $second
                  && str_contains($interrupted['stderr'], '[test] INTERRUPTED')
                  && str_contains($interrupted['stderr'], ' 0 failed') === false
                  && str_contains($interrupted['stderr'], 'flaky') === false,
               description: "a SIGTERM during {$moment} starts no other attempt and the failure stays: {$report($interrupted)}"
            );
         }

         // ? Nor does what a suite left change its status
         $interrupted = $run([], ['One' => ['fail', 'wait'], 'Two' => ['late-zero']], agent: false, environment: ['RETRY' => '{"One":1}'], While: $interrupt);
         yield assert(
            assertion: $interrupted['exit'] === 128 + SIGTERM && str_contains($interrupted['stderr'], '[test] INTERRUPTED'),
            description: "an exit(0) of what a suite left, after a SIGTERM: {$report($interrupted)}"
         );

         // ? Nor does it end as one that passed when the signal comes after the last suite, while the coverage is merged
         $merging = $run(
            ['--retry=1', '--coverage', '--coverage-driver=native', "--coverage-path={$app}/Source", '--coverage-floor=50'],
            agent: false,
            environment: ['SIGNAL' => (string) SIGTERM],
            settings: ['opcache.enable_cli' => '0']
         );
         yield assert(
            assertion: $merging['exit'] === 128 + SIGTERM && str_contains($merging['stderr'], '[test] INTERRUPTED') && count($merging['events']) === 12,
            description: "a SIGTERM while the coverage is merged interrupts the run: {$report($merging)}"
         );

         // # 4. Coverage: the lines of the attempt that counts, and no others
         // ! Lines of the kit's `Hits`: `always` 5, `failing` 8, `passing` 11
         $export = "{$directory}/coverage.json";
         $measure = static function (array $arguments, array $plan, array $environment) use ($run, $export, $app): array {
            @unlink($export);
            $measured = $run(
               [...$arguments, '--coverage', '--coverage-driver=native', "--coverage-path={$app}/Source", "--coverage-export={$export}", '--coverage-report=text'],
               $plan,
               environment: $environment,
               settings: ['opcache.enable_cli' => '0']
            );
            $lines = [];
            foreach (is_file($export) ? Snapshot::read($export)->hits : [] as $file => $hits) {
               if (str_ends_with($file, '/Source/Hits.php')) {
                  $lines = array_keys(array_filter($hits));
               }
            }

            return [$measured, $lines];
         };
         foreach ([
            // ? Suite Two alone, so no other suite covers `passing`
            'nothing failed' => [['2', '--retry=1'], ['Two' => ['pass']], [], 0, [5, 11]],
            'flaky' => [['2', '--retry=1'], ['Two' => ['fail', 'pass']], [], 0, [5, 11]],
            'flaky after a crash' => [['2', '--retry=1'], ['Two' => ['crash', 'pass']], [], 0, [5, 11]],
            'flaky among others' => [['--retry=1', '--parallel=2'], ['Two' => ['fail', 'pass']], [], 0, [5, 11]],
            'failed every time' => [['2', '--retry=1'], ['Two' => ['fail']], [], 1, [5, 8]],
            // ? A case that ran again without its suite: the suite keeps what it
            //   measured, the failed case with it, and the attempt that passed
            //   joins it. In the shard, no other suite covers `passing`
            'a flaky case' => [['2'], ['Two' => ['fail', 'pass']], ['RETRY' => '{"Two":1}'], 0, [5, 8, 11]],
            'a flaky case in a pool' => [
               ['--shard=2/2', '--parallel=2'], ['Two' => ['fail', 'pass'], 'Four' => ['skip'], 'Isolated' => ['skip']],
               ['RETRY' => '{"Two":1}'], 0, [5, 8, 11],
            ],
            // ? `clean` covers `passing` and fails in a polluted environment
            'a case that failed every time' => [['2'], ['Two' => ['fail', 'clean']], ['RETRY' => '{"Two":1}', 'POLLUTED' => '1'], 1, [5, 8]],
            'the same in a pool' => [
               ['--shard=2/2', '--parallel=2'], ['Two' => ['fail', 'clean'], 'Four' => ['skip'], 'Isolated' => ['skip']],
               ['RETRY' => '{"Two":1}', 'POLLUTED' => '1'], 1, [5, 8],
            ],
         ] as $name => [$arguments, $plan, $environment, $code, $expected]) {
            [$measured, $lines] = $measure($arguments, $plan, $environment);
            yield assert(
               assertion: $measured['exit'] === $code && $lines === $expected,
               description: "coverage, {$name}: only the lines of the attempt that counts: " . json_encode($lines) . " {$report($measured)}"
            );
         }

         // # 5. A gate that only the dropped attempt could pass
         $gate = static fn (array $plan, string $floor): array => $run(
            ['2', '--retry=1', '--coverage', '--coverage-driver=native', "--coverage-path={$app}/Source", "--coverage-floor={$floor}"],
            $plan,
            settings: ['opcache.enable_cli' => '0']
         );
         $below = $gate(['Two' => ['fail', 'pass']], '80');
         $above = $gate(['Two' => ['fail', 'pass']], '50');
         yield assert(
            assertion: $below['exit'] === 1 && str_contains($below['stderr'], 'below the floor of 80%')
               && $above['exit'] === 0,
            description: "a dropped attempt never helps a coverage gate: {$report($below)} {$report($above)}"
         );
         // ? Nor does it judge the lines that are left when an attempt lost its own
         foreach ([
            'the retry of a suite' => [['2', '--retry=1'], ['fail', 'pass'], ['LOSE' => (string) SIGKILL], 'Coverage: Suite 2: '],
            'the retry of a case' => [['2'], ['fail', 'pass'], ['LOSE' => (string) SIGKILL, 'RETRY' => '{"Two":1}'], 'Coverage: Worker slot 1: '],
            'a crash' => [['2', '--retry=1'], ['crash'], [], 'before exporting its coverage snapshot'],
         ] as $moment => [$arguments, $actions, $environment, $reason]) {
            $lost = $run(
               [...$arguments, '--coverage', '--coverage-driver=native', "--coverage-path={$app}/Source", '--coverage-floor=1'],
               ['Two' => $actions],
               environment: $environment,
               settings: ['opcache.enable_cli' => '0']
            );
            yield assert(
               assertion: $lost['exit'] === 1 && str_contains($lost['stderr'], $reason) && ($lost['document']['coverage']['gate'] ?? null) === 'failed',
               description: "{$moment} that lost its coverage fails the gate by name: {$report($lost)}"
            );
         }
      }
      finally {
         // ? A red leg leaves the process it is about
         if ($orphan > 1) {
            @posix_kill($orphan, SIGKILL);
         }
         remove_recursively($directory);
      }
   }
);
