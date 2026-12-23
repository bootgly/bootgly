<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use const PHP_EOL;
use const PHP_INT_MAX;
use function array_column;
use function array_fill;
use function array_map;
use function assert;
use function count;
use function implode;
use function json_encode;
use function range;
use function str_contains;
use function str_repeat;
use function strlen;
use function substr_count;
use InvalidArgumentException;

use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites\Retries;


return new Test(
   description: 'Retries: holds the failed suites of a run, judges each retry and reports the flaky ones apart',

   test: function () {
      // ! One case record and one suite report, as a pool worker writes them
      $record = static fn (string $file, string $status, array $results = [], string $description = '', string $message = ''): array => [
         'case' => (int) $file, 'file' => $file, 'status' => $status, 'results' => $results,
         'description' => $description, 'message' => $message,
      ];
      $report = static fn (int $index, bool $failed, array $records = [], array $more = []): array => $more + [
         'index' => $index, 'directory' => "tests/S{$index}/", 'failed' => $failed,
         'passed' => $failed ? 0 : 1, 'skipped' => 0, 'records' => $records,
      ];

      // # Limit
      $accepted = array_map(Retries::parse(...), ['1', '12', ' 3 ']);
      $accepted[] = Retries::parse((string) PHP_INT_MAX);
      $refused = [];
      // ! The last two do not fit an integer: the cast would stop at the largest one
      foreach (['', '0', '-1', '+1', '1.5', 'two', '1x', "1\n2", '9223372036854775808', '99999999999999999999'] as $value) {
         try {
            Retries::parse($value);
         }
         catch (InvalidArgumentException $Exception) {
            $refused[] = str_contains($Exception->getMessage(), "Invalid --retry value '{$value}'");
         }
      }
      $guarded = false;
      try {
         new Retries(0);
      }
      catch (InvalidArgumentException) {
         $guarded = true;
      }
      yield assert(
         assertion: $accepted === [1, 12, 3, PHP_INT_MAX] && $refused === array_fill(0, 10, true) && $guarded,
         description: '--retry takes a positive integer and names any other value'
      );

      // # A run where nothing failed
      $Retries = new Retries(1);
      $held = $Retries->hold($report(1, false));
      yield assert(
         assertion: $held === false && $Retries->pending === [] && $Retries->reports === [] && $Retries->refusal === null
            && $Retries->flaky === [] && $Retries->failed === [] && $Retries->format() === ''
            && $Retries->annotate() === [] && $Retries->digest() === [],
         description: 'a suite that passed is not held, and there is nothing to report'
      );

      // # Failed, then passed
      $Retries = new Retries(2);
      $first = $report(4, true, [
         $record('1.1-a', 'passed', [true]),
         $record('1.2-b', 'failed', [true, false], 'the second one', 'was false'),
         $record('1.3-c', 'failed', [false], 'a later failure'),
      ]);
      $held = $Retries->hold($first);
      $second = $Retries->judge($report(4, true, [$record('1.2-b', 'failed', [false])]));
      $pending = array_column($Retries->pending, 'limit', 'index');
      $passing = $report(4, false, [$record('1.2-b', 'passed', [true, true]), $record('1.3-c', 'passed', [true])]);
      $third = $Retries->judge($passing);
      yield assert(
         assertion: $held && $second === false && $pending === [4 => 2] && $third
            && $Retries->recovered === 1 && $Retries->reports === [['flaky' => true] + $passing] && $Retries->failed === []
            && $Retries->flaky === [[
               'index' => 4, 'directory' => 'tests/S4/', 'declared' => false, 'retry' => 2, 'limit' => 2,
               'case' => 1, 'file' => '1.2-b', 'message' => 'the second one (was false)',
            ]],
         description: 'a suite that passed on its second retry is flaky, counts by that attempt, and keeps its first failure: ' . json_encode($Retries->flaky)
      );
      $text = $Retries->format();
      yield assert(
         assertion: str_contains($text, '(4) tests/S4/ — passed on retry 2 of 2')
            && str_contains($text, 'first failure: 1.2-b: the second one (was false)'),
         description: "the summary names the flaky suite and its first failure: {$text}"
      );

      // # Failed every time
      $Retries = new Retries(1);
      $first = $report(2, true, [], ['cases' => [
         ['case' => 1, 'file' => '1.1-a', 'status' => 'passed', 'message' => null],
         ['case' => 2, 'file' => '1.2-b', 'status' => 'failed', 'message' => 'from the document'],
      ]]);
      $Retries->hold($first);
      $Retries->judge($report(2, true, [], ['failures' => ['(suite): Worker process killed by signal 9.']]));
      yield assert(
         assertion: $Retries->flaky === [] && $Retries->reports === [$first + ['flaky' => false]]
            && $Retries->failed === [['index' => 2, 'directory' => 'tests/S2/', 'declared' => false, 'limit' => 1, 'failures' => [
               ['case' => 2, 'file' => '1.2-b', 'message' => 'from the document'],
               ['case' => 0, 'file' => '', 'message' => 'Worker process killed by signal 9.'],
            ]]],
         description: 'a suite that never passed counts by its first attempt and lists the failure of each one: ' . json_encode($Retries->failed)
      );
      $text = $Retries->format();
      yield assert(
         assertion: str_contains($text, 'first attempt: 1.2-b: from the document')
            && str_contains($text, 'retry 1 of 1: (suite): Worker process killed by signal 9.'),
         description: "the summary tells the first attempt from the retry: {$text}"
      );

      // # A retry that did not prove what had failed
      // ! The rule in one table: what the first attempt did, what the retry did, and whether that proves it.
      //   `reached` tells of the cases a runner does not record, `death` how the process ended
      $a = $record('1.1-a', 'passed', [true]);
      $b = $record('1.2-b', 'passed', [true, true]);
      $broken = [$a, $record('1.2-b', 'failed', [true, false])];
      $failed = [$a, $record('1.2-b', 'failed')];
      $in = static fn (int $case, null|string $file): array => ['death' => ['case' => $case, 'file' => $file, 'message' => 'died']];
      $nowhere = $in(0, '');
      $unreached = ['message' => Suite::UNREACHED] + $record('1.2-b', 'skipped');
      // ! The last result of a case that threw stands for what it threw
      $threw = static fn (array $results): array => [$a, ['thrown' => true] + $record('1.2-b', 'failed', [...$results, false])];
      $ran = static fn (array $results): array => [$a, $record('1.2-b', 'passed', $results)];
      $suite = $record('', 'failed', message: 'the suite failed');
      // ! The same file listed twice, as the cases 1 and 2
      $twin = ['case' => 2] + $b;
      $counted = ['unrecorded' => 1, 'reached' => ['1.2-b' => false]];
      $verdicts = [];
      foreach ([
         // ? What had failed ran and passed
         'passed' => [$broken, [$b], true],
         'another assertion skipped' => [$broken, [$record('1.2-b', 'passed', [null, true, null])], true],
         'another case skipped' => [$broken, [$record('1.1-a', 'skipped'), $b], true],
         'only reached' => [$broken, [], true, [], ['reached' => ['1.1-a' => [true], '1.2-b' => [true, true]]]],
         'failed by its runner' => [$failed, [$a, $record('1.2-b', 'passed', [true])], true],
         // ? It did not run
         'the case skipped' => [$broken, [$a, $record('1.2-b', 'skipped')], false],
         'the assertion skipped' => [$broken, [$record('1.2-b', 'passed', [true, null])], false],
         'ended at a skip before it' => [$broken, [$record('1.2-b', 'passed', [null])], false],
         'ended before it' => [$broken, [$record('1.2-b', 'passed', [true])], false],
         'asserted nothing' => [$failed, [$a, $record('1.2-b', 'passed')], false],
         'not in the retry' => [$broken, [$a], false],
         'reached, not ended' => [$broken, [$a], false, [], ['reached' => ['1.2-b' => false]]],
         'reached, the assertion skipped' => [$broken, [], false, [], ['reached' => ['1.2-b' => [true, null]]]],
         'failed by its runner, then an assertion skipped' => [$failed, [$a, $record('1.2-b', 'passed', [true, null])], false],
         'the second of two failures skipped' => [
            [$record('1.1-a', 'failed', [false]), $record('1.2-b', 'failed', [false])], [$a, $record('1.2-b', 'skipped')], false,
         ],
         // ? It threw: no assertion of it was false
         'threw after its last assertion' => [$threw([true]), $ran([true]), true],
         'threw between two assertions' => [$threw([true]), $ran([true, true]), true],
         'threw, a later assertion skipped' => [$threw([true]), $ran([true, true, null]), true],
         'threw, the same skipped' => [$threw([null, true]), $ran([null, true]), true],
         'threw, the assertion there skipped' => [$threw([true]), $ran([true, null]), false],
         'threw after its last assertion, one skipped' => [$threw([true, true]), $ran([true, null]), false],
         'threw, then ended before that' => [$threw([true, true]), $ran([true]), false],
         'threw before it asserted, then asserted' => [$threw([]), $ran([true]), true],
         'threw before it asserted, then asserted nothing' => [$threw([]), $ran([]), false],
         // ? Its runner passed it, but it gave up at a `yield null`
         'failed by its runner, then given up' => [$failed, $ran([true]), false, [], ['reached' => ['1.2-b' => false]]],
         'given up after the assertion' => [[$record('1.2-b', 'failed', [false])], $ran([true]), true, [], ['reached' => ['1.2-b' => false]]],
         'given up before the assertion' => [$broken, $ran([true]), false, [], ['reached' => ['1.2-b' => false]]],
         // ? One file is two cases: both have to prove it
         'one of two, both passed' => [[...$broken, $twin], [$a, $b, $twin], true],
         'one of two, the first skipped' => [[...$broken, $twin], [$a, $record('1.2-b', 'skipped'), $twin], false],
         'one of two, the second skipped' => [[...$broken, $twin], [$a, $b, ['status' => 'skipped'] + $twin], false],
         'one of two, its assertion skipped' => [[...$broken, $twin], [...$ran([true, null]), $twin], false],
         'one of two, ended before it' => [[...$broken, $twin], [...$ran([true]), $twin], false],
         'died nobody knows where, one of two skipped before' => [
            [$a, $b, ['status' => 'skipped'] + $twin], [$a, $record('1.2-b', 'skipped'), ['status' => 'skipped'] + $twin], false, $nowhere,
         ],
         'died nobody knows where, one of two with a new assertion skipped' => [
            $ran([true]), [...$ran([true]), ['results' => [true, null]] + $twin], false, $nowhere,
         ],
         // ? A `retest` is the same case again: its last record has the results of both
         'passed, and its retest too' => [$broken, [...$ran([true]), $b], true],
         // ? The suite counted a failure and recorded none
         'counted, then all ran' => [[$a], [$a, $b], true, $counted],
         'counted, then a case skipped' => [[$a], [$a, $record('1.2-b', 'skipped')], false, $counted],
         'counted, then died in another case' => [[], [$record('1.1-a', 'passed', [true]), $record('1.2-b', 'skipped')], false, $counted + $in(1, '1.1-a')],
         'counted, then the same skipped' => [[$a, $record('1.2-b', 'skipped')], [$a, $record('1.2-b', 'skipped')], true, ['unrecorded' => 1]],
         // ? The process died in a case
         'died in a case that then ran' => [[$a], [$a, $b], true, $in(2, '1.2-b')],
         'died in a case, another skipped' => [[], [$record('1.1-a', 'skipped'), $b], true, $in(2, '1.2-b')],
         'died in a case then skipped' => [[$a], [$a, $record('1.2-b', 'skipped')], false, $in(2, '1.2-b')],
         'died in a case, an assertion of it skipped' => [[$a], [$a, $record('1.2-b', 'passed', [true, null])], false, $in(2, '1.2-b')],
         'died in a case not in the retry' => [[$a], [$a], false, $in(2, '1.2-b')],
         'died after a failure then skipped' => [
            [$record('1.1-a', 'failed', [false])], [$record('1.1-a', 'skipped'), $b], false, $in(2, '1.2-b'),
         ],
         // ? Nobody knows in which case, or it had run them all
         'died nobody knows where' => [[], [$a, $b], true, $nowhere],
         'died nobody knows where, a case skipped' => [[], [$a, $record('1.2-b', 'skipped')], false, $nowhere],
         'died nobody knows where, an assertion skipped' => [[], [$a, $record('1.2-b', 'passed', [true, null])], false, $nowhere],
         'died after them all' => [[$a, $b], [$a, $b], true, $nowhere],
         'died after them all, a case skipped' => [[$a, $b], [$a, $record('1.2-b', 'skipped')], false, $nowhere],
         'died after them all, a case not in the retry' => [[$a, $b], [$a], false, $nowhere],
         'died after them all, the same skipped' => [
            [$record('1.1-a', 'skipped'), $record('1.2-b', 'passed', [true, null])],
            [$record('1.1-a', 'skipped'), $record('1.2-b', 'passed', [true, null])], true, $nowhere,
         ],
         'died after them all, one more assertion skipped' => [
            [$a, $record('1.2-b', 'passed', [true, null])], [$a, $record('1.2-b', 'passed', [null, null])], false, $nowhere,
         ],
         'died after them all, a new assertion skipped' => [[$a], [$record('1.1-a', 'passed', [true, null])], false, $nowhere],
         'died after them all, one asserts nothing' => [[$a, $record('1.2-b', 'passed')], [$a, $record('1.2-b', 'passed')], true, $nowhere],
         // ? A case that was not reached, or did not end, may be the one it died in
         'died nobody knows where, one not reached then skipped' => [[$a, $unreached], [$a, $record('1.2-b', 'skipped')], false, $nowhere],
         'died nobody knows where, one not reached then ran' => [[$a, $unreached], [$a, $b], true, $nowhere],
         'died nobody knows where, one not ended then skipped' => [
            [$a], [$a, $record('1.2-b', 'skipped')], false, $nowhere + ['reached' => ['1.2-b' => false]],
         ],
         // ? The failure was outside every case
         'the suite failed, then cases ran' => [[], [$a, $record('1.2-b', 'skipped')], true],
         'the suite failed, then every case skipped' => [[], [$record('1.1-a', 'skipped'), $record('1.2-b', 'skipped')], false],
         'the suite failed and has no case' => [[], [], true],
         'the suite failed, then had no case' => [[$suite, $unreached], [], false],
         'the suite failed after them, then ran them' => [[$a, $b, $suite], [$a, $b], true],
         'the suite failed after them, then skipped one' => [[$a, $b, $suite], [$a, $record('1.2-b', 'skipped')], true],
         'the suite failed after them, then stopped before one' => [[$a, $b, $suite], [$a, $unreached], false],
         'the suite failed after them, then one is not there' => [[$a, $b, $suite], [$a], false],
         'the suite failed after one, then stopped there' => [[$a, $unreached, $suite], [$a, $unreached], true],
         'the suite failed after them, only reached' => [
            [$suite], [], true, ['reached' => ['1.1-a' => [true]]], ['reached' => ['1.1-a' => [true]]],
         ],
         'died outside them, then stopped before one' => [[$a, $b], [$a, $unreached], false, $in(0, null)],
         'died outside them, a case skipped' => [[$a], [$a, $record('1.2-b', 'skipped')], true, $in(0, null)],
         'died outside them, then every case skipped' => [[], [$record('1.1-a', 'skipped')], false, $in(0, null)],
      ] as $name => $row) {
         [$before, $after, $expected] = $row;
         $Retries = new Retries(1);
         $Retries->hold($report(1, true, $before, $row[3] ?? []));
         $verdict = $Retries->judge($report(1, false, $after, $row[4] ?? []));
         $reason = $Retries->failed[0]['failures'][1]['message'] ?? '';
         $verdicts[$name] = $verdict === $expected
            && ($Retries->flaky !== []) === $expected
            && str_contains($reason, 'skipped what had failed') === ($expected === false);
      }
      yield assert(
         assertion: $verdicts === array_map(static fn (): bool => true, $verdicts),
         description: 'a retry passes only when it proves that what had failed ran again: ' . json_encode($verdicts)
      );

      // ! What failed in any attempt before it, not in the first one alone, nor in the last
      $outcomes = [];
      foreach ([
         'the first failure skipped in the end' => [$report(1, true, $broken), $report(1, true, [], $in(1, '1.1-a')), [$a, $record('1.2-b', 'skipped')]],
         'the second failure skipped in the end' => [$report(1, true, $broken), $report(1, true, [$record('1.1-a', 'failed', [false])]), [$record('1.1-a', 'skipped'), $b]],
         'both proven' => [$report(1, true, $broken), $report(1, true, [$record('1.1-a', 'failed', [false])]), [$a, $b]],
      ] as $name => [$one, $two, $last]) {
         $Retries = new Retries(2);
         $Retries->hold($one);
         $Retries->judge($two);
         $outcomes[$name] = $Retries->judge($report(1, false, $last));
      }
      yield assert(
         assertion: $outcomes === [
            'the first failure skipped in the end' => false, 'the second failure skipped in the end' => false, 'both proven' => true,
         ],
         description: 'the last retry has to prove the failures of every attempt before it: ' . json_encode($outcomes)
      );

      // ! A death is a failure of its own: no declared case forgives it, and it is named beside the one before it
      $dead = $report(1, true, $broken, ['retries' => [2 => 1], 'stdout' => 'printed', 'stderr' => 'printed'] + $nowhere);
      $Declared = new Retries;
      $Whole = new Retries(1);
      $final = $Declared->hold($dead) === false && $Declared->pending === [];
      $Whole->hold($dead);
      $Whole->judge($report(1, false, [$a, $b], ['stdout' => 'printed', 'stderr' => 'printed']));
      yield assert(
         assertion: $final && array_column($Whole->pending, 'case') === [0]
            && $Whole->flaky[0]['file'] === '1.2-b' && str_contains($Whole->flaky[0]['message'], '— then: died'),
         description: 'a process that died makes its suite final, or run again whole: ' . json_encode($Whole->flaky)
      );
      yield assert(
         assertion: isset($Whole->held[1]['stdout'], $Whole->held[1]['stderr']) === false && isset($Whole->reports[0]['stdout'], $Whole->reports[0]['stderr']) === false
            && $Whole->recovered === 1,
         description: 'the output of an attempt is not kept until the run ends'
      );
      $unknown = false;
      try {
         new Retries(1)->judge($report(1, false));
      }
      catch (InvalidArgumentException) {
         $unknown = true;
      }
      yield assert(assertion: $unknown, description: 'a retry of a suite that did not fail is refused');

      // # Ceiling
      $counts = [];
      foreach ([3, 4] as $failed) {
         $Retries = new Retries(1);
         // ! A pool reports its suites as they end, in any order
         foreach (range($failed, 1) as $index) {
            $Retries->hold($report($index, true));
         }
         $counts[$failed] = [array_column($Retries->pending, 'index'), $Retries->refusal, array_column($Retries->reports, 'flaky'), $Retries->failed];
      }
      yield assert(
         assertion: $counts[3] === [[1, 2, 3], null, [false, false, false], []]
            && $counts[4] === [[], '4 suites failed, more than the 3 a run may retry: none of them was run again.', [false, false, false, false], []]
            && str_contains($Retries->format(), $counts[4][1]),
         description: 'three failed suites run again in the order of the run, four do not, and the run says why: ' . json_encode($counts)
      );

      // # Cases that declare their own retry
      // ! Two of them failed in suite 5, and the document has the three cases of it
      $entry = static fn (int $case, string $status, string $message = ''): array => [
         'case' => $case, 'file' => "1.{$case}-x", 'status' => $status, 'message' => $message,
      ];
      $failing = $report(5, true, [
         $record('1.1-x', 'failed', [false], message: 'one'), ['case' => 2] + $record('1.2-x', 'passed', [true]),
         ['case' => 3] + $record('1.3-x', 'failed', [false], message: 'three'),
      ], ['retries' => [1 => 1, 3 => 2], 'cases' => [$entry(1, 'failed', 'one'), $entry(2, 'passed'), $entry(3, 'failed', 'three')]]);
      $attempt = static fn (int $case, bool $failed): array => $report(
         5, $failed, [['case' => $case] + $record("1.{$case}-x", $failed ? 'failed' : 'passed', [$failed === false])],
         ['cases' => [$entry($case, $failed ? 'failed' : 'passed', 'again')]]
      );
      $outcomes = [];
      foreach (['both' => true, 'one' => false] as $name => $last) {
         $Retries = new Retries;
         $final = $Retries->hold($report(6, true));
         $held = $Retries->hold($failing);
         $pending = $Retries->pending;
         $Retries->judge($attempt(3, true), 3);
         $Retries->judge($attempt(1, false), 1);
         $Retries->judge($attempt(3, $last === false), 3);
         [$counted] = $Retries->reports;
         $outcomes[$name] = [
            $final, $held, array_column($pending, 'limit', 'case'), $Retries->recovered,
            array_column($Retries->flaky, 'retry', 'case'), count($Retries->failed),
            $counted['failed'], $counted['flaky'], array_column($counted['cases'], 'status', 'case'),
         ];
      }
      yield assert(
         assertion: $outcomes === [
            'both' => [false, true, [1 => 1, 3 => 2], 1, [1 => 1, 3 => 2], 0, false, true, [1 => 'passed', 2 => 'passed', 3 => 'passed']],
            'one' => [false, true, [1 => 1, 3 => 2], 0, [1 => 1], 1, true, false, [1 => 'passed', 2 => 'passed', 3 => 'failed']],
         ],
         description: 'without a limit only the declared cases run again, and the suite is flaky when each one passed: ' . json_encode($outcomes)
      );
      $Retries = new Retries;
      $Retries->hold($failing);
      $absent = $Retries->judge($report(5, false, [['case' => 2] + $record('1.2-x', 'passed', [true])]), 1);
      yield assert(
         assertion: $absent === false && $Retries->flaky === [],
         description: 'a retry that has no record of the case proves nothing'
      );
      $Retries = new Retries(1);
      foreach (range(1, 4) as $index) {
         $Retries->hold($report($index, true));
      }
      $Retries->hold($failing);
      yield assert(
         assertion: array_column($Retries->pending, 'case') === [1, 3] && $Retries->refusal !== null,
         description: 'the limit of three refuses suites, never a case that declares its retry'
      );

      // # Text that is not the runner's
      $Retries = new Retries(1);
      $Retries->hold($report(1, true, [
         $record('1.1-a', 'failed', [false], "50% \e[31mred\e[0m\n::error::x `code` \u{202E}bidi " . str_repeat('é', 400)),
      ]));
      $Retries->judge($report(1, false, [$record('1.1-a', 'passed', [true])]));
      [$command] = $Retries->annotate();
      [$item] = $Retries->digest();
      $text = $Retries->format();
      yield assert(
         assertion: str_contains($command, "\n") === false && str_contains($command, '50%25 red ::error::x')
            && substr_count($command, '::warning title=Flaky test suite::') === 1
            && str_contains($item, "\n") === false && str_contains($item, "'code'") && substr_count($item, '`') === 4
            && str_contains($text . $command . $item, "\e") === false && str_contains($text . $command . $item, "\u{202E}") === false
            && strlen($command) < 900 && str_contains($command, '…')
            && substr_count($text, PHP_EOL) === 3,
         description: 'a failure message stays one plain line in the summary, the warning and the job summary: ' . implode(' | ', [$command, $item])
      );
   }
);
