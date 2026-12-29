<?php

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\IO\FS\File;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: '',
   test: function () {
      $root = Temporaries::reserve('file-open-append');
      try {
         // ! Both files exist when they are opened below: each mode creates its own here
         new File("{$root}/_fake_private_file-1.Test.php")->open(File::CREATE_APPEND_WRITEONLY_MODE);
         new File("{$root}/_fake_private_file-2.Test.php")->open(File::CREATE_APPEND_READ_WRITE_MODE);

         // @ Valid
         // Basedir valid
         // a
         $File10 = new File("{$root}/_fake_private_file-1.Test.php");
         $File10->open(File::CREATE_APPEND_WRITEONLY_MODE);
         yield assert(
            assertion: is_resource($File10->handler),
            description: 'Invalid File #1.0 handler in real File!'
         );
         $File10->close();
         $File10->delete();

         // a+
         $File11 = new File("{$root}/_fake_private_file-2.Test.php");
         $File11->open(File::CREATE_APPEND_READ_WRITE_MODE);
         yield assert(
            assertion: is_resource($File11->handler),
            description: 'Invalid File #1.1 handler in new File!'
         );
         $File11->close();

         // @ Empty
         $File21 = new File('');
         $File21->open(File::CREATE_APPEND_WRITEONLY_MODE);
         yield assert(
            assertion: is_resource($File21->handler) === false,
            description: 'Invalid File #2.1 handler in empty File!'
         );
         $File21->close();

         $File22 = new File('');
         $File22->open(File::CREATE_APPEND_READ_WRITE_MODE);
         yield assert(
            assertion: is_resource($File22->handler) === false,
            description: 'Invalid File #2.2 handler in empty File!'
         );
         $File22->close();

         // @ Invalid
         // Basedir invalid
         $File31 = new File("{$root}/&/2.1.3-fake.Test.php");
         $File31->open(File::CREATE_APPEND_WRITEONLY_MODE);
         yield assert(
            assertion: is_resource($File31->handler) === false,
            description: 'Invalid File #3.1 handler in fake File!'
         );
         $File31->close();

         $File32 = new File("{$root}/&/2.1.3-fake.Test.php");
         $File32->open(File::CREATE_APPEND_READ_WRITE_MODE);
         yield assert(
            assertion: is_resource($File32->handler) === false,
            description: 'Invalid File #3.2 handler in fake File!'
         );
         $File32->close();
      }
      finally {
         remove_recursively($root);
      }
   }
);
