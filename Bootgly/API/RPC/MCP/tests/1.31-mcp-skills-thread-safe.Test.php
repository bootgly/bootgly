<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\MCP;


use const PHP_ZTS;
use function assert;
use function json_encode;
use function str_contains;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * A thread-safe (ZTS) build resolves relative paths itself, so no walk could
 * be anchored to a skill's directory: the helper is refused at construction,
 * before anything else is judged. The images and the CI run non-thread-safe
 * builds; the spec tells the helper what its build is, and on a real ZTS one
 * the first check is the refusal itself.
 */
return new Test(
   description: 'RPC\MCP\Skills: a thread-safe (ZTS) PHP build is refused at construction',
   test: function () {
      $root = Temporaries::reserve('mcp-skills-zts');
      $Threaded = new ReflectionProperty(Skills::class, 'threaded');
      $threaded = $Threaded->getValue();

      $Refuse = static function (string $root): string {
         try {
            new Skills(root: $root);
         }
         catch (Throwable $Throwable) {
            return $Throwable::class . ': ' . $Throwable->getMessage();
         }

         return 'served';
      };

      try {
         $own = $Refuse($root);
         yield assert(
            assertion: $threaded === PHP_ZTS && ($own === 'served') === (PHP_ZTS === false),
            description: 'the helper goes by the build it runs on — observed: ' . json_encode([PHP_ZTS, $threaded, $own])
         );

         $Threaded->setValue(null, true);
         $answers = ['a directory' => $Refuse($root), 'no directory' => $Refuse("{$root}/missing")];
         $refused = true;
         foreach ($answers as $answer) {
            $refused = $refused && str_contains($answer, 'RuntimeException') && str_contains($answer, 'thread-safe (ZTS)');
         }
         yield assert(
            assertion: $refused,
            description: 'a thread-safe build is refused, whatever the root — observed: ' . json_encode($answers)
         );
      }
      finally {
         $Threaded->setValue(null, $threaded);
      }
   }
);
