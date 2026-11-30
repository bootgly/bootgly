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


use const BOOTGLY_ROOT_DIR;
use const BOOTGLY_WORKING_DIR;
use function array_map;
use function assert;
use function count;
use function explode;
use function file_put_contents;
use function function_exists;
use function glob;
use function ini_get;
use function ini_set;
use function is_array;
use function json_encode;
use function mkdir;
use function opcache_get_status;
use function realpath;
use function rmdir;
use function str_repeat;
use function trim;
use function var_export;

use Bootgly\ACI\Tests\Results;
use Bootgly\ACI\Tests\Suite;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'test: a Suite with `JIT: false` runs its cases with `opcache.jit=0` and puts the previous value back — and runs as the process does when the JIT cannot change at runtime',

   test: function () {
      // ! A suite on disk the runner loads by path — relative to the directory it resolves from
      $directory = Temporaries::reserve('suite-jit');
      $base = BOOTGLY_ROOT_DIR !== BOOTGLY_WORKING_DIR ? BOOTGLY_WORKING_DIR : BOOTGLY_ROOT_DIR;
      $depth = count(explode('/', trim((string) realpath($base), '/')));
      $relative = str_repeat('../', $depth) . trim($directory, '/');

      $write = static function (string $name, null|bool $JIT) use ($directory): string {
         $tests = "{$directory}/{$name}/tests";
         @mkdir($tests, 0o755, true);
         $flag = var_export($JIT, true);
         file_put_contents(
            "{$tests}/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: __DIR__,\n"
               . "   autoInstance: true,\n"
               . "   autoReport: true,\n"
               . "   autoSummarize: true,\n"
               . "   JIT: {$flag},\n"
               . "   suiteName: '{$name}',\n"
               . "   tests: ['1.1-probe'],\n"
               . ");\n"
         );
         file_put_contents(
            "{$tests}/1.1-probe.Test.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite\\Test;\n\n"
               . "return new Test(\n"
               . "   description: 'probe',\n"
               . "   test: function () {\n"
               . "      \$GLOBALS['BOOTGLY_SPEC_JIT'] = ini_get('opcache.jit');\n"
               . "      yield assert(assertion: true, description: 'probe ran');\n"
               . "   }\n"
               . ");\n"
         );

         return $tests;
      };

      // ! Save the runner's global state — the probe suites run under a runner of their own
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $Observer = Suite::$Observer;
      $enabled = Results::$enabled;
      $JIT = ini_get('opcache.jit');
      // ! Only a JIT enabled at startup can be turned off and on at runtime
      $Status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
      $live = is_array($Status) && ($Status['jit']['enabled'] ?? false) === true;

      try {
         Suite::$quiet = true;
         Results::$enabled = false;
         $Command = new TestCommand;

         // ? The JIT cannot change at runtime (disabled at startup, no buffer, no OPcache)
         if ($live === false) {
            // @ JIT: false still runs, as the process does — never an error
            $write('off', false);
            $GLOBALS['BOOTGLY_SPEC_JIT'] = null;
            $Off = $Command->test("{$relative}/off/tests", null);
            $observed = [$GLOBALS['BOOTGLY_SPEC_JIT'] !== null, ini_get('opcache.jit'), $Off->failed];

            yield assert(
               assertion: $observed === [true, $JIT, 0],
               description: 'with the JIT fixed at startup, a `JIT: false` suite runs, passes and leaves opcache.jit as it was: ' . json_encode($observed)
            );

            return;
         }

         // ! A known mode to come back to, whatever this run started with
         if (ini_set('opcache.jit', 'tracing') === false) {
            yield assert(
               assertion: false,
               description: 'opcache.jit can be set at runtime: ' . json_encode(ini_get('opcache.jit'))
            );

            return;
         }

         // @ JIT: false
         $write('off', false);
         $GLOBALS['BOOTGLY_SPEC_JIT'] = null;
         $Off = $Command->test("{$relative}/off/tests", null);
         $observed = [$GLOBALS['BOOTGLY_SPEC_JIT'], ini_get('opcache.jit'), $Off->failed];

         yield assert(
            assertion: $observed === ['0', 'tracing', 0],
            description: 'a `JIT: false` suite runs with opcache.jit=0, then tracing is back: ' . json_encode($observed)
         );

         // @ Control: the default leaves the JIT alone
         $write('on', null);
         $GLOBALS['BOOTGLY_SPEC_JIT'] = null;
         $On = $Command->test("{$relative}/on/tests", null);
         $observed = [$GLOBALS['BOOTGLY_SPEC_JIT'], ini_get('opcache.jit'), $On->failed];

         yield assert(
            assertion: $observed === ['tracing', 'tracing', 0],
            description: 'a default suite runs with the JIT as it was: ' . json_encode($observed)
         );
      }
      finally {
         // ! Restore — the runner's state first: a failing restore of the JIT must not leave it muted
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$Observer = $Observer;
         Results::$enabled = $enabled;
         unset($GLOBALS['BOOTGLY_SPEC_JIT']);
         foreach (['off', 'on'] as $name) {
            array_map('unlink', glob("{$directory}/{$name}/tests/*.php") ?: []);
            @rmdir("{$directory}/{$name}/tests");
            @rmdir("{$directory}/{$name}");
         }
         @rmdir($directory);
         if ($live && $JIT !== false) {
            ini_set('opcache.jit', $JIT);
         }
      }
   }
);
