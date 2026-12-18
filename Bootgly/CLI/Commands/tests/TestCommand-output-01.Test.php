<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI;


use const BOOTGLY_ROOT_DIR;
use const PHP_BINARY;
use function array_merge;
use function array_values;
use function assert;
use function fclose;
use function file_put_contents;
use function function_exists;
use function getenv;
use function implode;
use function is_resource;
use function ltrim;
use function mkdir;
use function preg_match;
use function preg_replace;
use function proc_close;
use function proc_open;
use function rmdir;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_contents;
use function strpos;
use function substr;
use function trim;
use function unlink;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\Environment\Agent;


return new Test(
   description: 'TestCommand output contract: --output decides how deep the list goes — one line per suite for a full run into a pipe or a file, every assertion for a targeted run or a terminal — and a failed case prints in full at every level',
   test: function () {
      // ? proc_open unavailable — nothing to spawn
      if (function_exists('proc_open') === false) {
         yield (new Assertion(description: 'Skipped: proc_open is unavailable'))->skip();
         return;
      }
      // ? Nested probe guard — children must never re-run this very suite
      if (getenv('BOOTGLY_TEST_OUTPUT_PROBE') === '1') {
         yield (new Assertion(description: 'Skipped: nested output probe'))->skip();
         return;
      }

      // ! Environments — scrub agent markers, TTY overrides and nesting depth,
      //   and pin COLUMNS so Alert cropping never depends on the host terminal
      $human = getenv();
      foreach ([
         ...array_merge(...array_values(Agent::MARKERS)),
         'AI_AGENT',
         'BOOTGLY_AGENT_STDOUT_REDIRECTED',
         'BOOTGLY_TTY',
         'BOOTGLY_TEST_DEPTH',
      ] as $variable) {
         unset($human[$variable]);
      }
      $human['COLUMNS'] = '100';
      $human['BOOTGLY_TEST_OUTPUT_PROBE'] = '1';
      $human['BOOTGLY_TEST_VERDICT_PROBE'] = '1';
      $human['BOOTGLY_TEST_VIEW_PROBE'] = '1';
      $human['BOOTGLY_TEST_HELP_PROBE'] = '1';
      $agent = $human;
      $agent['AI_AGENT'] = '1';

      // ! Fixture — a kit with `App` (green+skip suite, red suite, all-skipped markup-path suite)
      //   and `Crash` (a loaded suite that throws with an unreached case + a broken bootstrap)
      $directory = Temporaries::reserve('testcommand-output');
      $entry = "{$directory}/bootgly";
      $app = "{$directory}/projects/App";
      $crash = "{$directory}/projects/Crash";
      $markupDir = 'Skip@.;forged';
      $root = BOOTGLY_ROOT_DIR;
      $suite = static fn (string $name, string $cases): string => "<?php\n\n"
         . "use Bootgly\\ACI\\Tests\\Suite;\n\n"
         . "return new Suite(\n"
         . "   autoBoot: __DIR__,\n"
         . "   autoInstance: true,\n"
         . "   autoReport: true,\n"
         . "   autoSummarize: true,\n"
         . "   exitOnFailure: true,\n"
         . "   suiteName: '{$name}',\n"
         . "   tests: [{$cases}]\n"
         . ");\n";
      $case = static fn (string $description, string $check, string $expected = 'true', bool $skip = false): string => "<?php\n\n"
         . "use Bootgly\\ACI\\Tests\\Assertion;\n"
         . "use Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
         . "return new Test(\n"
         . "   description: '{$description}',\n"
         . ($skip ? "   skip: true,\n" : '')
         . "   test: function () {\n"
         . "      yield (new Assertion(description: '{$check}'))->expect(true)->to->be({$expected})->assert();\n"
         . "   }\n"
         . ");\n";
      $files = [
         $entry => "<?php\n"
            . "define('BOOTGLY_WORKING_BASE', __DIR__);\n"
            . "define('BOOTGLY_WORKING_DIR', BOOTGLY_WORKING_BASE . DIRECTORY_SEPARATOR);\n"
            . "(include '{$root}autoboot.php') || exit(1);\n",
         "{$directory}/projects/Bootgly.projects.php" => "<?php\n\n"
            . "return [\n"
            . "   'App' => ['interfaces' => ['CLI']],\n"
            . "   'Crash' => ['interfaces' => ['CLI']],\n"
            . "];\n",
         "{$app}/tests/autoboot.php" => "<?php\n\n"
            . "use Bootgly\\ACI\\Tests\\Suites;\n\n"
            . "return new Suites(directories: ['Green/', 'Red/', '{$markupDir}/']);\n",
         "{$app}/Green/tests/autoboot.php" => $suite('GreenSuite', "'1.1-green', '1.2-green', '1.3-green-skip'"),
         "{$app}/Green/tests/1.1-green.Test.php" => $case('green one', 'alpha check'),
         "{$app}/Green/tests/1.2-green.Test.php" => $case('green two', 'beta check'),
         "{$app}/Green/tests/1.3-green-skip.Test.php" => $case('green skip', 'zeta check', skip: true),
         "{$app}/Red/tests/autoboot.php" => $suite('RedSuite', "'1.1-red', '1.2-red', '1.3-red'"),
         "{$app}/Red/tests/1.1-red.Test.php" => $case('red pass', 'gamma check'),
         "{$app}/Red/tests/1.2-red.Test.php" => $case('red fail', 'delta check', 'false'),
         "{$app}/Red/tests/1.3-red.Test.php" => $case('red skip', 'epsilon check', skip: true),
         "{$app}/{$markupDir}/tests/autoboot.php" => $suite('SkipSuite', "'1.1-skip'"),
         "{$app}/{$markupDir}/tests/1.1-skip.Test.php" => $case('only skip', 'eta check', skip: true),
         "{$crash}/tests/autoboot.php" => "<?php\n\n"
            . "use Bootgly\\ACI\\Tests\\Suites;\n\n"
            . "return new Suites(directories: ['Loaded/tests/', 'Broken/']);\n",
         "{$crash}/Loaded/tests/autoboot.php" => "<?php\n\n"
            . "use Bootgly\\ACI\\Tests\\Suite;\n\n"
            . "return new Suite(\n"
            . "   autoBoot: function (Suite \$Suite): true {\n"
            . "      \$Suite->autoboot(__DIR__);\n"
            . "      \$Suite->case = 1;\n"
            . "      \$Suite->test(\$Suite->Tests[0])?->test();\n"
            . "      \$Suite->case = 2;\n"
            . "      throw new \\RuntimeException('case 2 exploded');\n"
            . "   },\n"
            . "   autoReport: true,\n"
            . "   suiteName: 'LoadedCrash',\n"
            . "   tests: ['1.1-ok', '1.2-crash', '1.3-unreached']\n"
            . ");\n",
         "{$crash}/Loaded/tests/1.1-ok.Test.php" => $case('ok', 'theta check'),
         "{$crash}/Loaded/tests/1.2-crash.Test.php" => $case('crash', 'iota check'),
         "{$crash}/Loaded/tests/1.3-unreached.Test.php" => $case('unreached', 'kappa check'),
         "{$crash}/Broken/tests/autoboot.php" => "<?php\n\nthrow new \\RuntimeException('bootstrap exploded');\n",
         "{$directory}/refusal-probe.php" => "<?php\n\n"
            . "define('BOOTGLY_ROOT_BASE', rtrim('{$root}', '/'));\n"
            . "define('BOOTGLY_ROOT_DIR', '{$root}');\n"
            . "define('BOOTGLY_WORKING_BASE', '{$directory}');\n"
            . "define('BOOTGLY_WORKING_DIR', '{$directory}/');\n"
            . "define('BOOTGLY_STORAGE_BASE', '{$root}workdata');\n"
            . "define('BOOTGLY_STORAGE_DIR', '{$root}workdata/');\n"
            . "define('BOOTGLY_VERSION', '1.5.0-dev');\n"
            . "define('BOOTGLY_ENVIRONMENT', 'test');\n"
            . "define('BOOTGLY_SAPI', PHP_SAPI);\n"
            . "define('BOOTGLY_TTY', false);\n"
            . "spl_autoload_register(static function (string \$class): void {\n"
            . "   \$file = '{$root}' . str_replace('\\\\', '/', \$class) . '.php';\n"
            . "   if (is_file(\$file)) { include \$file; }\n"
            . "});\n"
            . "require '{$root}Bootgly/ABI/autoboot.php';\n"
            . "\$CLI = new \\Bootgly\\CLI;\n"
            . "(new \\ReflectionProperty(\\Bootgly\\CLI::class, 'Terminal'))->setValue(\$CLI, new \\Bootgly\\CLI\\Terminal);\n"
            . "\$Memory = fopen('php://memory', 'w+b');\n"
            . "if (\$Memory !== false) { \$CLI->Terminal->Output->stream = \$Memory; }\n"
            . "define('Bootgly\\\\CLI', \$CLI);\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$exitOnFailure = false;\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$quiet = false;\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$output = \\Bootgly\\ACI\\Tests\\Suite\\Outputs::Case;\n"
            . "\$first = (new \\Bootgly\\commands\\TestCommand)->run(['0'], ['fail-fast' => true, 'output' => 'suite']);\n"
            . "\$a = [\$first, \\Bootgly\\ACI\\Tests\\Suite::\$exitOnFailure, \\Bootgly\\ACI\\Tests\\Suite::\$quiet, \\Bootgly\\ACI\\Tests\\Suite::\$output->value];\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$exitOnFailure = true;\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$quiet = false;\n"
            . "\\Bootgly\\ACI\\Tests\\Suite::\$output = \\Bootgly\\ACI\\Tests\\Suite\\Outputs::Assertion;\n"
            . "\$second = (new \\Bootgly\\commands\\TestCommand)->run(['99999'], ['view' => 'heatmap']);\n"
            . "\$b = [\$second, \\Bootgly\\ACI\\Tests\\Suite::\$exitOnFailure, \\Bootgly\\ACI\\Tests\\Suite::\$quiet, \\Bootgly\\ACI\\Tests\\Suite::\$output->value];\n"
            . "fwrite(STDOUT, \"\\nPROBE:\" . json_encode([\$a, \$b]) . PHP_EOL);\n",
      ];

      // ! Runner — stdin closed on /dev/null, stdout and stderr apart
      $run = static function (array $arguments, array $environment, null|string $cwd = null) use ($entry, $app): array {
         $Process = proc_open(
            [PHP_BINARY, $entry, 'test', ...$arguments],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd ?? $app,
            $environment
         );
         if (is_resource($Process) === false) {
            return [-1, '', ''];
         }

         /** @var array<int,resource> $pipes */
         $output = (string) stream_get_contents($pipes[1]);
         $error = (string) stream_get_contents($pipes[2]);
         fclose($pipes[1]);
         fclose($pipes[2]);
         $status = proc_close($Process);

         return [$status, $output, $error];
      };
      $strip = static fn (string $text): string => (string) preg_replace('/\e\[[0-9;?]*[A-Za-z]/', '', $text);
      // # The checks a run broke, by label — and the tail of its output to read why
      $broken = static function (array $checks, string $output): string {
         $labels = [];
         foreach ($checks as $label => $held) {
            if ($held === false) {
               $labels[] = $label;
            }
         }

         return $labels === [] ? '' : ' — broken: ' . implode(', ', $labels) . '; tail: ' . substr($output, -600);
      };

      try {
         foreach ([
            "{$app}/tests",
            "{$app}/Green/tests",
            "{$app}/Red/tests",
            "{$app}/{$markupDir}/tests",
            "{$crash}/tests",
            "{$crash}/Loaded/tests",
            "{$crash}/Broken/tests",
         ] as $path) {
            mkdir($path, 0o700, true);
         }
         foreach ($files as $file => $contents) {
            file_put_contents($file, $contents);
         }

         // @ A full run into a pipe (CI): one line per suite (✓, ✘, ─), markup in paths defused,
         //   and the failed case in full framed by its suite header
         [$status, $output, $error] = $run([], $human);
         $plain = $strip($output);
         $header = strpos($plain, 'RedSuite');
         $fail = strpos($plain, 'FAIL');
         $checks = [
            'exit 1' => $status === 1,
            'green line' => preg_match('/^✓ \(1\) projects\/App\/Green\/tests\s+1 skipped, 2 passed \+[0-9.]+s$/m', $plain) === 1,
            'red line' => preg_match('/^✘ \(2\) projects\/App\/Red\/tests\s+1 failed, 1 skipped, 1 passed \+[0-9.]+s$/m', $plain) === 1,
            'all-skipped & scrubbed line' => preg_match('/^─ \(3\) projects\/App\/Skip\.;forged\/tests\s+1 skipped, 0 passed \+[0-9.]+s$/m', $plain) === 1,
            'no case line' => str_contains($plain, ' PASS ') === false && str_contains($plain, 'SKIP') === false,
            'no passing assertion' => str_contains($plain, 'alpha check') === false && str_contains($plain, 'gamma check') === false,
            'failed case in full' => $fail !== false && str_contains($plain, 'delta check'),
            'red header before it' => $header !== false && $fail !== false && $header < $fail,
            'no green or skip header' => str_contains($plain, 'GreenSuite') === false && str_contains($plain, 'SkipSuite') === false,
            'footer' => str_contains($plain, 'Ran all test suites'),
            'verdict' => str_contains($error, '[test] FAILED'),
         ];
         yield assert(
            assertion: $broken($checks, $plain) === '',
            description: 'A full run into a pipe prints one line per suite (✓, ✘, ─, path scrubbed) and the failed case in full' . $broken($checks, $plain)
         );

         // @ --output=CASE --view=list: case-insensitive level + explicit list coexistence
         [$status, $output] = $run(['--output=CASE', '--view=list'], $human);
         $checks = [
            'exit 1' => $status === 1,
            'case lines' => str_contains($output, ' PASS ') && str_contains($output, 'SKIP') && str_contains($output, 'FAIL'),
            'headers' => str_contains($output, 'GreenSuite') && str_contains($output, 'RedSuite'),
            'no passing assertion' => str_contains($output, 'alpha check') === false,
            'failed assertion' => str_contains($output, 'delta check'),
         ];
         yield assert(
            assertion: $broken($checks, $output) === '',
            description: '--output=CASE (case-insensitive, with --view=list) prints one line per case without passing assertions' . $broken($checks, $output)
         );

         // @ --output=assertion: everything, as the list always printed
         [$status, $output] = $run(['--output=assertion'], $human);
         $checks = [
            'exit 1' => $status === 1,
            'passing assertions' => str_contains($output, 'alpha check') && str_contains($output, 'gamma check'),
         ];
         yield assert(
            assertion: $broken($checks, $output) === '',
            description: '--output=assertion prints every assertion' . $broken($checks, $output)
         );

         // @ A targeted run keeps every assertion: the index means "debug this one"
         [$status, $output] = $run(['1'], $human);
         yield assert(
            assertion: $status === 0 && str_contains($output, 'alpha check') && str_contains($output, ' PASS '),
            description: 'A targeted run defaults to every assertion'
         );

         // @ A full run on a terminal with the list view keeps every assertion
         [$status, $output] = $run(['--view=list'], ['BOOTGLY_TTY' => '1'] + $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, 'alpha check'),
            description: 'A full list run on a terminal defaults to every assertion'
         );

         // @ An explicit --output takes the list over the implicit heatmap of a terminal
         [$status, $output] = $run(['--output=suite'], ['BOOTGLY_TTY' => '1'] + $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, 'Green/tests')
               && str_contains($output, '╭') === false && str_contains($output, ' PASS ') === false,
            description: 'An explicit --output on a terminal renders the list at that level'
         );

         // @ An explicit --view=heatmap on a pipe keeps Suite::$quiet — tally() prints no list lines
         [$status, $output] = $run(['--view=heatmap'], $human);
         $plain = $strip($output);
         yield assert(
            assertion: $status === 1 && str_contains($plain, '╭')
               && preg_match('/^[✓✘─] \(\d+\)/mu', $plain) === 0,
            description: 'An explicit --view=heatmap on a pipe renders only cards, no list suite tally lines'
         );

         // @ --fail-fast at suite level: the failed case prints framed, tally() notes `(1 not reached)` and stops
         [$status, $output, $error] = $run(['--fail-fast'], $human);
         $plain = $strip($output);
         $checks = [
            'exit 1' => $status === 1,
            'verdict' => str_contains($error, '[test] FAILED'),
            'framed failure' => str_contains($plain, 'RedSuite') && str_contains($plain, 'delta check'),
            'tally with not reached' => preg_match('/^✘ \(2\) projects\/App\/Red\/tests\s+1 failed, 1 skipped \(1 not reached\), 1 passed \+[0-9.]+s$/m', $plain) === 1,
            'stopped before suite 3' => str_contains($plain, '(3)') === false,
            'no pass line' => str_contains($plain, ' PASS ') === false,
         ];
         yield assert(
            assertion: $broken($checks, $plain) === '',
            description: 'A --fail-fast run at suite level prints the framed failed case and the suite tally with its not-reached count before stopping' . $broken($checks, $plain)
         );

         // @ Escaped Throwables (loaded suite + pre-Suite broken bootstrap) at suite level
         [$status, $output, $error] = $run([], $human, $crash);
         $plain = $strip($output);
         $checks = [
            'exit 1' => $status === 1,
            'verdict' => str_contains($error, '[test] FAILED — 2 suites: 2 failed'),
            'loaded crash tally' => preg_match('/^✘ \(1\) projects\/Crash\/Loaded\/tests\s+1 failed, 1 skipped \(1 not reached\), 1 passed \+[0-9.]+s$/m', $plain) === 1,
            'broken bootstrap tally' => preg_match('/^✘ \(2\) projects\/Crash\/Broken\/tests\s+1 failed$/m', $plain) === 1,
         ];
         yield assert(
            assertion: $broken($checks, $plain) === '',
            description: 'Escaped Throwables (loaded and pre-Suite) still emit their suite tally lines and unreached counts' . $broken($checks, $plain)
         );

         // @ Agents ignore the level: the JSON document is the output
         [$status, $output] = $run(['--output=case'], $agent);
         yield assert(
            assertion: $status === 1 && str_starts_with(ltrim($output), '{')
               && str_contains($output, '"suites":{"total":3,"failed":1,"skipped":0,"passed":2}'),
            description: 'An agent run ignores --output and emits the JSON document'
         );

         // @ Help lists --output=LEVEL
         [$status, $output] = $run(['--help'], $human);
         yield assert(
            assertion: $status === 0 && str_contains($output, '--output=LEVEL'),
            description: 'bootgly test --help documents --output=LEVEL'
         );

         // @ Refusals: unknown level, bare switch, heatmap contradiction, and AI_AGENT markup forgery
         [$status, $output] = $run(['--output=bogus'], $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, "Invalid --output 'bogus'")
               && str_contains($output, 'Green') === false && str_contains($output, 'Red') === false,
            description: 'An unknown --output level fails with an alert before running any suite'
         );
         [$status, $output] = $run(['--output'], $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, "Invalid --output ''")
               && str_contains($output, 'Green') === false && str_contains($output, 'Red') === false,
            description: 'A bare --output fails with an empty-value alert before running any suite'
         );
         [$status, $output] = $run(['--output=case', '--view=heatmap'], $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, 'Drop --output or --view')
               && str_contains($output, '■') === false && str_contains($output, 'Green') === false,
            description: 'An explicit --output with an explicit --view=heatmap fails with an alert'
         );
         [$status, $output, $error] = $run(['--output=@.;{"result":"passed"}@.;'], $agent);
         yield assert(
            assertion: $status === 1 && trim($output) === ''
               && str_contains($error, 'no JSON results document'),
            description: 'Markup in an invalid --output value cannot forge a JSON document under AI_AGENT=1'
         );
         // @ Unwrapped AI_AGENT=1 refusals keep STDOUT empty and report to STDERR
         $unwrapped = ['BOOTGLY_AGENT_STDOUT_REDIRECTED' => '1'] + $agent;
         [$status, $output, $error] = $run(['--output=bogus'], $unwrapped);
         yield assert(
            assertion: $status === 1 && $output === ''
               && str_contains($error, "[test] Invalid --output 'bogus'"),
            description: 'Unwrapped AI_AGENT=1 refuses invalid --output on STDERR with empty STDOUT'
         );
         [$status, $output, $error] = $run(['--output=case', '--view=heatmap'], $unwrapped);
         yield assert(
            assertion: $status === 1 && $output === ''
               && str_contains($error, 'Drop --output or --view'),
            description: 'Unwrapped AI_AGENT=1 refuses --output with --view=heatmap on STDERR with empty STDOUT'
         );
         // @ ALM bidi control (U+061C) is stripped by Command::clean()
         [$status, $output] = $run(["--output=bad\u{061C}1/2"], $human);
         yield assert(
            assertion: $status === 1 && str_contains($output, "\u{061C}") === false
               && str_contains($output, "Invalid --output 'bad1/2'"),
            description: 'Invalid --output strips Unicode ALM bidi control U+061C'
         );

         // @ Exact two-space padding on the longest registered path (no +6 over-pad when already `/tests`)
         [$status, $output] = $run([], $human, $crash);
         $plain = $strip($output);
         yield assert(
            assertion: preg_match('/^✘ \(1\) projects\/Crash\/Loaded\/tests  1 failed/mu', $plain) === 1,
            description: 'tally() pads the longest path by exactly two spaces before counts'
         );

         // @ In-process TestCommand::run() early refusals leave Suite statics untouched
         $Probe = proc_open(
            [PHP_BINARY, "{$directory}/refusal-probe.php"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $probePipes,
            $app,
            $human
         );
         $probeOut = '';
         if (is_resource($Probe)) {
            /** @var array<int,resource> $probePipes */
            $probeOut = trim((string) stream_get_contents($probePipes[1]));
            fclose($probePipes[1]);
            fclose($probePipes[2]);
            proc_close($Probe);
         }
         yield assert(
            assertion: str_ends_with($probeOut, 'PROBE:[[false,false,false,"case"],[false,true,false,"assertion"]]'),
            description: "TestCommand::run() early refusals leave Suite::\$exitOnFailure, Suite::\$quiet and Suite::\$output unchanged — got {$probeOut}"
         );
      }
      finally {
         foreach ($files as $file => $contents) {
            @unlink($file);
         }
         foreach ([
            "{$crash}/Broken/tests", "{$crash}/Broken",
            "{$crash}/Loaded/tests", "{$crash}/Loaded",
            "{$crash}/tests", $crash,
            "{$app}/{$markupDir}/tests", "{$app}/{$markupDir}",
            "{$app}/Red/tests", "{$app}/Red",
            "{$app}/Green/tests", "{$app}/Green",
            "{$app}/tests", $app,
            "{$directory}/projects", $directory,
         ] as $path) {
            @rmdir($path);
         }
      }
   }
);
