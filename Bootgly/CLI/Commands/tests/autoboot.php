<?php

use Bootgly\ACI\Tests\Suite;

return new Suite(
   // * Config
   autoBoot: __DIR__,
   autoInstance: true,
   autoReport: true,
   autoSummarize: true,
   exitOnFailure: true,
   // * Data
   suiteName: 'Command class test',
   tests: [
      '_Commands-register-01',
      'Commands-route-01',
      'Commands-help-01',
      'TestCommand-help-01',
      'TestCommand-view-01',
      'TestCommand-verdict-01',
      // ! Appended last so earlier case indexes stay stable.
      'TestCommand-scope-01',
      'TestCommand-scope-02',
      'TestCommand-nesting-01',
      'Scripts-bootstrap-01',
      'TestCommand-crash-01',
      // # TEST-14: a closure suite that ran none of its cases fails the run
      'TestCommand-vacant-01',
      // # 1.1.1: an unreadable project registry is named as such
      'TestCommand-registry-01',
      // # CMD-35: a Composer consumer's own script boots through `vendor/autoload.php`
      'Scripts-library-01',
      // # ROOT-5: a library consumer's own `test` argument is its own
      'Scripts-library-02',
      // # --output: how deep the list goes (one line per suite in CI)
      'TestCommand-output-01',
   ]
);
