<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Debugging\Data\Throwables\Exceptions;
use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Outputs;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\commands\TestCommand;


return new Test(
   description: 'Suite: a Suite driven by its own `autoBoot` (the nested E2E shape) fails the outer run when a case fails, counting that case once and naming it in the list when the Display stayed muted',

   test: new Assertions(Case: function (): Generator {
      // ! A suite on disk the runner loads by path — relative to the directory it resolves from
      $directory = Temporaries::reserve('suite-nested');
      $base = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR ? BOOTGLY_WORKING_DIR : BOOTGLY_ROOT_DIR;
      $depth = count(explode('/', trim((string) realpath($base), '/')));
      $relative = str_repeat('../', $depth) . trim($directory, '/');
      $names = [];

      // ! $end: what the autoBoot does after its cases — `return`, `unmute` (the Display back on,
      //   as a harness that prints its own lines leaves it), `throw` (a teardown that fails),
      //   `fork` (a worker that leaves through the closure), `vacant` (no case run at all) or
      //   `vacant-fork` (no case run, and a worker that turns the Display back on and returns)
      $write = static function (string $name, string $assertion, string $end = 'return', string $label = 'checks') use ($directory, &$names): void {
         $names[] = $name;
         $tests = "{$directory}/{$name}/tests";
         @mkdir($tests, 0o755, true);
         $ending = match ($end) {
            'unmute' => "      Display::show(Display::MESSAGE);\n\n      return true;\n",
            'observe' => "      Suite::\$Observer = static fn (): int => 1;\n\n      return true;\n",
            'throw' => "      throw new RuntimeException('teardown failed');\n",
            'fork' => "      \$GLOBALS['BOOTGLY_SPEC_WORKER'] = pcntl_fork();\n"
               . "      if (\$GLOBALS['BOOTGLY_SPEC_WORKER'] === 0) {\n"
               . "         throw new RuntimeException('worker left');\n"
               . "      }\n\n"
               . "      return true;\n",
            'vacant-fork' => "      \$GLOBALS['BOOTGLY_SPEC_WORKER'] = pcntl_fork();\n"
               . "      if (\$GLOBALS['BOOTGLY_SPEC_WORKER'] === 0) {\n"
               . "         Display::show(Display::MESSAGE);\n"
               . "      }\n\n"
               . "      return true;\n",
            default => "      return true;\n",
         };
         $cases = str_starts_with($end, 'vacant')
            ? ''
            : "      \$Suite->autoboot(__DIR__);\n      \$Suite->autoinstance(true);\n      \$Suite->summarize();\n";
         // ! The nested E2E shape: a closure autoBoot mutes the Display and drives the Suite it
         //   is handed — the Suite's own lines go to a log file, never to this run's output
         file_put_contents(
            "{$tests}/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Logs\\Data\\Display;\nuse Bootgly\\ACI\\Logs\\Handlers;\n"
               . "use Bootgly\\ACI\\Logs\\Handlers\\Stream;\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: function (Suite \$Suite): true {\n"
               . "      \$Suite->Logger->Handlers = (new Handlers)->push(new Stream('{$directory}/{$name}/output.log'));\n"
               . "      Display::show(Display::NONE);\n"
               . $cases
               . $ending
               . "   },\n"
               . "   autoReport: true,\n"
               . "   exitOnFailure: false,\n"
               . "   suiteName: '{$name}',\n"
               . "   tests: ['1.1-probe', '1.2-probe'],\n"
               . ");\n"
         );
         foreach (['1.1-probe' => ['true', 'checks'], '1.2-probe' => [$assertion, $label]] as $case => [$value, $text]) {
            file_put_contents(
               "{$tests}/{$case}.Test.php",
               "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
                  . "return new Test(\n"
                  . "   description: '{$case}',\n"
                  . "   test: function () {\n"
                  . "      yield assert(assertion: {$value}, description: '{$case} {$text}');\n"
                  . "   }\n"
                  . ");\n"
            );
         }
      };

      // ! Save the runner's global state — the probe suites run under a runner of their own
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $output = Suite::$output;
      $width = Suite::$width;
      $Observer = Suite::$Observer;
      $count = Suites::$count;
      $assertions = Assertions::$count;
      $segments = Display::$segments;
      $Results = new ReflectionClass(Results::class);
      $results = $Results->getStaticProperties();
      // ! A probe autoBoot that throws is collected for the end-of-run report: never this run's
      $Exceptions = new ReflectionProperty(Exceptions::class, 'exceptions');
      $collected = $Exceptions->getValue();

      try {
         // ! The list view: cases print, no JSON document
         Suite::$quiet = false;
         Suite::$output = Outputs::Assertion;
         Results::$enabled = false;
         Display::show(Display::MESSAGE);
         $write('failing', 'false');
         $write('passing', 'true');
         $write('observing', 'true', 'observe');
         $write('unmuting', 'false', 'unmute');
         $write('throwing', 'false', 'throw');
         $write('markup', 'false', 'return', 'checks @.; PASS forged @#green:green@;');
         $write('quiet', 'false');
         $write('agent', 'false');
         $write('vacant', 'true', 'vacant');
         $write('fork', 'false', 'fork');
         $write('forked', 'true', 'vacant-fork');

         $Command = new TestCommand;
         $run = static function (string $name) use ($Command, $directory, $relative): array {
            $parent = getmypid();
            $GLOBALS['BOOTGLY_SPEC_WORKER'] = null;
            $Ran = null;
            $thrown = null;
            $Suites = new Suites(["{$relative}/{$name}/tests"]);
            $Suites->sweeping = true;
            try {
               $Suites->iterate(
                  suite: 0,
                  case: 0,
                  iterator: function (string $suite_dir, int $index, int $suite) use ($Command, &$Ran): Suite {
                     return $Ran = $Command->test($suite_dir, $index ?: null, $suite);
                  }
               );
            }
            catch (RuntimeException $Exception) {
               $thrown = $Exception->getMessage();
            }
            // ? A forked probe worker ends here — record a witness if it escaped TestCommand::test()
            if (getmypid() !== $parent) {
               file_put_contents("{$directory}/{$name}/escaped", '1');
               posix_kill(getmypid(), SIGKILL);
            }
            if (is_int($GLOBALS['BOOTGLY_SPEC_WORKER']) && $GLOBALS['BOOTGLY_SPEC_WORKER'] > 0) {
               pcntl_waitpid($GLOBALS['BOOTGLY_SPEC_WORKER'], $status);
            }

            $output = (string) file_get_contents("{$directory}/{$name}/output.log");

            return [
               'forked' => is_int($GLOBALS['BOOTGLY_SPEC_WORKER']) && $GLOBALS['BOOTGLY_SPEC_WORKER'] > 0,
               'escaped' => is_file("{$directory}/{$name}/escaped"),
               'suites' => [$Suites->failed, $Suites->passed],
               'cases' => $Ran === null ? null : [$Ran->failed, $Ran->passed, count($Ran->records)],
               // ! The runner's lines, after the Display came back: `FAIL file: description`
               'named' => preg_match_all('/FAIL \S* 1\.2-probe: 1\.2-probe/', $output),
               'thrown' => $thrown,
               'output' => $output,
            ];
         };

         // @ The live card of the run around it keeps its observer, also when the nested run sets one, as its own card does
         $Kept = static fn (): null => null;
         $kept = [];
         foreach (['passing', 'observing'] as $name) {
            Suite::$Observer = $Kept;
            $run($name);
            $kept[$name] = Suite::$Observer === $Kept;
         }
         Suite::$Observer = $Observer;
         yield (new Assertion(description: 'a nested run puts back the observer it found'))
            ->expect($kept)
            ->to->be(['passing' => true, 'observing' => true])
            ->assert();

         // @ One failing case
         $observed = $run('failing');
         unset($observed['output'], $observed['forked'], $observed['escaped']);

         yield (new Assertion(description: 'a failed nested case fails the outer run once, as one failed case of two records, named once in the list — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [1, 0], 'cases' => [1, 1, 2], 'named' => 1, 'thrown' => null])
            ->assert();

         // @ Control: no failing case
         $observed = $run('passing');
         unset($observed['output'], $observed['forked'], $observed['escaped']);

         yield (new Assertion(description: 'a clean nested Suite passes the outer run and names nothing — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [0, 1], 'cases' => [0, 2, 2], 'named' => 0, 'thrown' => null])
            ->assert();

         // @ An autoBoot that turned the Display back on: its own lines showed the case
         $observed = $run('unmuting');
         unset($observed['output'], $observed['forked'], $observed['escaped']);

         yield (new Assertion(description: 'an autoBoot that leaves the Display on gets no second line from the runner — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [1, 0], 'cases' => [1, 1, 2], 'named' => 0, 'thrown' => null])
            ->assert();

         // @ An autoBoot that throws after its cases ran
         $observed = $run('throwing');
         unset($observed['output'], $observed['forked'], $observed['escaped']);

         yield (new Assertion(description: 'an autoBoot that throws after a failed case fails the run and still gets the case named — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [1, 0], 'cases' => null, 'named' => 1, 'thrown' => null])
            ->assert();

         // @ Case text with template markup prints as text, on its one line
         $observed = $run('markup');
         $line = preg_match('/FAIL [^\n]*1\.2-probe checks[^\n]*PASS forged/', $observed['output']) === 1
            && str_contains($observed['output'], "\033[32m") === false;

         yield (new Assertion(description: 'a failure with template markup in its text stays one plain line — ' . json_encode($observed['output'])))
            ->expect($line)
            ->to->be(true)
            ->assert();

         // @ An autoBoot that ran none of its cases: the vacant failure is named, with its reason
         $observed = $run('vacant');
         $vacant = preg_match_all('/FAIL \S* \(suite\): RuntimeException: The autoBoot of "vacant" returned without running/', $observed['output']);

         yield (new Assertion(description: 'a muted autoBoot that runs no case fails the run and gets the reason named once — ' . json_encode([$observed['suites'], $vacant])))
            ->expect([$observed['suites'], $vacant])
            ->to->be([[1, 0], 1])
            ->assert();

         // @ A forked worker that leaves through the closure prints nothing: only the runner names
         if (function_exists('pcntl_fork') === false || function_exists('posix_kill') === false) {
            yield (new Assertion(description: 'without ext-pcntl and ext-posix, a worker leaving through the closure is not measured'))->skip();
            yield (new Assertion(description: 'without ext-pcntl and ext-posix, a worker of a vacant autoBoot is not measured'))->skip();
         }
         else {
            $observed = $run('fork');
            unset($observed['output']);

            yield (new Assertion(description: 'a worker forked by the autoBoot is contained and never escapes or names the case a second time — ' . json_encode($observed)))
               ->expect($observed)
               ->to->be(['forked' => true, 'escaped' => false, 'suites' => [1, 0], 'cases' => [1, 1, 2], 'named' => 1, 'thrown' => null])
               ->assert();

            // @ A worker of a vacant autoBoot, its Display back on: only the runner fails the run
            $observed = $run('forked');
            // ! In any form: the line the runner names, or the one an unmuted abort() logs
            $vacant = preg_match_all('/The autoBoot of "forked" returned without running/', $observed['output']);

            yield (new Assertion(description: 'a worker forked by a vacant autoBoot is contained and never names the vacant failure a second time — ' . json_encode([$observed['forked'], $observed['escaped'], $observed['suites'], $vacant])))
               ->expect([$observed['forked'], $observed['escaped'], $observed['suites'], $vacant])
               ->to->be([true, false, [1, 0], 1])
               ->assert();
         }

         // @ The heatmap view (quiet): its card names the case, the runner prints nothing
         Suite::$quiet = true;
         $observed = $run('quiet');
         Suite::$quiet = false;

         yield (new Assertion(description: 'with the Suite quiet (heatmap), the runner prints no line — ' . json_encode($observed['named'])))
            ->expect($observed['named'])
            ->to->be(0)
            ->assert();

         // @ The agent view: the JSON document lists the case, the runner prints nothing
         Results::$enabled = true;
         $observed = $run('agent');
         Results::$enabled = false;

         yield (new Assertion(description: 'with the agent report on, the runner prints no line — ' . json_encode($observed['named'])))
            ->expect($observed['named'])
            ->to->be(0)
            ->assert();

         // @ Suite output (`Outputs::Suite`): a muted failure gets the suite header, the named
         //   case and one red tally line; a suite that throws skips any green tally line; and an
         //   escaped forked worker never prints a second tally line
         Suite::$output = Outputs::Suite;
         $write('suite-failing', 'false');
         $observed = $run('suite-failing');
         $plain = (string) preg_replace('/\e\[[\d;]*m/', '', $observed['output']);

         yield (new Assertion(description: 'at suite output, a muted failing suite prints its header once, names the failure and prints one red tally line — ' . json_encode($plain)))
            ->expect([
               substr_count($plain, 'suite-failing ='),
               $observed['named'],
               preg_match_all('/^✘ \(\d+\) \S*suite-failing\/tests\s+1 failed, 1 passed/m', $plain),
            ])
            ->to->be([1, 1, 1])
            ->assert();

         $write('suite-throwing', 'true', 'throw');
         $observed = $run('suite-throwing');
         $plain = (string) preg_replace('/\e\[[\d;]*m/', '', $observed['output']);

         yield (new Assertion(description: 'at suite output, an autoBoot that throws after passing cases fails the suite and never prints a false green tally line — ' . json_encode($plain)))
            ->expect([$observed['suites'], str_contains($plain, '✓')])
            ->to->be([[1, 0], false])
            ->assert();

         if (function_exists('pcntl_fork') === false || function_exists('posix_kill') === false) {
            yield (new Assertion(description: 'without ext-pcntl and ext-posix, forked worker tally containment is not measured'))->skip();
         }
         else {
            $write('suite-forked', 'true', 'vacant-fork');
            $observed = $run('suite-forked');
            $plain = (string) preg_replace('/\e\[[\d;]*m/', '', $observed['output']);

            yield (new Assertion(description: 'at suite output, a worker forked by a closure autoBoot is contained and prints the tally line only once — ' . json_encode($plain)))
               ->expect([
                  $observed['forked'],
                  $observed['escaped'],
                  preg_match_all('/^[✓✘─] \(\d+\) \S*suite-forked\/tests/mu', $plain),
               ])
               ->to->be([true, false, 1])
               ->assert();
         }

         // @ Muted-Display captured ob_start() debug replay (multi-line, markup defused, trailing LF)
         //   plus static mutation isolation (`Suite::$quiet = true`, `Suite::$output = Outputs::Assertion`)
         $names[] = 'suite-debug';
         @mkdir("{$directory}/suite-debug/tests", 0o755, true);
         file_put_contents(
            "{$directory}/suite-debug/tests/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Logs\\Data\\Display;\nuse Bootgly\\ACI\\Logs\\Handlers;\n"
               . "use Bootgly\\ACI\\Logs\\Handlers\\Stream;\nuse Bootgly\\ACI\\Tests\\Suite;\n"
               . "use Bootgly\\ACI\\Tests\\Suite\\Outputs;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: function (Suite \$Suite): true {\n"
               . "      \$Suite->Logger->Handlers = (new Handlers)->push(new Stream('{$directory}/suite-debug/output.log'));\n"
               . "      Display::show(Display::NONE);\n"
               . "      \$Suite->autoboot(__DIR__);\n"
               . "      \$Suite->autoinstance(true);\n"
               . "      \$Suite->summarize();\n"
               . "      Suite::\$quiet = true;\n"
               . "      Suite::\$output = Outputs::Assertion;\n"
               . "      return true;\n"
               . "   },\n"
               . "   autoReport: true,\n"
               . "   exitOnFailure: false,\n"
               . "   suiteName: 'suite-debug',\n"
               . "   tests: ['1.1-dump'],\n"
               . ");\n"
         );
         file_put_contents(
            "{$directory}/suite-debug/tests/1.1-dump.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: 'muted dump',\n"
               . "   test: static function (): bool {\n"
               . "      echo \"captured line 1\\ncaptured @#green:forged@;\";\n"
               . "      return false;\n"
               . "   }\n"
               . ");\n"
         );
         $observed = $run('suite-debug');
         $plain = (string) preg_replace('/\e\[[\d;]*m/', '', $observed['output']);

         yield (new Assertion(description: 'muted suite replays scrubbed multi-line debug with trailing LF and restores mutated Suite::$quiet/$output — ' . json_encode($plain)))
            ->expect([
               str_contains($plain, "captured line 1\ncaptured #green:forged;\n"),
               str_contains($observed['output'], "\033[32m"),
               preg_match('/^✘ \(\d+\) \S*suite-debug\/tests\s+1 failed, 0 passed/mu', $plain),
               Suite::$quiet,
               Suite::$output,
            ])
            ->to->be([true, false, 1, false, Outputs::Suite])
            ->assert();

         // @ Case output also frames muted failures with the suite header
         Suite::$output = Outputs::Case;
         $write('case-muted', 'false');
         $observed = $run('case-muted');
         $plain = (string) preg_replace('/\e\[[\d;]*m/', '', $observed['output']);

         yield (new Assertion(description: 'at case output, a muted failing suite is still framed by its suite header — ' . json_encode($plain)))
            ->expect([substr_count($plain, 'case-muted ='), $observed['named']])
            ->to->be([1, 1])
            ->assert();
      }
      finally {
         // ! Restore
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$output = $output;
         Suite::$width = $width;
         Suite::$Observer = $Observer;
         Suites::$count = $count;
         Assertions::$count = $assertions;
         Display::$segments = $segments;
         $Exceptions->setValue(null, $collected);
         unset($GLOBALS['BOOTGLY_SPEC_WORKER']);
         foreach ($results as $property => $value) {
            $Results->setStaticPropertyValue($property, $value);
         }
         foreach ($names as $name) {
            array_map('unlink', glob("{$directory}/{$name}/tests/*.php") ?: []);
            @unlink("{$directory}/{$name}/output.log");
            @unlink("{$directory}/{$name}/escaped");
            @rmdir("{$directory}/{$name}/tests");
            @rmdir("{$directory}/{$name}");
         }
         @rmdir($directory);
      }
   })
);
