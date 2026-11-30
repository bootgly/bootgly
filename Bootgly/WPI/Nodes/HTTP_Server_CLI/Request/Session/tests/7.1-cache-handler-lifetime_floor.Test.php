<?php


use Bootgly\ABI\Resources\Cache as CacheResource;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handlers\Cache;


return new Test(
   description: 'Session Cache handler: a Session::$lifetime below 1 is refused on every write, never stored as "no expiry"',
   test: function () {
      $Handler = new Cache(new CacheResource([
         'driver' => 'memory',
         'prefix' => 'session-floor:' . uniqid() . ':',
      ]));
      $lifetime = Session::$lifetime;

      try {
         // ! A live session with a revision, written under a valid lifetime
         Session::$lifetime = 100;
         $live = bin2hex(random_bytes(16));
         $revision = null;
         $Handler->commit($live, serialize(['n' => 1]), $revision);

         foreach ([0, -1] as $floor) {
            Session::$lifetime = $floor;
            $fresh = bin2hex(random_bytes(16));
            $created = null;
            $swapped = $revision;
            $calls = [
               'write' => static fn () => $Handler->write($fresh, 'a'),
               'commit (create)' => static fn () => $Handler->commit($fresh, 'a', $created),
               'commit (swap)' => static fn () => $Handler->commit($live, serialize(['n' => 2]), $swapped),
               'touch' => static fn () => $Handler->touch($live),
            ];
            $refused = [];
            foreach ($calls as $name => $Call) {
               try {
                  $Call();
                  $refused[$name] = 'accepted';
               }
               catch (InvalidArgumentException $Exception) {
                  $refused[$name] = str_contains($Exception->getMessage(), 'Session::$lifetime') ? 'refused' : $Exception->getMessage();
               }
            }
            yield assert(
               assertion: array_unique(array_values($refused)) === ['refused'],
               description: "Session::\$lifetime = {$floor}: write, create, swap and touch throw — " . json_encode($refused)
            );
            yield assert(
               assertion: $Handler->read($fresh) === false
                  && $Handler->read($live) === serialize(['n' => 1])
                  && $swapped === $revision,
               description: "Session::\$lifetime = {$floor}: nothing was written and the live session kept its data and revision"
            );
         }

         // @ The floor itself (1 second) is accepted
         Session::$lifetime = 1;
         yield assert(
            assertion: $Handler->touch($live) === true,
            description: 'Session::$lifetime = 1 renews a live session'
         );
      }
      finally {
         // ! Restore
         Session::$lifetime = $lifetime;
      }
   }
);
