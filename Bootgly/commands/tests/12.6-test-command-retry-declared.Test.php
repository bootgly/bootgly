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


use function array_column;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function count;
use function explode;
use function file_get_contents;
use function function_exists;
use function json_encode;
use function str_contains;
use function str_starts_with;
use function substr;
use function trim;
use ReflectionMethod;
use SensitiveParameter;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Ports;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A case that declares a retry (`new Test(…, retry: N)`) runs again when it
 * fails, in any run and with no option: it alone, after every suite. It is held
 * to what a suite is with `--retry`: flaky is never a pass, and nothing that
 * failed beside it is forgiven.
 */
return new Test(
   description: 'test: a failed case that declares a retry runs again, alone in a fresh process, with no option',

   test: function () {
      $directory = Temporaries::reserve('test-retry-declared');

      $report = static fn (array $run): string => substr(
         json_encode(['exit' => $run['exit'], 'document' => $run['document'], 'stderr' => trim($run['stderr']), 'acts' => $run['acts']]) ?: '',
         0,
         1_200
      );

      try {
         ['run' => $kit] = (require __DIR__ . '/fixtures/retry_kit.php')($directory);
         // ! `$declared` is what each planned case declares: `Two`, or `Two/3` for the third
         $run = static fn (array $arguments, array $plan, array $declared, mixed ...$more): array => $kit(
            $arguments,
            $plan,
            ...['environment' => ($more['environment'] ?? []) + ['RETRY' => (string) json_encode($declared)]] + $more
         );
         // @ How many times a planned case ran
         $attempts = static fn (array $run, string $case): int => count(array_filter(
            $run['acts'],
            static fn (array $act): bool => $act['suite'] === $case
         ));

         // # 1. Declared and never failed: the run reads as it would without it
         $plain = $kit([]);
         $green = $run([], ['Two' => ['pass']], ['Two' => 1]);
         unset($plain['document']['duration_ms'], $green['document']['duration_ms']);
         yield assert(
            assertion: $green['exit'] === 0 && $green['document'] === $plain['document']
               && array_keys($green['document']) === ['result', 'agent', 'suites', 'cases', 'assertions'],
            description: "a declared retry nobody needed changes nothing: {$report($green)}"
         );

         // # 2. Failed, then passed — only the case, after every suite, in a process of its own
         // ! Isolates the `JIT: false` suite where the JIT can be on, and compiles nothing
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
         foreach ([
            // ? The shards of six equal suites are 1, 3, 5 and 2, 4, 6
            '' => ['Two', 2, 6, 18, []],
            '--parallel=3' => ['Two', 2, 6, 18, []],
            '--shard=2/2' => ['Two', 2, 3, 9, []],
            '--shard=2/2 --parallel=2' => ['Isolated', 6, 3, 9, $JIT],
            '2' => ['Two', 2, 1, 3, []],
            '2 2' => ['Two', 2, 1, 1, []],
            '6' => ['Isolated', 6, 1, 3, $JIT],
         ] as $arguments => [$suite, $index, $ran, $cases, $settings]) {
            $flaky = $run(
               array_values(array_filter(explode(' ', $arguments), static fn (string $argument): bool => $argument !== '')),
               [$suite => ['fail', 'pass']],
               [$suite => 1],
               settings: $settings
            );
            $document = $flaky['document'];
            $acts = array_values(array_filter($flaky['acts'], static fn (array $act): bool => $act['suite'] === $suite));
            $whole = $arguments === '2 2' ? 0 : $ran;
            yield assert(
               assertion: $flaky['exit'] === 0 && count($acts) === 2
                  && $acts[1]['ended'] === $whole && $acts[1]['PID'] !== $acts[0]['PID']
                  // ? The other cases of its suite ran once
                  && count($flaky['events']) === $whole * 2
                  && $document !== null && $document['result'] === 'passed'
                  && $document['suites'] === ['total' => 6, 'failed' => 0, 'skipped' => 6 - $ran, 'passed' => $ran - 1, 'flaky' => 1]
                  && $document['cases'] === ['total' => $cases, 'failed' => 0, 'skipped' => 0, 'passed' => $cases]
                  // ? A run counts every case its suites register
                  && $document['assertions'] === $ran * 3
                  && $document['flaky'] === [[
                     'index' => $index, 'directory' => "projects/App/tests/{$suite}/", 'declared' => true,
                     'retry' => 1, 'limit' => 1, 'case' => 2, 'file' => '1.2-act', 'message' => "attempt 0 of {$suite} failed",
                  ]]
                  && $document['retry'] === ['limit' => null, 'refusal' => null, 'failed' => []]
                  && isset($document['failures']) === false,
               description: "'{$arguments}': the case that failed ran again alone and its suite is flaky, counted once: {$report($flaky)}"
            );
         }

         // # 3. Failed every time, and its own number of times
         foreach ([[], ['--parallel=3']] as $arguments) {
            $red = $run($arguments, ['Two' => ['fail'], 'Five' => ['throw', 'fail', 'pass', 'fail']], ['Two' => 1, 'Five' => 3]);
            $document = $red['document'];
            yield assert(
               assertion: $red['exit'] === 1 && $attempts($red, 'Two') === 2 && $attempts($red, 'Five') === 3
                  && $document !== null && $document['result'] === 'failed'
                  && $document['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 4, 'flaky' => 1]
                  && $document['cases'] === ['total' => 18, 'failed' => 1, 'skipped' => 0, 'passed' => 17]
                  && array_column($document['failures'], 'message') === ['attempt 0 of Two failed']
                  && array_column($document['flaky'], 'retry', 'index') === [5 => 2]
                  && $document['retry']['failed'] === [[
                     'index' => 2, 'directory' => 'projects/App/tests/Two/', 'declared' => true, 'limit' => 1, 'failures' => [
                        ['case' => 2, 'file' => '1.2-act', 'message' => 'attempt 0 of Two failed'],
                        ['case' => 2, 'file' => '1.2-act', 'message' => 'attempt 1 of Two failed'],
                     ],
                  ]],
               description: 'a declared case that never passes fails the run, with both failures told apart: ' . $report($red)
            );
         }
         $skipped = $run([], ['Two' => ['fail', 'skip']], ['Two' => 1]);
         yield assert(
            assertion: $skipped['exit'] === 1 && $skipped['document']['suites']['failed'] === 1
               && str_contains($skipped['document']['retry']['failed'][0]['failures'][1]['message'], 'skipped what had failed'),
            description: "a retry that skipped the case is not a pass: {$report($skipped)}"
         );

         // # 4. Two such cases in one suite: it is flaky when both passed
         $both = $run([], ['Two' => ['fail', 'pass'], 'Two/3' => ['fail', 'fail', 'pass']], ['Two' => 1, 'Two/3' => 2]);
         $one = $run([], ['Two' => ['fail', 'pass'], 'Two/3' => ['fail']], ['Two' => 1, 'Two/3' => 2]);
         yield assert(
            assertion: $both['exit'] === 0 && $attempts($both, 'Two') === 2 && $attempts($both, 'Two/3') === 3
               && $both['document']['suites']['flaky'] === 1 && $both['document']['suites']['passed'] === 5
               && array_column($both['document']['flaky'], 'retry', 'case') === [2 => 1, 3 => 2]
               && $one['exit'] === 1 && $one['document']['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 5, 'flaky' => 0]
               && $one['document']['cases']['failed'] === 1
               && array_column($one['document']['flaky'], 'case') === [2]
               && array_column($one['document']['failures'], 'case') === [3],
            description: "each case is judged apart, and one that never passed fails its suite: {$report($both)} {$report($one)}"
         );

         // # 5. Beside a failure that declares nothing, the suite just failed
         $plan = ['Two' => ['fail', 'pass'], 'Two/3' => ['fail', 'pass']];
         $mixed = $run([], $plan, ['Two' => 1]);
         $again = $run(['--retry=1'], $plan, ['Two' => 1]);
         $crash = $run(['--parallel=2'], ['Two' => ['crash', 'pass']], ['Two' => 1]);
         yield assert(
            assertion: $mixed['exit'] === 1 && $attempts($mixed, 'Two') === 1 && $attempts($mixed, 'Two/3') === 1
               && $mixed['document']['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 5]
               && isset($mixed['document']['retry']) === false && $mixed['document']['cases']['failed'] === 2
               // ? The option repeats it whole, like any failed suite
               && $again['exit'] === 0 && count($again['events']) === 14
               && array_column($again['document']['flaky'], 'declared') === [false]
               // ? A process that died says nothing of the cases after it
               && $crash['exit'] === 1 && $attempts($crash, 'Two') === 1 && $crash['document']['suites']['failed'] === 1,
            description: "a declared case never forgives what failed beside it: {$report($mixed)} {$report($again)} {$report($crash)}"
         );

         // ? The case after it ended the process, or the suite threw once its cases were over
         foreach ([
            'an exit' => ['App', ['Two' => ['fail', 'pass'], 'Two/3' => ['exit', 'pass']], 'Two', 'exited abruptly'],
            'a teardown' => ['Odd', ['Teardown' => ['fail', 'pass'], 'Teardown/end' => ['throw', 'pass']], 'Teardown', 'attempt 0 of Teardown/end threw'],
            'an exit of a teardown' => ['Odd', ['Teardown' => ['fail', 'pass'], 'Teardown/end' => ['exit', 'pass']], 'Teardown', 'exited abruptly'],
         ] as $what => [$project, $plan, $case, $reason]) {
            foreach ([['--parallel=2'], []] as $arguments) {
               // ? A serial run ends with a process that exits
               if ($what !== 'a teardown' && $arguments === []) {
                  continue;
               }
               $beside = $run($arguments, $plan, [$case => 1], project: $project);
               yield assert(
                  assertion: $beside['exit'] === 1 && $attempts($beside, $case) === 1
                     && $beside['document']['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 5]
                     && isset($beside['document']['retry']) === false
                     && str_contains($beside['document']['failures'][1]['message'], $reason),
                  description: "a declared case does not forgive {$what} after it: {$report($beside)}"
               );
            }
         }

         // ? With the option it runs again whole, and the death is named beside the failure
         $ended = $run(
            ['6', '--retry=1'], ['Teardown' => ['fail', 'pass'], 'Teardown/end' => ['exit', 'pass']], ['Teardown' => 1], project: 'Odd'
         );
         yield assert(
            assertion: $ended['exit'] === 0 && array_column($ended['document']['flaky'], 'declared') === [false]
               && str_contains($ended['document']['flaky'][0]['message'], 'attempt 0 of Teardown failed — then: Worker process exited abruptly'),
            description: "a teardown that ended the process is named, and its suite runs again whole: {$report($ended)}"
         );

         // # 6. With the option: the case keeps its own number, and is not one of the three
         $more = $run(['--retry=1'], ['Two' => ['fail', 'fail', 'pass']], ['Two' => 2]);
         $less = $run(['--retry=3'], ['Two' => ['fail', 'fail', 'pass']], ['Two' => 1]);
         $plan = [];
         foreach (['One', 'Two', 'Three', 'Four', 'Five', 'Isolated'] as $suite) {
            $plan[$suite] = ['fail', 'pass'];
         }
         $declared = ['One' => 1, 'Two' => 1, 'Three' => 1, 'Four' => 1];
         $many = $run(['--parallel=2'], array_map(static fn (): array => ['fail', 'pass'], $declared), $declared);
         $three = $run(['--retry=1', '--parallel=2'], $plan, ['One' => 1, 'Two' => 1, 'Three' => 1]);
         $four = $run(['--retry=1', '--parallel=2'], $plan, ['One' => 1, 'Two' => 1]);
         yield assert(
            assertion: $more['exit'] === 0 && $attempts($more, 'Two') === 3 && $more['document']['flaky'][0]['limit'] === 2
               && $less['exit'] === 1 && $attempts($less, 'Two') === 2
               && $many['exit'] === 0 && $many['document']['suites']['flaky'] === 4
               && $three['exit'] === 0 && $three['document']['suites']['flaky'] === 6
               && $four['exit'] === 1 && $four['document']['suites'] === ['total' => 6, 'failed' => 4, 'skipped' => 0, 'passed' => 0, 'flaky' => 2]
               && $attempts($four, 'One') === 2 && $attempts($four, 'Three') === 1
               && str_starts_with($four['document']['retry']['refusal'], '4 suites failed'),
            description: "declared cases always run again and never count for the limit of the option: {$report($more)} {$report($less)} {$report($many)} {$report($three)} {$report($four)}"
         );

         // # 7. `--fail-fast` wins
         foreach ([['--fail-fast'], ['--fail-fast', '--parallel=2']] as $arguments) {
            $stopped = $run($arguments, ['Two' => ['fail', 'pass']], ['Two' => 1]);
            yield assert(
               assertion: $stopped['exit'] === 1 && $attempts($stopped, 'Two') === 1 && isset($stopped['document']['retry']) === false
                  && $stopped['document']['suites']['failed'] === 1 && $stopped['stderr'] === '',
               description: "a run that stops at the first failure runs nothing again, and says nothing of it: {$report($stopped)}"
            );
         }

         // ! A failed case with a `retest` does not end the process, so its suite returns with the failure
         $retest = ['RETEST' => '1'];
         $stopped = $run(['2', '2', '--fail-fast'], ['Two' => ['fail', 'pass']], ['Two' => 1], environment: $retest);
         $flaky = $run(['2', '2'], ['Two' => ['fail', 'pass']], ['Two' => 1], environment: $retest);
         $red = $run(['2', '2'], ['Two' => ['fail']], ['Two' => 1], environment: $retest);
         yield assert(
            assertion: $stopped['exit'] === 1 && $attempts($stopped, 'Two') === 1 && isset($stopped['document']['retry']) === false
               && $flaky['exit'] === 0 && $attempts($flaky, 'Two') === 2 && $flaky['document']['suites']['flaky'] === 1
               && $red['exit'] === 1 && $attempts($red, 'Two') === 2 && $red['document']['suites']['failed'] === 1,
            description: "a `retest` that passes neither starts a retry then, nor turns a failed attempt into a pass: {$report($stopped)} {$report($flaky)} {$report($red)}"
         );

         // # 8. A number that is not one
         $invalid = $run(['2'], [], ['Two' => 0]);
         yield assert(
            assertion: $invalid['exit'] === 1 && $invalid['acts'] === []
               && str_contains($invalid['document']['failures'][0]['message'], 'A test case retry must be >= 1, got 0'),
            description: "retry: 0 fails the suite by name: {$report($invalid)}"
         );

         // # 9. The retry of a serial run begins the way the run did
         $dirty = $run([], ['Two' => ['pollute', 'clean']], ['Two' => 1]);
         $leak = $run([], ['Two' => ['leak', 'bind']], ['Two' => 1]);
         yield assert(
            assertion: $dirty['exit'] === 0 && $dirty['document']['suites']['flaky'] === 1
               && $leak['exit'] === 0 && $leak['document']['suites']['flaky'] === 1,
            description: "neither the environment nor a socket of the first attempt reaches it: {$report($dirty)} {$report($leak)}"
         );

         // ? The runner was started by a path that is not absolute, and the suite changed the directory
         $relative = $run([], ['Two' => ['pollute', 'clean']], ['Two' => 1], agent: false, relative: true);
         $secret = false;
         foreach (new ReflectionMethod(TestCommand::class, 'dispatch')->getParameters() as $Parameter) {
            if ($Parameter->name === 'environment') {
               $secret = $Parameter->getAttributes(SensitiveParameter::class) !== [];
            }
         }
         yield assert(
            assertion: $relative['exit'] === 0 && $attempts($relative, 'Two') === 2 && str_contains($relative['stderr'], '5 passed, 1 flaky') && $secret,
            description: "it runs the same script the run was started with, and its environment is in no trace: {$report($relative)}"
         );

         // # 10. The human output, in both views, and GitHub
         $summary = "{$directory}/summary.md";
         $flaky = $run([], ['Two' => ['fail', 'pass']], ['Two' => 1], agent: false, environment: ['GITHUB_STEP_SUMMARY' => $summary]);
         $red = $run([], ['Two' => ['fail']], ['Two' => 1], agent: false);
         $card = $run(['--view=heatmap'], ['Two' => ['fail', 'pass']], ['Two' => 1], agent: false);
         $written = (string) @file_get_contents($summary);
         yield assert(
            assertion: $flaky['exit'] === 0
               && str_contains($flaky['stdout'], '[test] retry 1 of 1: (2) projects/App/tests/Two/ case 2 ran again, alone')
               && str_contains($flaky['stdout'], "(2) projects/App/tests/Two/ case 2 — passed on retry 1 of 1\n      first failure: 1.2-act: attempt 0 of Two failed")
               && str_contains($flaky['stderr'], '[test] PASSED — 6 suites: 0 failed, 0 skipped, 5 passed, 1 flaky')
               && str_contains($flaky['stderr'], '::warning title=Flaky test case::projects/App/tests/Two/ case 2 failed, then passed on retry 1 of 1')
               && str_starts_with($written, '- **Flaky test case** `projects/App/tests/Two/ case 2`: passed on retry 1 of 1')
               && $red['exit'] === 1
               && str_contains($red['stdout'], 'retry 1 of 1: 1.2-act: attempt 1 of Two failed')
               && str_contains($red['stderr'], '[test] FAILED — 6 suites: 1 failed, 0 skipped, 5 passed')
               && $card['exit'] === 0 && str_contains($card['stderr'], '5 passed, 1 flaky'),
            description: "the summary, the verdict and the warning name the case: {$flaky['stdout']} {$flaky['stderr']} {$written} {$red['stderr']} {$card['stderr']}"
         );

         // # 11. A live server is booted again, for that one case
         if (function_exists('pcntl_fork') === false) {
            yield (new Assertion(description: 'a server suite boots again for one case: no fork here'))->skip();

            return;
         }
         foreach ([['fail', 'pass'], ['fail']] as $plan) {
            $live = $run([], ['Server' => $plan], ['Server' => 1], environment: ['PORT' => (string) Ports::reserve()], project: 'Site');
            $green = count($plan) === 2;
            yield assert(
               assertion: $live['exit'] === ($green ? 0 : 1)
                  && array_column($live['events'], 'event') === ['boot', 'boot'] && $attempts($live, 'Server') === 2
                  && $live['document']['suites'] === ['total' => 1, 'failed' => $green ? 0 : 1, 'skipped' => 0, 'passed' => 0, 'flaky' => $green ? 1 : 0]
                  && $live['document']['cases'] === ['total' => 3, 'failed' => $green ? 0 : 1, 'skipped' => 0, 'passed' => $green ? 3 : 2],
               description: "the server booted twice and only the failed case ran again: {$report($live)}"
            );
         }
      }
      finally {
         remove_recursively($directory);
      }
   }
);
