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
   description: 'A refused project storage names every folder of its chain that others may write to',
   test: function () {
      $base = Temporaries::reserve('context-refusal-chain');
      $project = Context::$project;
      $root = Context::$root;

      try {
         mkdir("{$base}/kit/projects/App/storage", 0755, true);
         Context::bind('App', "{$base}/kit/projects/App/storage/");

         // @ What an installation made under umask 0002 looks like
         chmod("{$base}/kit", 0775);
         chmod("{$base}/kit/projects/App", 0775);
         chmod("{$base}/kit/projects/App/storage", 0775);
         $refused = Context::prepare(create: false);
         $reason = Context::$reason;
         yield assert(
            assertion: $refused === false
               && str_contains($reason, "`chmod g-w {$base}/kit/projects/App/storage`")
               && str_contains($reason, "`chmod g-w {$base}/kit/projects/App`")
               && str_contains($reason, "`chmod g-w {$base}/kit`")
               && str_contains($reason, "{$base}/kit/projects is") === false,
            description: "one refusal names the three folders, and not the sound one between them: {$reason}"
         );

         // @ The same with a storage that does not exist yet: nothing is created
         rmdir("{$base}/kit/projects/App/storage");
         $refused = Context::prepare();
         $reason = Context::$reason;
         yield assert(
            assertion: $refused === false
               && is_dir("{$base}/kit/projects/App/storage") === false
               && str_contains($reason, "`chmod g-w {$base}/kit/projects/App`")
               && str_contains($reason, "`chmod g-w {$base}/kit`"),
            description: "a missing storage is not created under loosened folders: {$reason}"
         );

         // @ The commands it named are enough
         chmod("{$base}/kit", 0755);
         chmod("{$base}/kit/projects/App", 0755);
         yield assert(
            assertion: Context::prepare() === true && Context::$reason === '' && is_dir("{$base}/kit/projects/App/storage"),
            description: 'once they are run the storage is prepared: ' . Context::$reason
         );
      }
      finally {
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
