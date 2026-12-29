<?php

use Bootgly\ABI\IO\FS\Dir;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: '',
   // ? Root is refused nothing: the change would be made, and would stay
   skip: posix_geteuid() === 0,
   test: function () {
      // @ Invalid
      $Dir = new Dir('/usr/sbin');
      $Dir->permissions = 0750;
      yield assert(
         assertion: $Dir->permissions === false,
         description: 'The /usr/sbin directory cannot have modified permissions!'
      );
   }
);
