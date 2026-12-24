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
use function array_slice;
use function array_unique;
use function array_values;
use function assert;
use function count;
use function explode;
use function file_get_contents;
use function file_put_contents;
use function function_exists;
use function in_array;
use function json_decode;
use function json_encode;
use function posix_geteuid;
use function str_contains;
use function str_repeat;
use function str_starts_with;
use function strlen;
use function substr;
use function substr_count;
use function trim;

use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A retry must never hide a failure: a suite that recovers is flaky, never a
 * plain pass, one that keeps failing fails the run, and everything else in the
 * run reads as it would without the option. So the spec reads what a caller
 * reads: the exit code, the results document and both outputs of a child run,
 * plus the order and the processes of every attempt.
 */
return new Test(
   description: 'test: --retry=N runs a failed suite again, alone in a fresh process, and reports a pass as flaky',

   test: function () {
      $directory = Temporaries::reserve('test-retry');

      // @ How many times the planned case of a suite ran
      $attempts = static fn (array $run, string $suite): int => count(array_filter(
         $run['acts'],
         static fn (array $act): bool => $act['suite'] === $suite
      ));
      $report = static fn (array $run): string => substr(
         json_encode(['exit' => $run['exit'], 'document' => $run['document'], 'stderr' => trim($run['stderr'])]) ?: '',
         0,
         900
      );

      try {
         ['app' => $app, 'run' => $run] = (require __DIR__ . '/fixtures/retry_kit.php')($directory);

         // # 1. Without the option nothing runs twice and the document has no new key
         $plain = $run([], ['Two' => ['fail', 'pass']]);
         yield assert(
            assertion: $plain['exit'] === 1 && $attempts($plain, 'Two') === 1
               && $plain['document'] !== null
               && array_keys($plain['document']) === ['result', 'agent', 'suites', 'cases', 'assertions', 'duration_ms', 'failures']
               && $plain['document']['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 5],
            description: "without --retry a suite that failed is not run again: {$report($plain)}"
         );

         // # 2. Failed, then passed — serial, parallel, sharded, one suite, one case, and a `JIT: false` suite
         $green = $run(['--retry=1']);
         yield assert(
            assertion: $green['exit'] === 0
               && $green['document']['suites'] === ['total' => 6, 'failed' => 0, 'skipped' => 0, 'passed' => 6, 'flaky' => 0]
               && isset($green['document']['flaky']) === false
               && $green['document']['retry'] === ['limit' => 1, 'refusal' => null, 'failed' => []]
               && count($green['events']) === 12,
            description: "with nothing to retry each suite runs once: {$report($green)}"
         );
         foreach ([
            // ? The shards of six equal suites are 1, 3, 5 and 2, 4, 6
            '--retry=1' => ['Two', 2, 6, 18],
            '--retry=1 --parallel=3' => ['Two', 2, 6, 18],
            '--retry=1 --shard=2/2' => ['Two', 2, 3, 9],
            '--retry=1 --shard=2/2 --parallel=2' => ['Isolated', 6, 3, 9],
            '2 --retry=1' => ['Two', 2, 1, 3],
            '2 2 --retry=1' => ['Two', 2, 1, 1],
            '6 --retry=1' => ['Isolated', 6, 1, 3],
         ] as $arguments => [$suite, $index, $ran, $cases]) {
            $flaky = $run(explode(' ', $arguments), [$suite => ['fail', 'pass']]);
            $document = $flaky['document'];
            yield assert(
               assertion: $flaky['exit'] === 0 && $attempts($flaky, $suite) === 2
                  && $document !== null && $document['result'] === 'passed'
                  && $document['suites'] === ['total' => 6, 'failed' => 0, 'skipped' => 6 - $ran, 'passed' => $ran - 1, 'flaky' => 1]
                  && $document['cases'] === ['total' => $cases, 'failed' => 0, 'skipped' => 0, 'passed' => $cases]
                  && $document['flaky'] === [[
                     'index' => $index, 'directory' => "projects/App/tests/{$suite}/", 'declared' => false,
                     'retry' => 1, 'limit' => 1, 'case' => 2, 'file' => '1.2-act', 'message' => "attempt 0 of {$suite} failed",
                  ]]
                  && isset($document['failures']) === false,
               description: "{$arguments}: a suite that failed and then passed is flaky, counted once, with its first failure: {$report($flaky)}"
            );
         }
         $case = $run(['2', '2', '--retry=1'], ['Two' => ['fail', 'pass']]);
         yield assert(
            assertion: count($case['acts']) === 2 && $case['events'] === [],
            description: 'the retry of a targeted case runs that case only: ' . json_encode($case['acts'])
         );

         // # 3. After every other suite, alone, in a process of its own
         $order = $run(['--retry=2', '--parallel=3'], ['One' => ['fail', 'pass'], 'Four' => ['fail', 'fail', 'pass']]);
         $retries = array_slice($order['events'], 12);
         $names = [];
         foreach ($retries as $event) {
            $names[] = "{$event['event']} {$event['suite']} {$event['attempt']}";
         }
         $PIDs = array_values(array_unique(array_column($retries, 'PID')));
         yield assert(
            assertion: $order['exit'] === 0 && count($order['events']) === 18
               && array_unique(array_column(array_slice($order['events'], 0, 12), 'attempt')) === [0]
               && $names === ['begin One 1', 'end One 1', 'begin Four 1', 'end Four 1', 'begin Four 2', 'end Four 2']
               && count($PIDs) === 3
               && array_filter(array_slice($order['events'], 0, 12), static fn (array $event): bool => in_array($event['PID'], $PIDs, true)) === [],
            description: 'retries start when the last suite ended, in the order of the run, one at a time, each in a new process: ' . json_encode($order['events'])
         );

         // # 4. N
         $third = $run(['--retry=2'], ['Two' => ['fail', 'fail', 'pass']]);
         $second = $run(['--retry=3'], ['Two' => ['fail', 'pass', 'fail']]);
         yield assert(
            assertion: $third['exit'] === 0 && $attempts($third, 'Two') === 3 && $third['document']['flaky'][0]['retry'] === 2
               && $second['exit'] === 0 && $attempts($second, 'Two') === 2 && $second['document']['flaky'][0]['retry'] === 1,
            description: "a suite runs again until it passes, up to N times: {$report($third)} {$report($second)}"
         );

         // # 5. Failed every time
         foreach (['--retry=1', '--retry=1 --parallel=3'] as $arguments) {
            $red = $run(explode(' ', $arguments), ['Two' => ['fail'], 'Five' => ['fail', 'pass']]);
            $document = $red['document'];
            yield assert(
               assertion: $red['exit'] === 1 && $attempts($red, 'Two') === 2
                  && $document !== null && $document['result'] === 'failed'
                  && $document['suites'] === ['total' => 6, 'failed' => 1, 'skipped' => 0, 'passed' => 4, 'flaky' => 1]
                  && $document['cases'] === ['total' => 18, 'failed' => 1, 'skipped' => 0, 'passed' => 17]
                  && array_column($document['failures'], 'message') === ['attempt 0 of Two failed']
                  && array_column($document['flaky'], 'index') === [5]
                  && $document['retry']['failed'] === [[
                     'index' => 2, 'directory' => 'projects/App/tests/Two/', 'declared' => false, 'limit' => 1, 'failures' => [
                        ['case' => 2, 'file' => '1.2-act', 'message' => 'attempt 0 of Two failed'],
                        ['case' => 2, 'file' => '1.2-act', 'message' => 'attempt 1 of Two failed'],
                     ],
                  ]],
               description: "{$arguments}: a suite that never passes fails the run, counted once, with both failures told apart: {$report($red)}"
            );
         }

         // # 6. A retry that skips what had failed, or never reaches it, proves nothing
         $root = function_exists('posix_geteuid') === false || posix_geteuid() === 0;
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
            'the assertion that failed' => ['2', ['Two' => ['fail', 'skip']], [], 'App'],
            'a failure before an exit' => ['2', ['Two' => ['fail', 'skip'], 'Two/3' => ['exit', 'pass']], [], 'App'],
            'a failure before a SIGKILL' => ['2', ['Two' => ['fail', 'skip'], 'Two/3' => ['crash', 'pass']], [], 'App'],
            'the first failure, a crash between' => ['2', ['Two' => ['fail', 'crash', 'skip']], [], 'App'],
            'the case that exited' => ['2', ['Two' => ['exit', 'skip']], [], 'App'],
            'the case with the fatal error' => ['2', ['Two' => ['fatal', 'skip']], [], 'App'],
            'the case that was killed' => ['2', ['Two' => ['crash', 'skip']], [], 'App'],
            'the case that was killed, and nobody knows which' => ['2', ['Two' => ['untrace', 'skip']], [], 'App'],
            'the case that left what killed the worker' => ['2', ['Constant' => ['destruct', 'skip']], [], 'Odd'],
            // ? The case before it ran a suite too, and that runner ended
            'the case that was killed after a nested run' => ['2', ['Two' => ['nest', 'pass'], 'Two/3' => ['crash', 'skip']], [], 'App'],
            // ? Its suite never said which case it was at
            'the case that exited, of a suite that does not name it' => ['5', ['Silent' => ['exit', 'skip']], [], 'Odd'],
            'the case that was killed, of a suite that does not name it' => ['5', ['Silent' => ['crash', 'skip']], [], 'Odd'],
            // ? Root writes there all the same
            ...($root ? [] : ['the case whose worker lost its report' => ['2', ['Two' => ['mute', 'skip']], [], 'App']]),
            'a failure of an isolated suite' => ['6', ['Isolated' => ['fail', 'skip']], $JIT, 'App'],
            'the case an isolated suite exited in' => ['6', ['Isolated' => ['exit', 'skip']], $JIT, 'App'],
            'the case an isolated suite was killed in' => ['6', ['Isolated' => ['crash', 'skip']], $JIT, 'App'],
            'the case an isolated suite was killed in, and nobody knows which' => ['6', ['Isolated' => ['untrace', 'skip']], $JIT, 'App'],
            'the case that left what killed an isolated process' => ['6', ['Isolated' => ['destruct', 'skip']], $JIT, 'App'],
            'a failure before an isolated suite was killed' => ['6', ['Isolated' => ['fail', 'skip'], 'Isolated/3' => ['crash', 'pass']], $JIT, 'App'],
            // ? It is not even there
            'a case the suite no longer lists' => ['3', ['Dynamic' => ['fail']], [], 'Odd'],
            'a killed case the suite no longer lists' => ['3', ['Dynamic' => ['crash']], [], 'Odd'],
            'a case the suite stopped before' => ['4', ['Partial' => ['fail']], [], 'Odd'],
            'an assertion nobody recorded' => ['5', ['Silent' => ['fail', 'skip']], [], 'Odd'],
            'an assertion nobody recorded, isolated' => ['5', ['Silent' => ['fail', 'skip']], $JIT, 'Odd'],
         ] as $what => [$index, $plan, $settings, $project]) {
            $N = $what === 'the first failure, a crash between' ? 2 : 1;
            $skipped = $run([$index, "--retry={$N}"], $plan, settings: $settings, project: $project);
            $failures = $skipped['document']['retry']['failed'][0]['failures'] ?? [];
            yield assert(
               assertion: $skipped['exit'] === 1 && ($skipped['document']['suites']['failed'] ?? null) === 1
                  && isset($skipped['document']['flaky']) === false
                  && str_contains($failures[$N]['message'] ?? '', 'skipped what had failed, or never reached it'),
               description: "a retry without {$what} is not a pass: {$report($skipped)}"
            );
         }
         // ? A case is under way until its `retest` ends: the process that died there did not die between two cases
         foreach (['exit', 'crash'] as $end) {
            foreach (['2' => [[], 'App', 'Two'], '6' => [$JIT, 'App', 'Isolated']] as $index => [$settings, $project, $suite]) {
               $skipped = $run([(string) $index, '--retry=1'], [$suite => ['pass', 'skip']], environment: ['RETEST' => $end], settings: $settings, project: $project);
               $flaky = $run([(string) $index, '--retry=1'], [$suite => ['pass']], environment: ['RETEST' => $end], settings: $settings, project: $project);
               yield assert(
                  assertion: $skipped['exit'] === 1 && isset($skipped['document']['flaky']) === false
                     && $flaky['exit'] === 0 && ($flaky['document']['suites']['flaky'] ?? null) === 1,
                  description: "{$end} in the retest of a case of {$suite}: only a retry that runs the case again is a pass: {$report($skipped)} {$report($flaky)}"
               );
            }
         }
         // ? What it always skips is not what had failed, and what ran without a record did run
         foreach ([
            'exit' => ['2', ['Constant' => ['exit', 'pass']], 'exited abruptly', []],
            'crash' => ['2', ['Constant' => ['crash', 'pass']], 'killed by signal 9 while running', []],
            'destruct' => ['2', ['Constant' => ['destruct', 'pass']], '(code 7) after it ran', []],
            'fail' => ['5', ['Silent' => ['fail', 'pass']], 'attempt 0 of Silent failed', []],
            'fail, isolated' => ['5', ['Silent' => ['fail', 'pass']], 'attempt 0 of Silent failed', $JIT],
            'cleanup' => ['2', ['Constant' => ['cleanup', 'pass']], 'attempt 0 of Constant did not clean up', []],
            'cleanup, isolated' => ['5', ['Silent' => ['cleanup', 'pass']], 'attempt 0 of Silent did not clean up', $JIT],
            'throw' => ['6', ['Teardown/end' => ['throw', 'pass']], 'attempt 0 of Teardown/end threw', []],
         ] as $action => [$index, $plan, $reason, $settings]) {
            $flaky = $run([$index, '--retry=1'], $plan, settings: $settings, project: 'Odd');
            yield assert(
               assertion: $flaky['exit'] === 0 && ($flaky['document']['suites']['flaky'] ?? null) === 1
                  && str_contains($flaky['document']['flaky'][0]['message'], $reason),
               description: "{$action}: a retry that ran it is a pass, whatever else the suite skips or does not record: {$report($flaky)}"
            );
         }

         // ? A failure its suite only counted is one too, told by the report or by what a killed process traced
         foreach ([
            'ran again' => [['Silent' => ['fail', 'pass']], [], 0],
            'skipped' => [['Silent' => ['fail', 'skip']], [], 1],
            'skipped, isolated' => [['Silent' => ['fail', 'skip']], $JIT, 1],
            'skipped, after an exit' => [['Silent' => ['fail', 'skip'], 'Silent/3' => ['exit', 'pass']], [], 1],
            'skipped, after a SIGKILL' => [['Silent' => ['fail', 'skip'], 'Silent/3' => ['crash', 'pass']], [], 1],
            'skipped, after a SIGKILL, isolated' => [['Silent' => ['fail', 'skip'], 'Silent/3' => ['crash', 'pass']], $JIT, 1],
         ] as $moment => [$plan, $settings, $code]) {
            $counted = $run(['5', '--retry=1'], $plan, environment: ['COUNT' => '1'], settings: $settings, project: 'Odd');
            yield assert(
               assertion: $counted['exit'] === $code && ($counted['document']['suites']['flaky'] ?? null) === 1 - $code
                  && ($code === 1 || $counted['document']['flaky'][0]['message'] === 'The suite counted a failure and recorded no case for it.'),
               description: "a failure without a record, {$moment}: {$report($counted)}"
            );
         }
         if ($root) {
            yield (new Assertion(description: 'a worker that lost its report: root writes where nobody may'))->skip();
         }
         // ? What a killed process traced of a failure before is an excerpt: it wrote it again for each case
         $long = $run(['2', '--retry=1'], ['Two' => ['verbose'], 'Two/3' => ['crash']]);
         $message = $long['document']['retry']['failed'][0]['failures'][0]['message'] ?? '';
         yield assert(
            assertion: $long['exit'] === 1 && str_contains($message, str_repeat('x', 1_000) . '…')
               && str_contains($message, str_repeat('x', 1_001)) === false && str_contains($message, '— then: Worker process killed by signal 9'),
            description: 'the trace keeps an excerpt of a long failure: ' . strlen($message) . " {$report($long)}"
         );

         // # 7. Any way a suite can fail
         foreach ([
            'throw' => 'attempt 0 of Two threw',
            'exit' => 'exited abruptly',
            'fatal' => 'Allowed memory size',
            'crash' => 'killed by signal 9',
         ] as $action => $reason) {
            $flaky = $run(['--retry=1'], ['Two' => [$action, 'pass']]);
            $red = $run(['--retry=1', '--parallel=2'], ['Two' => [$action]]);
            yield assert(
               assertion: $flaky['exit'] === 0 && $attempts($flaky, 'Two') === 2
                  && ($flaky['document']['suites'] ?? null) === ['total' => 6, 'failed' => 0, 'skipped' => 0, 'passed' => 5, 'flaky' => 1]
                  && ($flaky['document']['cases']['total'] ?? null) === 18
                  && str_contains($flaky['document']['flaky'][0]['message'], $reason)
                  && $red['exit'] === 1 && $attempts($red, 'Two') === 2
                  && ($red['document']['suites']['failed'] ?? null) === 1,
               description: "{$action}: run again like any failure, flaky when it then passes, failed when it does not: {$report($flaky)} {$report($red)}"
            );
         }

         // # 8. Three failed suites are retried, four are not
         $three = $run(['--retry=1', '--parallel=2'], ['One' => ['fail', 'pass'], 'Two' => ['fail', 'pass'], 'Three' => ['fail', 'pass']]);
         $broken = ['One' => ['fail', 'pass'], 'Two' => ['fail', 'pass'], 'Three' => ['fail', 'pass'], 'Four' => ['fail', 'pass']];
         $four = $run(['--retry=1', '--parallel=2'], $broken);
         $human = $run(['--retry=1'], $broken, agent: false);
         $shard = $run(['--retry=1', '--shard=1/2'], $broken);
         yield assert(
            assertion: $three['exit'] === 0 && $three['document']['suites']['flaky'] === 3 && $three['document']['suites']['passed'] === 3
               && $four['exit'] === 1 && count($four['events']) === 12
               && $four['document']['suites'] === ['total' => 6, 'failed' => 4, 'skipped' => 0, 'passed' => 2, 'flaky' => 0]
               && $four['document']['retry'] === [
                  'limit' => 1, 'refusal' => '4 suites failed, more than the 3 a run may retry: none of them was run again.', 'failed' => [],
               ]
               && $human['exit'] === 1 && count($human['events']) === 12
               && str_contains($human['stdout'], '[test] --retry: 4 suites failed, more than the 3 a run may retry')
               // ? A shard counts as one run: only two of the four are in it
               && $shard['exit'] === 0 && $shard['document']['suites']['flaky'] === 2,
            description: "more than three failed suites are not retried, and the run says why: {$report($three)} {$report($four)} {$report($shard)}"
         );

         // ? What a shard leaves out is skipped, with the option too
         $part = $run(['--retry=1', '--shard=2/2'], ['Two' => ['fail', 'pass']], agent: false);
         yield assert(
            assertion: $part['exit'] === 0 && str_contains($part['stderr'], '[test] PASSED — 6 suites: 0 failed, 3 skipped, 2 passed, 1 flaky'),
            description: "the verdict of a shard counts the suites of the others as skipped: {$part['stderr']}"
         );

         // # 9. The human output
         $flaky = $run(['--retry=1'], ['Two' => ['fail', 'pass']], agent: false);
         $red = $run(['--retry=1'], ['Two' => ['fail']], agent: false);
         $green = $run(['--retry=1'], [], agent: false);
         yield assert(
            assertion: $flaky['exit'] === 0
               && str_contains($flaky['stdout'], '[test] retry 1 of 1: (2) projects/App/tests/Two/ ran again, alone')
               && str_contains($flaky['stdout'], "(2) projects/App/tests/Two/ — passed on retry 1 of 1\n      first failure: 1.2-act: attempt 0 of Two failed")
               && str_contains($flaky['stdout'], '1 flaky')
               && str_contains($flaky['stderr'], '[test] PASSED — 6 suites: 0 failed, 0 skipped, 5 passed, 1 flaky')
               && $red['exit'] === 1
               && str_contains($red['stdout'], 'first attempt: 1.2-act: attempt 0 of Two failed')
               && str_contains($red['stdout'], 'retry 1 of 1: 1.2-act: attempt 1 of Two failed')
               && str_contains($red['stderr'], '[test] FAILED — 6 suites: 1 failed, 0 skipped, 5 passed')
               && $green['exit'] === 0
               && str_contains($green['stdout'] . $green['stderr'], 'flaky') === false,
            description: "the summary and the verdict name a flaky suite apart, and only then: {$flaky['stdout']} {$flaky['stderr']} {$red['stdout']}"
         );

         // # 10. GitHub Actions
         $summary = "{$directory}/summary.md";
         file_put_contents($summary, "# Before\n");
         $flaky = $run(['--retry=1'], ['Two' => ['fail', 'pass']], environment: ['GITHUB_ACTIONS' => 'true', 'GITHUB_STEP_SUMMARY' => $summary]);
         $written = (string) file_get_contents($summary);
         $red = $run(['--retry=1'], ['Two' => ['fail']], environment: ['GITHUB_ACTIONS' => 'true', 'GITHUB_STEP_SUMMARY' => $summary]);
         $kept = (string) file_get_contents($summary);
         // ? A container cell knows the summary file, not that it is on GitHub
         $cell = $run(['--retry=1'], ['Two' => ['fail', 'pass']], agent: false, environment: ['GITHUB_STEP_SUMMARY' => $summary]);
         $away = $run(['--retry=1'], ['Two' => ['fail', 'pass']]);
         $lost = $run(['--retry=1'], ['Two' => ['fail', 'pass']], environment: ['GITHUB_STEP_SUMMARY' => "{$directory}/none/summary.md"]);
         $warning = '::warning title=Flaky test suite::projects/App/tests/Two/ failed, then passed on retry 1 of 1: 1.2-act: attempt 0 of Two failed';
         yield assert(
            assertion: $flaky['exit'] === 0 && $flaky['document'] !== null && str_contains($flaky['stderr'], $warning)
               && str_starts_with($written, "# Before\n- **Flaky test suite** `projects/App/tests/Two/`")
               && substr_count($written, "\n") === 2
               && $red['exit'] === 1 && str_contains($red['stderr'], '::warning') === false && $kept === $written
               && str_contains($cell['stderr'], $warning) && substr_count((string) file_get_contents($summary), "\n") === 3
               && str_contains($away['stderr'], '::warning') === false
               && $lost['exit'] === 0 && str_contains($lost['stderr'], 'the job summary could not be written'),
            description: "on GitHub a flaky suite is also a warning and a line of the job summary: {$flaky['stderr']} {$written} {$lost['stderr']}"
         );

         // # 11. The durations are the ones of the attempt that passed
         $ledger = "{$directory}/durations.json";
         $timed = $run(['--retry=1', "--durations-out={$ledger}"], ['Two' => ['fail', 'slow']]);
         $durations = json_decode((string) @file_get_contents($ledger), true)['durations'] ?? [];
         $key = array_values(array_filter(array_keys($durations), static fn (string $suite): bool => str_contains($suite, 'Two')))[0] ?? '';
         yield assert(
            assertion: $timed['exit'] === 0 && count($durations) === 6 && ($durations[$key] ?? 0.0) >= 700.0,
            description: 'the ledger keeps the 700 ms of the attempt that passed: ' . json_encode($durations)
         );

         // # 12. Every scope
         foreach (['bootgly' => 'Bootgly', 'console' => 'Console', 'web' => 'Web'] as $flag => $platform) {
            $flaky = $run(["--{$flag}", '--retry=1'], [$platform => ['fail', 'pass']]);
            yield assert(
               assertion: $flaky['exit'] === 0 && $attempts($flaky, $platform) === 2
                  && ($flaky['document']['suites'] ?? null) === ['total' => 1, 'failed' => 0, 'skipped' => 0, 'passed' => 0, 'flaky' => 1]
                  && $flaky['document']['flaky'][0]['directory'] === "{$platform}/Demo/",
               description: "--{$flag} retries the suites of its own registry: {$report($flaky)}"
            );
         }

         // # 13. Refusals: by name, before any suite runs
         foreach ([
            '--retry' => '--retry requires how many times',
            '--retry=' => "Invalid --retry value ''",
            '--retry=0' => "Invalid --retry value '0'",
            '--retry=-1' => "Invalid --retry value '-1'",
            '--retry=two' => "Invalid --retry value 'two'",
            '--retry=99999999999999999999' => 'it does not fit an integer',
            '--retry=1 --fail-fast' => 'Drop --retry or --fail-fast',
            '--retry=1 --coverage-merge=none.json' => 'drop execution flags',
         ] as $arguments => $reason) {
            foreach ([true, false] as $agent) {
               $refused = $run(explode(' ', $arguments), ['Two' => ['fail', 'pass']], agent: $agent);
               yield assert(
                  assertion: $refused['exit'] === 1 && $refused['events'] === [] && str_contains($refused['stderr'], $reason),
                  description: "{$arguments} is refused by name: {$report($refused)}"
               );
            }
         }
      }
      finally {
         remove_recursively($directory);
      }
   }
);
