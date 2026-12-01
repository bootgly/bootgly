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
use const PHP_BINARY;
use const PHP_EOL;
use function array_map;
use function assert;
use function constant;
use function count;
use function explode;
use function fclose;
use function file_put_contents;
use function function_exists;
use function glob;
use function ini_get;
use function ini_set;
use function is_array;
use function is_resource;
use function json_decode;
use function json_encode;
use function mkdir;
use function opcache_get_status;
use function proc_close;
use function proc_open;
use function realpath;
use function rmdir;
use function rtrim;
use function str_repeat;
use function stream_get_contents;
use function strrchr;
use function trim;
use function unlink;
use function var_export;
use Throwable;

use Bootgly\ACI\Tests\Assertions;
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
      // ! A `JIT: false` suite whose closure autoBoot throws after its probe ran
      $explode = static function () use ($directory): void {
         $tests = "{$directory}/boom/tests";
         @mkdir($tests, 0o755, true);
         file_put_contents(
            "{$tests}/autoboot.php",
            "<?php\n\nuse Bootgly\\ACI\\Tests\\Suite;\n\n"
               . "return new Suite(\n"
               . "   autoBoot: function (Suite \$Suite) {\n"
               . "      \$GLOBALS['BOOTGLY_SPEC_JIT'] = ini_get('opcache.jit');\n"
               . "      throw new RuntimeException('boom');\n"
               . "   },\n"
               . "   JIT: false,\n"
               . "   suiteName: 'boom',\n"
               . "   tests: ['1.1-probe'],\n"
               . ");\n"
         );
      };

      // ! Save the runner's global state — the probe suites run under a runner of their own
      $exitOnFailure = Suite::$exitOnFailure;
      $quiet = Suite::$quiet;
      $Observer = Suite::$Observer;
      $enabled = Results::$enabled;
      $assertions = Assertions::$count;
      $JIT = ini_get('opcache.jit');
      // ! Only a JIT enabled at startup can be turned off and on at runtime
      $Status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
      $live = is_array($Status) && ($Status['jit']['enabled'] ?? false) === true;

      try {
         Suite::$quiet = true;
         Results::$enabled = false;
         $Command = new TestCommand;

         // @ A process whose JIT is disabled at startup: setting it warns, and a
         //   `JIT: false` suite still runs — the warning never reaches the error handler
         $write('off', false);
         $constants = '';
         foreach ([
            'BOOTGLY_ROOT_BASE', 'BOOTGLY_ROOT_DIR', 'BOOTGLY_WORKING_BASE', 'BOOTGLY_WORKING_DIR',
            'BOOTGLY_STORAGE_BASE', 'BOOTGLY_STORAGE_DIR', 'BOOTGLY_VERSION', 'BOOTGLY_ENVIRONMENT'
         ] as $constant) {
            $value = var_export(constant($constant), true);
            $constants .= "define('{$constant}', {$value});\n";
         }
         $root = var_export(BOOTGLY_ROOT_DIR, true);
         $suite = var_export("{$relative}/off/tests", true);
         file_put_contents(
            "{$directory}/child.php",
            "<?php\n{$constants}define('BOOTGLY_SAPI', PHP_SAPI);\ndefine('BOOTGLY_TTY', false);\n"
               . "spl_autoload_register(function (string \$class) {\n"
               . "   \$file = {$root} . str_replace('\\\\', '/', \$class) . '.php';\n"
               . "   if (is_file(\$file)) { include \$file; }\n"
               . "});\n"
               . "require {$root} . 'Bootgly/ABI/autoboot.php';\n"
               . "\$control = false;\n"
               . "try { ini_set('opcache.jit', '0'); } catch (ErrorException) { \$control = true; }\n"
               . "Bootgly\\ACI\\Tests\\Suite::\$quiet = true;\n"
               . "Bootgly\\ACI\\Tests\\Results::\$enabled = false;\n"
               . "\$GLOBALS['BOOTGLY_SPEC_JIT'] = null;\n"
               . "\$failed = null;\n"
               . "\$error = null;\n"
               . "try { \$failed = (new Bootgly\\commands\\TestCommand)->test({$suite}, null)->failed; }\n"
               . "catch (Throwable \$Throwable) { \$error = \$Throwable->getMessage(); }\n"
               . "echo PHP_EOL, json_encode([\$control, \$GLOBALS['BOOTGLY_SPEC_JIT'] !== null, \$failed, \$error]), PHP_EOL;\n"
         );
         $process = proc_open(
            [PHP_BINARY, '-d', 'opcache.enable_cli=1', '-d', 'opcache.jit=disable', "{$directory}/child.php"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            BOOTGLY_WORKING_DIR
         );
         // ! The verdict is the last line of stdout; stderr (a run trace the
         //   environment turns on, a warning) is evidence only
         $output = '';
         $errors = '';
         if (is_resource($process)) {
            /** @var array<int,resource> $pipes */
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
         }
         $line = strrchr(rtrim($output), PHP_EOL);
         $child = json_decode($line === false ? rtrim($output) : $line, true);

         // ? A PHP without OPcache cannot disable the JIT at startup: nothing to warn about
         if (is_array($child) && $child[0] === false) {
            yield assert(
               assertion: $child[3] === null,
               description: 'without OPcache, a `JIT: false` suite still runs: ' . json_encode($child)
            );
         }
         else {
            yield assert(
               assertion: $child === [true, true, 0, null],
               description: 'with opcache.jit=disable at startup, a `JIT: false` suite runs and passes without an error: ' . json_encode($child ?? "{$output}{$errors}")
            );
         }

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

         // @ A closure autoBoot that throws still gets its JIT back
         $explode();
         $GLOBALS['BOOTGLY_SPEC_JIT'] = null;
         $thrown = null;
         try {
            $Command->test("{$relative}/boom/tests", null);
         }
         catch (Throwable $Throwable) {
            $thrown = $Throwable->getMessage();
         }
         $observed = [$GLOBALS['BOOTGLY_SPEC_JIT'], $thrown, ini_get('opcache.jit')];

         yield assert(
            assertion: $observed === ['0', 'boom', 'tracing'],
            description: 'a `JIT: false` autoBoot that throws ran with opcache.jit=0, and tracing is back: ' . json_encode($observed)
         );
      }
      finally {
         // ! Restore — the runner's state first: a failing restore of the JIT must not leave it muted
         Suite::$exitOnFailure = $exitOnFailure;
         Suite::$quiet = $quiet;
         Suite::$Observer = $Observer;
         Results::$enabled = $enabled;
         Assertions::$count = $assertions;
         unset($GLOBALS['BOOTGLY_SPEC_JIT']);
         @unlink("{$directory}/child.php");
         foreach (['off', 'on', 'boom'] as $name) {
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
