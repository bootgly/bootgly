<?php

use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\IO\FS\Dir;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


return new Test(
   description: '',
   test: function () {
      // @ Valid
      $root = Temporaries::reserve('dir-permissions');
      try {
         $Dir1 = new Dir($root);
         $Dir1->permissions = 0750;
         yield assert(
            assertion: $Dir1->permissions === 0750,
            description: "Current directory permissions (set): {$Dir1->permissions}"
         );

         clearstatcache();
         yield assert(
            assertion: (fileperms($root) & 0777) === 0750,
            description: 'The directory itself has the permissions that were set'
         );
      }
      finally {
         remove_recursively($root);
      }
   }
);
