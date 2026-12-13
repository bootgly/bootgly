<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers;
use Bootgly\ACI\Logs\Handlers\Stream;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Outputs;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\ACI\Tests\Suites;


return new Test(
   description: 'Suite: the output level decides how deep the list goes — a passing case and a skip print nothing at suite level, one line at case level and every assertion at assertion level; a failed case prints in full at every level, framed once by the suite header',

   test: new Assertions(Case: function (): Generator {
      // ! Save the runner's global state — the probes run under a level of their own
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $output = Suite::$output;
      $width = Suite::$width;
      $count = Suites::$count;
      $assertions = Assertions::$count;
      $enabled = Results::$enabled;
      $Observer = Suite::$Observer;
      $segments = Display::$segments;

      // ! One probe Suite: a passing case (carrying a Separator), two failing cases (one
      //   plain-closure capturing ob_start() debug output, unless $failing is false) and a skip.
      //   Both the Suite and its Testers log into one memory stream.
      $probe = static function (Outputs $Level, bool $failing = true): string {
         Suite::$output = $Level;
         Suites::$count = 7;
         $Memory = fopen('php://memory', 'w+b');
         assert($Memory !== false);
         $Handlers = (new Handlers)->push(new Stream($Memory));

         $Suite = new Suite(tests: [], autoReport: true, exitOnFailure: false, suiteName: 'Output probe');
         $Suite->Logger->Handlers = $Handlers;
         // ! The header autoboot() opens every suite with
         $Suite->separate(header: $Suite->name);

         $cases = [
            1 => new Test(
               description: 'passing probe',
               Separator: new Separator(line: 'probe group', left: 'probe left', header: 'probe header'),
               test: new Assertions(Case: function (): Generator {
                  yield (new Assertion(description: 'alpha check'))->expect(1)->to->be(1)->assert();
                  yield (new Assertion(description: 'beta check'))->expect(2)->to->be(2)->assert();
               })
            ),
         ];
         if ($failing) {
            $cases[2] = new Test(
               description: 'failing probe',
               test: new Assertions(Case: function (): Generator {
                  yield (new Assertion(description: 'gamma check'))->expect(3)->to->be(3)->assert();
                  yield (new Assertion(description: 'delta check'))->expect(4)->to->be(5)->assert();
               })
            );
            $cases[3] = new Test(
               description: 'second failing probe with debug dump',
               test: static function (): bool {
                  echo "probe captured debug\n";

                  return false;
               }
            );
         }
         foreach ($cases as $case => $Test) {
            $Test->index(case: $case, file: "{$case}.1-probe");
            $Tester = $Suite->test($Test);
            if ($Tester !== null) {
               $Tester->Logger->Handlers = $Handlers;
               $Tester->test();
            }
         }
         $Suite->case = 4;
         $Suite->skip('(probe skip)', '4.1-probe');
         $Suite->summarize();

         rewind($Memory);
         $logged = (string) stream_get_contents($Memory);
         fclose($Memory);

         return $logged;
      };

      try {
         // @ Static default contract: Suites driven outside the runner keep Outputs::Assertion
         $defaults = (new ReflectionClass(Suite::class))->getDefaultProperties();

         yield (new Assertion(description: 'Suite::$output defaults to Outputs::Assertion for callers outside the runner'))
            ->expect($defaults['output'] ?? null)
            ->to->be(Outputs::Assertion)
            ->assert();

         // ! The list view, no JSON document, no exit at the failing case
         Suite::$exitOnFailure = false;
         Suite::$quiet = false;
         Suite::$Observer = null;
         Results::$enabled = false;
         Display::show(Display::MESSAGE);

         // @ Suite level
         $logged = $probe(Outputs::Suite);
         $header = strpos($logged, 'Output probe');
         $fail = strpos($logged, 'FAIL');

         yield (new Assertion(description: 'suite level: a passing case, its Separator, its assertions and a skip print nothing'))
            ->expect([
               str_contains($logged, ' PASS '),
               str_contains($logged, 'SKIP'),
               str_contains($logged, 'alpha check'),
               str_contains($logged, 'probe group'),
               str_contains($logged, 'probe left'),
               str_contains($logged, 'probe header'),
            ])
            ->to->be([false, false, false, false, false, false])
            ->assert();

         yield (new Assertion(description: 'suite level: failed cases print in full — lines, assertions, messages and captured debug output'))
            ->expect([
               $fail !== false,
               str_contains($logged, 'gamma check'),
               str_contains($logged, 'delta check'),
               str_contains($logged, '↪️'),
               str_contains($logged, 'probe captured debug'),
            ])
            ->to->be([true, true, true, true, true])
            ->assert();

         yield (new Assertion(description: 'suite level: the suite header frames multiple failures only once, before the first, and the suite summary block is the runner\'s'))
            ->expect([
               substr_count($logged, 'Output probe'),
               $header !== false && $fail !== false && $header < $fail,
               str_contains($logged, 'Test Cases:'),
            ])
            ->to->be([1, true, false])
            ->assert();

         $logged = $probe(Outputs::Suite, failing: false);

         yield (new Assertion(description: 'suite level: a suite without a failure prints nothing of its own (Separators included) — ' . json_encode($logged)))
            ->expect($logged)
            ->to->be('')
            ->assert();

         // @ Case level
         $logged = $probe(Outputs::Case);

         yield (new Assertion(description: 'case level: the header, Separator, one line per case and the summary — no assertion of a passing case'))
            ->expect([
               str_contains($logged, 'Output probe'),
               str_contains($logged, 'probe group'),
               str_contains($logged, 'probe left'),
               str_contains($logged, 'probe header'),
               str_contains($logged, ' PASS '),
               str_contains($logged, 'SKIP'),
               str_contains($logged, 'Test Cases:'),
               str_contains($logged, 'alpha check'),
            ])
            ->to->be([true, true, true, true, true, true, true, false])
            ->assert();

         yield (new Assertion(description: 'case level: failed cases still print assertions, messages and captured debug output'))
            ->expect([
               str_contains($logged, 'FAIL'),
               str_contains($logged, 'gamma check'),
               str_contains($logged, 'delta check'),
               str_contains($logged, 'probe captured debug'),
            ])
            ->to->be([true, true, true, true])
            ->assert();

         // @ Assertion level (the default)
         $logged = $probe(Outputs::Assertion);

         yield (new Assertion(description: 'assertion level: every assertion of a passing case prints too'))
            ->expect([str_contains($logged, ' PASS '), str_contains($logged, 'alpha check'), str_contains($logged, 'beta check')])
            ->to->be([true, true, true])
            ->assert();

         // @ A Throwable that escaped the cases, at suite level (including after an earlier failure)
         Suite::$output = Outputs::Suite;
         Suites::$count = 8;
         $Memory = fopen('php://memory', 'w+b');
         assert($Memory !== false);
         $Handlers = (new Handlers)->push(new Stream($Memory));
         $Suite = new Suite(tests: [], autoReport: true, exitOnFailure: false, suiteName: 'Abort probe');
         $Suite->Logger->Handlers = $Handlers;
         $FirstFail = new Test(description: 'pre-abort failure', test: static fn (): bool => false);
         $FirstFail->index(case: 1, file: '1.1-pre-abort');
         $Tester = $Suite->test($FirstFail);
         if ($Tester !== null) {
            $Tester->Logger->Handlers = $Handlers;
            $Tester->test();
         }
         $Suite->abort(new RuntimeException('probe crash'));
         rewind($Memory);
         $logged = (string) stream_get_contents($Memory);
         fclose($Memory);

         yield (new Assertion(description: 'suite level: an aborted suite after a failed case still frames with its header only once — ' . json_encode($logged)))
            ->expect([substr_count($logged, 'Abort probe'), str_contains($logged, 'FAIL'), str_contains($logged, 'probe crash'), str_contains($logged, 'Test Cases:')])
            ->to->be([1, true, true, false])
            ->assert();

         // @ Unnamed suite (`suiteName === ''`) at suite level: index fallback header frames the failure
         Suites::$count = 9;
         $Memory = fopen('php://memory', 'w+b');
         assert($Memory !== false);
         $Unnamed = new Suite(tests: [], autoReport: true, exitOnFailure: false);
         $Unnamed->Logger->Handlers = (new Handlers)->push(new Stream($Memory));
         $Unnamed->abort(new RuntimeException('unnamed crash'));
         rewind($Memory);
         $logged = (string) stream_get_contents($Memory);
         fclose($Memory);

         yield (new Assertion(description: 'suite level: an unnamed failing suite still prints an index header banner — ' . json_encode($logged)))
            ->expect([str_contains($logged, '(9)'), str_contains($logged, '===='), str_contains($logged, 'unnamed crash')])
            ->to->be([true, true, true])
            ->assert();

         // @ Post-muted-failure header framing: a first failure while Display is muted must not
         //   latch $headed, so a subsequent unmuted failure still frames once with the suite header
         Suites::$count = 10;
         $Memory = fopen('php://memory', 'w+b');
         assert($Memory !== false);
         $Handlers = (new Handlers)->push(new Stream($Memory));
         $MutedThenUnmuted = new Suite(tests: [], autoReport: true, exitOnFailure: false, suiteName: 'UnmutedAfterMute');
         $MutedThenUnmuted->Logger->Handlers = $Handlers;
         Display::show(Display::NONE);
         $First = new Test(description: 'muted first fail', test: static fn (): bool => false);
         $First->index(case: 1, file: '1.1-muted');
         $Tester = $MutedThenUnmuted->test($First);
         if ($Tester !== null) {
            $Tester->Logger->Handlers = $Handlers;
            $Tester->test();
         }
         Display::show(Display::MESSAGE);
         $Second = new Test(description: 'visible second fail', test: static fn (): bool => false);
         $Second->index(case: 2, file: '1.2-visible');
         $Tester = $MutedThenUnmuted->test($Second);
         if ($Tester !== null) {
            $Tester->Logger->Handlers = $Handlers;
            $Tester->test();
         }
         rewind($Memory);
         $logged = (string) stream_get_contents($Memory);
         fclose($Memory);

         yield (new Assertion(description: 'suite level: a failure after an earlier muted failure still prints the suite header once — ' . json_encode($logged)))
            ->expect([substr_count($logged, 'UnmutedAfterMute'), str_contains($logged, '1.2-visible')])
            ->to->be([1, true])
            ->assert();

         // @ A case that mutes Display::NONE mid-body inside an unmuted suite still prints its
         //   failure (Tester::test() restores Display::$segments before fail())
         $Memory = fopen('php://memory', 'w+b');
         assert($Memory !== false);
         $Handlers = (new Handlers)->push(new Stream($Memory));
         $CaseMuter = new Suite(tests: [], autoReport: true, exitOnFailure: false, suiteName: 'CaseMuter');
         $CaseMuter->Logger->Handlers = $Handlers;
         Display::show(Display::MESSAGE);
         $MuteFail = new Test(
            description: 'mutes mid-case then fails',
            test: static function (): Generator {
               try {
                  Display::show(Display::NONE);
                  yield 'mid-case muted failure';
               }
               finally {
                  Display::show(Display::MESSAGE);
               }
            }
         );
         $MuteFail->index(case: 1, file: '1.1-mutefail');
         $Tester = $CaseMuter->test($MuteFail);
         if ($Tester !== null) {
            $Tester->Logger->Handlers = $Handlers;
            $Tester->test();
         }
         rewind($Memory);
         $logged = (string) stream_get_contents($Memory);
         fclose($Memory);

         yield (new Assertion(description: 'Tester::test() restores caller Display before fail() so mid-case Display::NONE never hides the failure — ' . json_encode($logged)))
            ->expect([str_contains($logged, '1.1-mutefail'), str_contains($logged, 'mid-case muted failure'), Display::$segments === Display::MESSAGE])
            ->to->be([true, true, true])
            ->assert();

         // @ Forked child throwing inside a Test case body is contained by Tester::test()
         if (function_exists('pcntl_fork') === false || function_exists('posix_kill') === false || function_exists('pcntl_waitpid') === false) {
            yield (new Assertion(description: 'without ext-pcntl and ext-posix, forked case child containment is not measured'))->skip();
         }
         else {
            Suite::$exitOnFailure = false;
            Suite::$quiet = false;
            Suite::$output = Outputs::Suite;
            $Memory = fopen('php://memory', 'w+b');
            assert($Memory !== false);
            $Handlers = (new Handlers)->push(new Stream($Memory));
            $ForkSuite = new Suite(tests: [], autoReport: true, exitOnFailure: false, suiteName: 'ForkCaseProbe');
            $ForkSuite->Logger->Handlers = $Handlers;
            $childPid = 0;
            $ForkTest = new Test(
               description: 'forked child throws inside case',
               test: static function () use (&$childPid): bool {
                  $pid = pcntl_fork();
                  if ($pid === 0) {
                     throw new RuntimeException('escaped case child');
                  }
                  if ($pid > 0) {
                     $childPid = $pid;
                     pcntl_waitpid($pid, $status);
                  }

                  return true;
               }
            );
            $ForkTest->index(case: 1, file: '1.1-fork-case');
            $Tester = $ForkSuite->test($ForkTest);
            if ($Tester !== null) {
               $Tester->Logger->Handlers = $Handlers;
               $Tester->test();
            }
            rewind($Memory);
            $logged = (string) stream_get_contents($Memory);
            fclose($Memory);

            yield (new Assertion(description: 'a forked child throwing inside a Test case is SIGKILL-contained without failing the parent or forging output — ' . json_encode($logged)))
               ->expect([$childPid > 0, $ForkSuite->passed, $ForkSuite->failed, $logged])
               ->to->be([true, 1, 0, ''])
               ->assert();
         }
      }
      finally {
         // ! Restore
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$output = $output;
         Suite::$width = $width;
         Suites::$count = $count;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
         Suite::$Observer = $Observer;
         Display::$segments = $segments;
      }
   })
);
