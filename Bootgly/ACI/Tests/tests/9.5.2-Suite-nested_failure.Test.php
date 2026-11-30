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
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suites;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\commands\TestCommand;


return new Test(
   description: 'Suite: a Suite driven by its own `autoBoot` (the nested E2E shape) fails the outer run when a case fails, counting that case once and naming it with the Display muted',

   test: new Assertions(Case: function (): Generator {
      // ! A suite on disk the runner loads by path — relative to the directory it resolves from
      $directory = Temporaries::reserve('suite-nested');
      $base = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR ? BOOTGLY_WORKING_DIR : BOOTGLY_ROOT_DIR;
      $depth = count(explode('/', trim((string) realpath($base), '/')));
      $relative = str_repeat('../', $depth) . trim($directory, '/');

      $write = static function (string $name, string $assertion) use ($directory): void {
         $tests = "{$directory}/{$name}/tests";
         @mkdir($tests, 0o755, true);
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
               . "      \$Suite->autoboot(__DIR__);\n"
               . "      \$Suite->autoinstance(true);\n"
               . "      \$Suite->summarize();\n\n"
               . "      return true;\n"
               . "   },\n"
               . "   autoReport: true,\n"
               . "   exitOnFailure: false,\n"
               . "   suiteName: '{$name}',\n"
               . "   tests: ['1.1-probe', '1.2-probe'],\n"
               . ");\n"
         );
         foreach (['1.1-probe' => 'true', '1.2-probe' => $assertion] as $case => $value) {
            file_put_contents(
               "{$tests}/{$case}.Test.php",
               "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
                  . "return new Test(\n"
                  . "   description: '{$case}',\n"
                  . "   test: function () {\n"
                  . "      yield assert(assertion: {$value}, description: '{$case} checks');\n"
                  . "   }\n"
                  . ");\n"
            );
         }
      };

      // ! Save the runner's global state — the probe suites run under a runner of their own
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $Observer = Suite::$Observer;
      $enabled = Results::$enabled;
      $count = Suites::$count;
      $segments = Display::$segments;

      try {
         // ! The list view: cases print, no JSON document
         Suite::$quiet = false;
         Results::$enabled = false;
         Display::show(Display::MESSAGE);
         $write('failing', 'false');
         $write('passing', 'true');

         $Command = new TestCommand;
         $run = static function (string $name) use ($Command, $directory, $relative): array {
            $Ran = null;
            $Suites = new Suites(["{$relative}/{$name}/tests"]);
            $Suites->sweeping = true;
            $Suites->iterate(
               suite: 0,
               case: 0,
               iterator: function (string $suite_dir, int $index, int $suite) use ($Command, &$Ran): Suite {
                  return $Ran = $Command->test($suite_dir, $index ?: null, $suite);
               }
            );

            $output = (string) file_get_contents("{$directory}/{$name}/output.log");

            return [
               'suites' => [$Suites->failed, $Suites->passed],
               'cases' => $Ran === null ? null : [$Ran->failed, $Ran->passed, count($Ran->records)],
               // ! The runner's line, after the Display came back: `FAIL file: description`
               'named' => preg_match('/FAIL \S* 1\.2-probe: 1\.2-probe checks/', $output),
               'display' => Display::$segments,
            ];
         };

         // @ One failing case
         $observed = $run('failing');

         yield (new Assertion(description: 'a failed nested case fails the outer run once, as one failed case of two records, named in the list with the Display back — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [1, 0], 'cases' => [1, 1, 2], 'named' => 1, 'display' => Display::MESSAGE])
            ->assert();

         // @ Control: no failing case
         $observed = $run('passing');

         yield (new Assertion(description: 'a clean nested Suite passes the outer run — ' . json_encode($observed)))
            ->expect($observed)
            ->to->be(['suites' => [0, 1], 'cases' => [0, 2, 2], 'named' => 0, 'display' => Display::MESSAGE])
            ->assert();
      }
      finally {
         // ! Restore
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$Observer = $Observer;
         Results::$enabled = $enabled;
         Suites::$count = $count;
         Display::$segments = $segments;
         foreach (['failing', 'passing'] as $name) {
            array_map('unlink', glob("{$directory}/{$name}/tests/*.php") ?: []);
            @unlink("{$directory}/{$name}/output.log");
            @rmdir("{$directory}/{$name}/tests");
            @rmdir("{$directory}/{$name}");
         }
         @rmdir($directory);
      }
   })
);
