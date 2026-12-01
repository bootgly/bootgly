<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'Suite: `failures` names each failed case on one line, for runners that drive a nested Suite',

   test: new Assertions(Case: function (): Generator {
      // ! Specs on disk, written here so the probe owns its fixtures
      $directory = Temporaries::reserve('suite-failures');
      $write = static function (string $name, string $assertion, string $color = '') use ($directory): void {
         file_put_contents(
            "{$directory}/{$name}.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: '{$name}',\n"
               . "   test: function () {\n"
               . "      yield assert(assertion: {$assertion}, description: \"{$color}{$name} checks\\nits second line\");\n"
               . "   }\n"
               . ");\n"
         );
      };

      // ! Save the runner's global state — the probe runs failing cases
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $assertions = Assertions::$count;
      $enabled = Results::$enabled;

      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = false;

         $write('f1-passing', 'true');
         $write('f2-failing', 'false');
         $write('f3-passing', 'true');
         $write('f4-failing', '1 === 2', '\\e[96m');
         // ! An Advanced-API failure carries the assertion's own description
         file_put_contents(
            "{$directory}/f5-advanced.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Assertion;\nuse Bootgly\\ACI\\Tests\\Assertions;\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: 'f5-advanced',\n"
               . "   test: new Assertions(Case: function (): Generator {\n"
               . "      yield (new Assertion(description: 'f5 compares'))->expect(1)->to->be(2)->assert();\n"
               . "   })\n"
               . ");\n"
         );
         // ! A skipped case is not a failure
         file_put_contents(
            "{$directory}/f6-skipped.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(description: 'f6-skipped', skip: true, test: function () {\n"
               . "   yield assert(assertion: false, description: 'f6 never runs');\n"
               . "});\n"
         );

         $Mixed = new Suite(
            tests: ['f1-passing', 'f2-failing', 'f3-passing', 'f4-failing', 'f5-advanced', 'f6-skipped'],
            autoReport: true,
            exitOnFailure: false,
            suiteName: 'failures probe (mixed)'
         );
         $Mixed->autoboot($directory);
         $Mixed->autoinstance(true);

         // ! A failure outside any case, and one with neither description nor message
         $Mixed->records[] = ['case' => 0, 'file' => '', 'status' => 'failed', 'results' => [], 'description' => null, 'message' => 'aborted', 'debug' => null, 'elapsed' => null];
         $Mixed->records[] = ['case' => 9, 'file' => 'f9-bare', 'status' => 'failed', 'results' => [], 'description' => null, 'message' => null, 'debug' => null, 'elapsed' => null];
         $failures = $Mixed->failures;

         yield (new Assertion(description: 'one line per failed case, in run order: no line break, no color code, skipped cases left out — ' . json_encode($failures)))
            ->expect([count($failures), ...array_slice($failures, 0, 2), ...array_slice($failures, 3)])
            ->to->be([
               5,
               'f2-failing: f2-failing checks its second line',
               'f4-failing: f4-failing checks its second line',
               '(suite): aborted',
               'f9-bare: failed',
            ])
            ->assert();

         yield (new Assertion(description: 'an Advanced-API failure names the assertion\'s description, then its message — ' . json_encode($failures[2] ?? null)))
            ->expect([
               str_starts_with($failures[2] ?? '', 'f5-advanced: f5 compares ('),
               str_ends_with($failures[2] ?? '', ')'),
               str_contains($failures[2] ?? '', "\n") || str_contains($failures[2] ?? '', "\e"),
            ])
            ->to->be([true, true, false])
            ->assert();

         $Passing = new Suite(
            tests: ['f1-passing', 'f3-passing'],
            autoReport: true,
            exitOnFailure: false,
            suiteName: 'failures probe (passing)'
         );
         $Passing->autoboot($directory);
         $Passing->autoinstance(true);

         yield (new Assertion(description: 'a Suite with no failed case lists none'))
            ->expect($Passing->failures)
            ->to->be([])
            ->assert();
      }
      finally {
         // ! Restore
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         Results::$enabled = $enabled;
         array_map('unlink', glob("{$directory}/*.Test.php") ?: []);
         @rmdir($directory);
      }
   })
);
