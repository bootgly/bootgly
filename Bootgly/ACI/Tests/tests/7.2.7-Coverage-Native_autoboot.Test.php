<?php

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Coverage;
use Bootgly\ACI\Tests\Coverage\Drivers\Native;
use Bootgly\ACI\Tests\Coverage\Drivers\Native\Universe;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\tests\fixtures\NativeAutoboot;


return new Test(
   description: 'Coverage — autoboot routes autoloaded classes through Native coverage',

   test: new Assertions(Case: function (): Generator {
      if ((bool) ini_get('opcache.enable_cli')) {
         yield true;
         return;
      }

      // ! Tracked and only read: the driver refuses every path with `/tmp/` in it
      $class = NativeAutoboot::class;
      $file = __DIR__ . '/fixtures/NativeAutoboot.php';
      $file = str_replace('\\', '/', realpath($file) ?: $file);
      $active = Native::$active;
      $mode = Native::$mode;
      $stack = Native::$stack;
      $isolated = $active === false;

      // ? Loaded before, the class would not go through the hook again
      yield (new Assertion(description: 'the fixture class was not loaded before'))
         ->expect(class_exists($class, false))
         ->to->be(false)
         ->assert();

      try {
         $covered = false;
         if ($isolated) {
            Coverage::reset();
            Universe::reset();

            $Coverage = new Coverage(new Native(explicit: true));
            $Coverage->start();
            try {
               $loaded = class_exists($class);
            }
            finally {
               $Coverage->stop();
            }

            $covered = isset(Universe::$lines[$file]);
         }
         else {
            $loaded = class_exists($class);
            $covered = isset(Universe::$lines[$file]);
         }

         yield (new Assertion(description: 'autoload finds the fixture class'))
            ->expect($loaded)
            ->to->be(true)
            ->assert();

         yield (new Assertion(description: 'autoboot Native hook leaves the include stack balanced'))
            ->expect(Native::$stack)
            ->to->be([])
            ->assert();

         yield (new Assertion(description: 'autoloaded class file appears in Native coverage data'))
            ->expect($covered)
            ->to->be(true)
            ->assert();
      }
      finally {
         Native::$active = $active;
         Native::$mode = $mode;
         Native::$stack = $stack;

         if ($isolated) {
            Coverage::reset();
            Universe::reset();
         }
      }
   })
);
