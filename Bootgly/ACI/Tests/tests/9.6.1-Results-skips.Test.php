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
   description: 'Results: the agent document lists the assertions each case skipped, so a skipped leg never reads as run',

   test: new Assertions(Case: function (): Generator {
      // ! Specs on disk, written here so the probe owns its fixtures
      $directory = Temporaries::reserve('results-skips');
      $write = static function (string $name, string $body) use ($directory): void {
         file_put_contents(
            "{$directory}/{$name}.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Assertion;\nuse Bootgly\\ACI\\Tests\\Assertions;\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: '{$name}',\n"
               . "   test: new Assertions(Case: function (): Generator {\n"
               . $body
               . "   })\n"
               . ");\n"
         );
      };

      // ! Save the runner's global state — the probe records into the same collector
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $assertions = Assertions::$count;
      $saved = [
         Results::$enabled, Results::$cases, Results::$suitesTotal, Results::$suitesFailed,
         Results::$suitesSkipped, Results::$suitesPassed, Results::$assertions, Results::$durationMs,
         Results::$coverage,
      ];

      try {
         Suite::$exitOnFailure = false;
         Suite::$quiet = true;
         Results::$enabled = true;
         Results::$cases = [];

         $write('s1-partial',
            "      yield (new Assertion(description: \"s1 \\e[96mapcu\\e[0m leg\\nnot run here\"))->skip();\n"
            . "      yield (new Assertion(description: 's1 memory leg'))->expect(1)->to->be(1)->assert();\n"
            . "      yield (new Assertion())->skip();\n"
         );
         $write('s2-full',
            "      yield (new Assertion(description: 's2 runs'))->expect(1)->to->be(1)->assert();\n"
         );
         // ! A description built from runtime text may carry a byte that is not UTF-8
         $write('s4-binary',
            "      yield (new Assertion(description: \"s4 \\xff leg\"))->skip();\n"
            . "      yield (new Assertion(description: 's4 runs'))->expect(1)->to->be(1)->assert();\n"
         );
         $write('s3-failing',
            "      yield (new Assertion(description: 's3 redis leg'))->skip();\n"
            . "      yield (new Assertion(description: 's3 compares'))->expect(1)->to->be(2)->assert();\n"
         );

         $Suite = new Suite(
            tests: ['s1-partial', 's2-full', 's3-failing', 's4-binary'],
            autoReport: true,
            exitOnFailure: false,
            suiteName: 'skips probe'
         );
         $Suite->autoboot($directory);
         $Suite->autoinstance(true);

         $Document = Results::compile();
         $skips = $Document['skips'] ?? null;
         $evidence = json_encode($skips);

         yield (new Assertion(description: "each case that skipped assertions is listed with their descriptions, one plain line each — {$evidence}"))
            ->expect($skips)
            ->to->be([
               ['suite' => 'skips probe', 'case' => 1, 'file' => 's1-partial', 'assertions' => ['s1 apcu leg not run here', 'assertion #3']],
               ['suite' => 'skips probe', 'case' => 3, 'file' => 's3-failing', 'assertions' => ['s3 redis leg']],
               ['suite' => 'skips probe', 'case' => 4, 'file' => 's4-binary', 'assertions' => ["s4 \xff leg"]],
            ])
            ->assert();

         yield (new Assertion(description: 'the case counts are unchanged: a case with a skipped leg still counts as passed — ' . json_encode($Document['cases'])))
            ->expect($Document['cases'])
            ->to->be(['total' => 4, 'failed' => 1, 'skipped' => 0, 'passed' => 3])
            ->assert();

         // @ The document stays one valid JSON line: the byte becomes U+FFFD
         $line = Results::encode();
         $Decoded = json_decode($line, true);
         $encoded = json_encode($line);
         yield (new Assertion(description: "a byte that is not UTF-8 is encoded as U+FFFD, never an empty document — {$encoded}"))
            ->expect([substr_count($line, PHP_EOL), $Decoded['skips'][2]['assertions'] ?? null])
            ->to->be([1, ["s4 \u{FFFD} leg"]])
            ->assert();

         // @ No skipped assertion: no key
         Results::$cases = [];
         $Clean = new Suite(tests: ['s2-full'], autoReport: true, exitOnFailure: false, suiteName: 'skips probe (clean)');
         $Clean->autoboot($directory);
         $Clean->autoinstance(true);

         yield (new Assertion(description: 'a run that skipped no assertion carries no `skips` key'))
            ->expect(array_key_exists('skips', Results::compile()))
            ->to->be(false)
            ->assert();
      }
      finally {
         // ! Restore
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Assertions::$count = $assertions;
         [
            Results::$enabled, Results::$cases, Results::$suitesTotal, Results::$suitesFailed,
            Results::$suitesSkipped, Results::$suitesPassed, Results::$assertions, Results::$durationMs,
            Results::$coverage,
         ] = $saved;
         array_map('unlink', glob("{$directory}/*.Test.php") ?: []);
         @rmdir($directory);
      }
   })
);
