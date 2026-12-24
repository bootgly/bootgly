<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Context;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'The command a refusal names can be pasted into a shell, and is enough on its own',
   test: function () {
      $base = Temporaries::reserve('context-remedy');
      $project = Context::$project;
      $root = Context::$root;

      try {
         yield assert(
            assertion: Context::quote('/srv/App-1.0/a_b/~c') === '/srv/App-1.0/a_b/~c'
               && Context::quote("/srv/Jos\xe9") === "'/srv/Jos\xe9'"
               && Context::quote('-kit') === './-kit'
               && Context::quote('~/kit') === './~/kit'
               && Context::quote("/srv/it's") === "'/srv/it'\\''s'",
            description: 'a plain path is left as it is, and no byte of another is lost'
         );

         // @@ Every command named, run by a shell, on each mode an ancestor is refused for
         $kit = "{$base}/My \$(kit); it's";
         mkdir("{$kit}/App/storage", 0755, true);
         Context::bind('App', "{$kit}/App/storage/");
         $left = [];
         $ran = 0;
         foreach ([[$kit, 0775], [$kit, 0757], [$kit, 0777], [$kit, 01777], ["{$kit}/App/storage", 01775], ["{$kit}/App/storage", 0777]] as [$folder, $mode]) {
            chmod($folder, $mode);
            Context::prepare(create: false);
            preg_match_all('/`(chmod [^`]+)`/', Context::$reason, $commands);
            foreach ($commands[1] as $command) {
               chmod($folder, $mode);
               shell_exec("{$command} 2>&1");
               clearstatcache();
               $ran++;
               if (Context::prepare(create: false) !== true) {
                  $left[] = decoct($mode) . ": {$command}: " . Context::$reason;
               }
            }
            chmod($folder, 0755);
         }
         yield assert(
            assertion: $ran === 8 && $left === [],
            description: "each of the {$ran} commands makes the storage acceptable: " . json_encode($left)
         );
      }
      finally {
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
