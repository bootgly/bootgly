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


use function assert;
use function count;
use function json_encode;
use AssertionError;
use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Suite\Test as ClientTest;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test as ServerTest;


/**
 * `Suite->retries` decides whether running the failed cases again can clear
 * their suite, so every way it could forgive something else is a leg here.
 */
return new Test(
   description: 'Suite: `retries` names the failed cases that run again, only when nothing else failed',

   test: function () {
      // # What a case declares, in every class that is one
      $Classes = [
         'Test' => static fn (null|int $retry): Test => new Test(test: static fn (): bool => true, retry: $retry),
         'server' => static fn (null|int $retry): Test => new ServerTest(
            response: static fn (): null => null, test: static fn (): bool => true, request: static fn (): string => '', retry: $retry
         ),
         'client' => static fn (null|int $retry): Test => new ClientTest(
            response: static fn (): string => '', request: static fn (): null => null, test: static fn (): bool => true, retry: $retry
         ),
      ];
      foreach ($Classes as $name => $Make) {
         $refused = 0;
         foreach ([0, -1] as $value) {
            try {
               $Make($value);
            }
            catch (InvalidArgumentException) {
               $refused++;
            }
         }
         yield assert(
            assertion: $Make(null)->retry === null && $Make(2)->retry === 2 && $refused === 2,
            description: "{$name}: a case declares a positive number of retries, or none"
         );
      }

      // ! Save the runner's global state — the probe runs failing cases
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $assertions = Assertions::$count;
      $enabled = Results::$enabled;

      $retries = [];
      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = false;

         // @ Run a suite of three cases, each one `[passes, declares]`
         $drive = static function (array $cases, int $target = 0, null|Closure $After = null, int $reached = 3): array {
            $Suite = new Suite(tests: ['1.1-a', '1.2-b', '1.3-c'], autoReport: true, exitOnFailure: false, suiteName: 'retries probe');
            if ($target > 0) {
               $Suite->target = $target;
            }
            foreach ($cases as $index => [$passes, $retry]) {
               if (($target > 0 && $target !== $index + 1) || $index >= $reached) {
                  continue;
               }
               $Test = new Test(test: static fn (): bool => $passes, retry: $retry);
               $Test->index(case: $index + 1, file: $Suite->tests[$index]);
               $Suite->case = $index + 1;
               $Suite->test($Test)?->test();
            }
            if ($After !== null) {
               $After($Suite);
            }

            return $Suite->retries;
         };

         $retries = [
            'nothing failed' => $drive([[true, 1], [true, null], [true, 2]]),
            'one declared' => $drive([[true, null], [false, 3], [true, null]]),
            'two declared' => $drive([[false, 1], [true, 5], [false, 2]]),
            'one of two declared' => $drive([[false, 1], [false, null], [true, null]]),
            'none declared' => $drive([[true, 1], [false, null], [true, 1]]),
            'the one asked for' => $drive([[false, null], [false, 1], [false, null]], target: 2),
            'the next one skipped' => $drive([[false, 1], [true, null], [true, null]], reached: 2, After: static function (Suite $Suite): void {
               $Suite->case = 3;
               $Suite->skip(file: '1.3-c');
            }),
            // ? The run ended before the last case, settled or not
            'not reached' => $drive([[false, 1], [true, null], [true, null]], reached: 2),
            'settled as not reached' => $drive([[false, 1], [true, null], [true, null]], reached: 2, After: static function (Suite $Suite): void {
               $Suite->summarize();
            }),
            // ? A failure of the suite itself, recorded or only counted
            'the suite aborted' => $drive([[true, null], [false, 1], [true, null]], After: static function (Suite $Suite): void {
               $Suite->abort(new RuntimeException('teardown'));
            }),
            'a failure without a record' => $drive([[true, null], [false, 1], [true, null]], After: static function (Suite $Suite): void {
               $Suite->failed++;
            }),
         ];
      }
      finally {
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
      }

      yield assert(
         assertion: $retries === [
            'nothing failed' => [],
            'one declared' => [2 => 3],
            'two declared' => [1 => 1, 3 => 2],
            'one of two declared' => [],
            'none declared' => [],
            'the one asked for' => [2 => 1],
            'the next one skipped' => [1 => 1],
            'not reached' => [],
            'settled as not reached' => [],
            'the suite aborted' => [],
            'a failure without a record' => [],
         ],
         description: count($retries) . ' ways a suite can end: ' . json_encode($retries)
      );

      // # What a retry is judged by: the case under way, and what each case that ran did
      $Tracer = Suite::$Tracer;
      $moves = [];
      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = false;

         $Suite = new Suite(tests: ['1.1-a', '1.2-b', '1.3-c'], exitOnFailure: false, suiteName: 'running probe');
         Suite::$Tracer = static function (Suite $Moved) use (&$moves): void {
            $moves[] = $Moved->running;
         };
         $running = [$Suite->running];
         foreach ([
            static function (): Generator {
               yield true;
               yield new Assertion(description: 'not here')->skip();
            },
            static fn (): bool => false,
         ] as $index => $Closure) {
            $Test = new Test(test: $Closure);
            $Test->index(case: $index + 1, file: $Suite->tests[$index]);
            $Suite->case = $index + 1;
            $running[] = $Suite->running;
            $Suite->test($Test)?->test();
            $running[] = $Suite->running;
         }
         $reached = $Suite->reached;
         $Suite->case = 3;
         $Suite->skip(file: '1.3-c');
         $running[] = $Suite->running;
         $Suite->case = 9;
         $Suite->case = 0;
      }
      finally {
         Suite::$Tracer = $Tracer;
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
      }
      $first = ['case' => 1, 'file' => '1.1-a'];
      $second = ['case' => 2, 'file' => '1.2-b'];
      yield assert(
         // ? Without `autoReport` nothing records the second case, which failed
         assertion: $running === [null, $first, null, $second, $second, null]
            && $moves === [$first, $second, ['case' => 3, 'file' => '1.3-c'], ['case' => 9, 'file' => ''], null],
         description: '`running` is the case under way, told to the Tracer when the suite moves to it: ' . json_encode([$running, $moves])
      );
      yield assert(
         assertion: $reached === ['1.1-a' => [true, null], '1.2-b' => false],
         description: '`reached` has what each case that ended asserted: ' . json_encode($reached)
      );

      // # A runner that never moves `case`: the case under way is the one it hands to a Tester
      $moves = [];
      $running = [];
      $unrecorded = [];
      $thrown = [];
      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = false;

         // ! The same file twice: the record of the first case does not end the second
         $Suite = new Suite(tests: ['1.1-a', '1.1-a'], autoReport: true, exitOnFailure: false, suiteName: 'handed probe');
         Suite::$Tracer = static function (Suite $Moved) use (&$moves): void {
            $moves[] = $Moved->running;
         };
         foreach ($Suite->tests as $index => $file) {
            $Test = new Test(test: static function () use ($Suite, &$running): bool {
               $running[] = $Suite->running;

               return true;
            });
            $Test->index(case: $index + 1, file: $file);
            $Suite->test($Test)?->test();
            $running[] = $Suite->running;
         }
         Suite::$Tracer = $Tracer;

         // # A failure that is of no assertion is told apart, and so is one that is only counted
         $Fixture = static fn (Closure $Teardown): Fixture => new class ($Teardown) extends Fixture {
            private Closure $Teardown;
            public function __construct (Closure $Teardown)
            {
               parent::__construct();
               $this->Teardown = $Teardown;
            }
            protected function teardown (): void
            {
               ($this->Teardown)();
            }
         };
         $throw = static fn () => throw new RuntimeException('late');
         $refute = static fn () => throw new AssertionError('late');
         $pass = static function (): Generator {
            yield true;
         };
         foreach ([
            'an assertion' => new Test(test: static function (): Generator {
               yield true;
               yield false;
            }),
            'the case' => new Test(test: static function () use ($throw): Generator {
               yield true;
               $throw();
            }),
            'its fixture' => new Test(test: $pass, Fixture: $Fixture($throw)),
            'an assertion of its fixture' => new Test(test: $pass, Fixture: $Fixture($refute)),
            // ? The assertion failed first: what the `finally` throws only hides it
            'its finally' => new Test(test: static function () use ($throw, $refute): Generator {
               yield true;
               try {
                  $refute();
               }
               finally {
                  $throw();
               }
            }),
         ] as $what => $Test) {
            $Suite = new Suite(tests: ['1.1-a'], autoReport: true, exitOnFailure: false, suiteName: 'thrown probe');
            $Test->index(case: 1, file: '1.1-a');
            $Suite->test($Test)?->test();
            $thrown[$what] = [$Suite->records[0]['results'], $Suite->records[0]['thrown'] ?? false];
         }
         $unrecorded[] = $Suite->unrecorded;
         $Suite->failed++;
         $unrecorded[] = $Suite->unrecorded;
      }
      finally {
         Suite::$Tracer = $Tracer;
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
      }
      $second = ['case' => 2, 'file' => '1.1-a'];
      yield assert(
         assertion: $moves === [$first, $second] && $running === [$first, null, $second, null],
         description: 'a case handed to a Tester is under way, and told to the Tracer, whatever `case` says: ' . json_encode([$running, $moves])
      );
      yield assert(
         assertion: $thrown === [
            'an assertion' => [[true, false], false],
            'the case' => [[true, false], true],
            'its fixture' => [[true, false], true],
            'an assertion of its fixture' => [[true, false], true],
            'its finally' => [[true, false], false],
         ],
         description: 'a record tells a failure that is of no assertion: ' . json_encode($thrown)
      );
      yield assert(
         assertion: $unrecorded === [0, 1],
         description: '`unrecorded` counts the failures no record tells of: ' . json_encode($unrecorded)
      );

      // # A case is under way again until its `retest` ends, whatever its first pass recorded
      $running = [];
      $moves = [];
      $reached = [];
      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = false;

         foreach (['recorded' => true, 'not recorded' => false] as $how => $report) {
            $Suite = new Suite(tests: ['1.1-a'], autoReport: $report, exitOnFailure: false, suiteName: 'retest probe');
            Suite::$Tracer = static function (Suite $Moved) use (&$moves, $how): void {
               $moves[$how][] = $Moved->running;
            };
            $Test = new Test(
               test: static fn (): bool => true,
               retest: static function () use ($Suite, &$running, &$reached, $how): bool {
                  $running[$how][] = $Suite->running;
                  $reached[$how][] = $Suite->reached;

                  return true;
               }
            );
            $Test->index(case: 1, file: '1.1-a');
            $Suite->test($Test)?->test();
            $running[$how][] = $Suite->running;
            $reached[$how][] = $Suite->reached;
            Suite::$Tracer = $Tracer;
         }

         // # The same file twice, by a runner that records none: the worst of the two counts
         $twice = [];
         $ends = [
            'passes' => static fn (): bool => true,
            'fails' => static fn (): bool => false,
            'skips' => static function (): Generator {
               yield new Assertion(description: 'not here')->skip();
            },
         ];
         foreach ([['passes', 'passes'], ['passes', 'fails'], ['fails', 'passes'], ['skips', 'passes'], ['passes', 'skips']] as $pair) {
            $Suite = new Suite(tests: ['1.1-a', '1.1-a'], exitOnFailure: false, suiteName: 'twice probe');
            foreach ($pair as $index => $end) {
               $Test = new Test(test: $ends[$end]);
               $Test->index(case: $index + 1, file: '1.1-a');
               $Suite->test($Test)?->test();
            }
            $twice["{$pair[0]}, {$pair[1]}"] = $Suite->reached['1.1-a'];
         }
      }
      finally {
         Suite::$Tracer = $Tracer;
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
      }
      yield assert(
         assertion: $running === ['recorded' => [$first, null], 'not recorded' => [$first, null]]
            && $moves === ['recorded' => [$first, $first], 'not recorded' => [$first, $first]]
            && $reached === [
               'recorded' => [['1.1-a' => false], ['1.1-a' => [true, true]]],
               'not recorded' => [['1.1-a' => false], ['1.1-a' => [true, true]]],
            ],
         description: 'a `retest` is under way, and told to the Tracer, until it ends: ' . json_encode([$running, $moves, $reached])
      );
      yield assert(
         assertion: $twice === [
            'passes, passes' => [true],
            'passes, fails' => false,
            'fails, passes' => false,
            'skips, passes' => [null],
            'passes, skips' => [null],
         ],
         description: '`reached` has the worst of two cases of one file: ' . json_encode($twice)
      );
   }
);
