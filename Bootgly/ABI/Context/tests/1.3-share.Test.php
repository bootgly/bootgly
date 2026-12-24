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
   description: 'A shared folder follows the umask below the storage root, which stays closed to the group',
   test: function () {
      $base = Temporaries::reserve('context-share');
      $project = Context::$project;
      $root = Context::$root;
      $mask = umask(0002);
      $modes = static function (string ...$folders) use ($base): string {
         clearstatcache();

         return implode(' ', array_map(
            static fn (string $folder): string => decoct((int) @fileperms("{$base}/{$folder}") & 0777),
            $folders
         ));
      };

      try {
         // @ Below the storage of the mounted project
         Context::bind('App', "{$base}/App/storage/");
         $made = Context::share("{$base}/App/storage/locks/migrations");
         $found = $modes('App', 'App/storage', 'App/storage/locks', 'App/storage/locks/migrations');
         yield assert(
            assertion: $made === true && $found === '755 755 775 775' && Context::prepare() === true,
            description: "the project's storage is closed, what is below it is shared: {$found}"
         );

         // @ The storage itself
         Context::bind('Two', "{$base}/Two/storage/");
         $made = Context::share("{$base}/Two/storage/");
         $found = $modes('Two/storage');
         yield assert(
            assertion: $made === true && $found === '755',
            description: "asked for the storage itself, it is closed too: {$found}"
         );

         // @ Outside any known storage: the last folder only
         $made = Context::share("{$base}/One/storage/cache");
         $found = $modes('One', 'One/storage', 'One/storage/cache');
         yield assert(
            assertion: $made === true && $found === '755 755 775',
            description: "outside the storage only the last folder is shared: {$found}"
         );

         // @ A folder whose name only begins as the storage's
         $made = Context::share("{$base}/Two/storage2/locks/migrations");
         $found = $modes('Two/storage2', 'Two/storage2/locks', 'Two/storage2/locks/migrations');
         yield assert(
            assertion: $made === true && $found === '755 755 775',
            description: "a neighbour of the storage is not taken for it: {$found}"
         );

         // @ An existing folder keeps its mode, and a tighter umask is honoured
         chmod("{$base}/One/storage/cache", 0700);
         umask(0077);
         $made = Context::share("{$base}/One/storage/cache") && Context::share("{$base}/Three/storage/cache");
         $found = $modes('One/storage/cache', 'Three/storage', 'Three/storage/cache');
         yield assert(
            assertion: $made === true && $found === '700 700 700',
            description: "an existing folder and a tighter umask are left alone: {$found}"
         );

         // @ What cannot be created is answered, not raised
         file_put_contents("{$base}/file", '');
         yield assert(
            assertion: @Context::share("{$base}/file/logs") === false,
            description: 'a folder below a file is not created'
         );
      }
      finally {
         umask($mask);
         Context::bind($project, $root);
         remove_recursively($base);
      }
   }
);
