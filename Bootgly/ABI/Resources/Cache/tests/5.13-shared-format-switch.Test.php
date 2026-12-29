<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): a segment of another format is removed, never written over',
   skip: extension_loaded('shmop') === false || extension_loaded('sysvsem') === false,
   test: function () {
      $segment = random_int(0x20000000, 0x6fffffff);
      $config = [
         'driver' => 'shared',
         'prefix' => 's:',
         'segment' => $segment,
         'size' => 262_144,
      ];
      $Cache = new Cache($config);
      $Other = new Cache($config);

      try {
         // # Bytes of some other format
         $Foreign = shmop_open($segment, 'c', 0600, 65_536);
         $bytes = str_repeat('FOREIGN!', 8_192);
         shmop_write($Foreign, $bytes, 0);
         $stored = $Cache->store('k', 'new');

         yield assert(
            assertion: $stored
               && $Cache->fetch('k') === 'new'
               && shmop_read($Foreign, 0, 65_536) === $bytes
               && shmop_size(shmop_open($segment, 'a', 0, 0)) === 262_144,
            description: 'An unknown segment keeps every byte for who is attached to it, and the key gets a new one'
         );
         unset($Foreign);

         // # The format of 1.5: PHP variables, written by ext-sysvshm. A process
         //   attached before the switch keeps its data; one that starts later
         //   takes the key back, and the caches here move on without an error
         if (extension_loaded('sysvshm') === false) {
            yield (new Assertion(description: 'The 1.5 legs: ext-sysvshm is absent'))->skip();

            return;
         }

         $Cache->Driver->destroy();
         $Old = shm_attach($segment, 262_144, 0600);
         shm_put_var($Old, 7, 'from 1.5');
         $stored = $Cache->store('k', 'from 1.6');
         shm_put_var($Old, 8, 'still writing');
         yield assert(
            assertion: $stored
               && $Cache->fetch('k') === 'from 1.6'
               && shm_get_var($Old, 7) === 'from 1.5'
               && shm_get_var($Old, 8) === 'still writing'
               && $Other->fetch('k') === 'from 1.6',
            description: 'A 1.5 process attached before the switch keeps reading and writing its own segment'
         );

         $Late = shm_attach($segment, 262_144, 0600);
         $Late === false || shm_remove($Late);
         $Late = shm_attach($segment, 262_144, 0600);
         shm_put_var($Late, 7, 'late 1.5');
         $answers = [$Cache->fetch('k'), $Cache->store('k', 'again'), $Cache->fetch('k'), $Other->fetch('k')];
         yield assert(
            assertion: $answers === [null, true, 'again', 'again']
               && shm_get_var($Late, 7) === 'late 1.5',
            description: 'A 1.5 process that starts later costs the entries, never an error: ' . json_encode($answers)
         );

         // # One of 1.5 may be smaller than this format allows
         $Cache->Driver->destroy();
         $Tiny = shm_attach($segment, 2_048, 0600);
         shm_put_var($Tiny, 7, 'tiny');
         yield assert(
            assertion: $Cache->store('k', 'after tiny') && $Cache->fetch('k') === 'after tiny'
               && shm_get_var($Tiny, 7) === 'tiny',
            description: 'A 1.5 segment of 2048 bytes is replaced like any other'
         );
      }
      finally {
         if ($Cache->Driver instanceof Shared) {
            $Cache->Driver->destroy();
         }
      }
   }
);
