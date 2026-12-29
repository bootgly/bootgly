<?php

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   Separator: new Separator(line: true),
   description: '',
   test: function () {
      $root = Temporaries::reserve('file-set-contents');
      try {
         // ! A copy of the real file: the tracked one is never written
         copy(__DIR__ . '/1.1-construct-real_file.Test.php', "{$root}/1.1-construct-real_file.Test.php");

         // @ Valid
         $File1 = new File("{$root}/1.1-construct-real_file.Test.php");
         // @ get file contents
         $contents = $File1->contents;
         // @ set new file contents
         $File1->contents = PHP_EOL . '--TEST--';
         yield assert(
            assertion: $File1->lines === 2,
            description: 'Invalid Modified File lines count: ' . $File1->lines
         );

         // @ revert file contents
         $File1->contents = $contents;
         yield assert(
            assertion: $File1->lines === 24,
            description: 'Invalid Reverted File lines count: ' . $File1->lines
         );

         // @ Invalid
         $File2 = new File('');
         // @ get file contents
         $contents = $File2->contents;
         // @ set new file contents
         $File2->contents = PHP_EOL . '--TEST--';
         yield assert(
            assertion: $File2->lines === null,
            description: 'File #2 lines to invalid file should be null!'
         );

         // ---

         $File3 = new File("{$root}/1.1.3-fake.Test.php");
         // @ get file contents
         $contents = $File3->contents;
         // @ set new file contents
         $File3->contents = PHP_EOL . '--TEST--';
         yield assert(
            assertion: $File3->lines === null,
            description: 'File #3 lines to invalid file should be null!'
         );
      }
      finally {
         remove_recursively($root);
      }
   }
);
