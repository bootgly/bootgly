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
use Bootgly\ACI\Logs\Data\Levels;
use Bootgly\ACI\Logs\Data\Record;
use Bootgly\ACI\Logs\Handlers\File;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: 'A log line a refused storage loses is reported with the folder and its chmod',
   test: function () {
      $base = Temporaries::reserve('logs-refused-storage');
      $project = Context::$project;
      $root = Context::$root;

      try {
         mkdir("{$base}/App", 0755);
         chmod("{$base}/App", 0775);
         Context::bind('App', "{$base}/App/storage/");
         $path = "{$base}/App/storage/logs/app.log";
         $written = new File($path)->handle(new Record(Levels::Notice, 'app', 'line'));
         $reported = implode("\n", array_keys((array) new ReflectionProperty(File::class, 'reported')->getValue()));

         yield assert(
            assertion: $written === false
               && is_dir("{$base}/App/storage") === false
               && str_contains($reported, "{$path}|ancestor {$base}/App ")
               && str_contains($reported, "`chmod g-w {$base}/App`"),
            description: 'the refusal is reported once with its reason, and nothing is created'
         );
      }
      finally {
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
