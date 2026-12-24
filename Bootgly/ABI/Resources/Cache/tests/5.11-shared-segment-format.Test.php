<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): the raw segment adopts, reuses and bounds its space',
   skip: extension_loaded('shmop') === false || extension_loaded('sysvsem') === false,
   test: function () {
      $Clock = new Clock(1_000);
      $Opened = [];
      $open = static function (int $segment, int $size, string $prefix = 'p:') use ($Clock, &$Opened): Cache {
         // ! One segment at a time: a system may allow eight in a process
         foreach ($Opened as $key => $Driver) {
            if ($key !== $segment && $Driver instanceof Shared) {
               $Driver->destroy();
            }
         }
         $Cache = new Cache([
            'driver' => 'shared',
            'segment' => $segment,
            'size' => $size,
            'prefix' => $prefix,
            'clock' => $Clock,
         ]);
         $Opened[$segment] = $Cache->Driver;

         return $Cache;
      };
      $free = static fn (Cache $Cache): int => (fn (): int => $this->Segment->free)->call($Cache->Driver);
      $fill = static function (Cache $Cache, string $name, int $bytes, int $TTL = 0): int {
         for ($count = 0; $count < 100_000; $count++) {
            try {
               $Cache->store("{$name}{$count}", str_repeat('x', $bytes), $TTL);
            }
            catch (RuntimeException) {
               break;
            }
         }

         return $count;
      };

      try {
         // # An existing segment is used at its own size, whichever cache is larger
         foreach ([[32_768, 262_144], [262_144, 32_768]] as [$first, $second]) {
            $segment = random_int(0x20000000, 0x6fffffff);
            $One = $open($segment, $first);
            $One->store('one', str_repeat('1', 2_000));
            $Two = $open($segment, $second);
            $shared = $Two->fetch('one') === str_repeat('1', 2_000);
            $fits = $fill($Two, 'two', 1_000);
            $last = $fits - 1;

            yield assert(
               assertion: $shared
                  && $fits > ($first / 1_200) - 6 && $fits < $first / 1_000
                  && $One->fetch("two{$last}") === str_repeat('x', 1_000)
                  && $One->fetch('one') === str_repeat('1', 2_000),
               description: "A cache of {$second} bytes adopts a segment of {$first} as it is ({$fits} records of 1000 bytes fit)"
            );
         }

         // # A size that cannot hold a cache is refused by name, and nothing is created
         $segment = random_int(0x20000000, 0x6fffffff);
         $message = '';
         try {
            (new Cache(['driver' => 'shared', 'segment' => $segment, 'size' => 512]))->store('k', 1);
         }
         catch (RuntimeException $Exception) {
            $message = $Exception->getMessage();
         }
         $Semaphore = sem_get($segment, 1, 0600);
         $released = sem_acquire($Semaphore, true);
         sem_remove($Semaphore);
         yield assert(
            assertion: str_contains($message, '512 configured')
               && @shmop_open($segment, 'a', 0, 0) === false
               && $released,
            description: "A segment too small is refused, and the lock is given back: {$message}"
         );

         // # Freed space is whole again, whatever the sizes were
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 65_536);
         for ($index = 0; $index < 20; $index++) {
            $Cache->store("kept{$index}", "kept{$index}");
         }
         $before = $fill($Cache, 'fill', 200);
         for ($index = 0; $index < $before; $index++) {
            $Cache->delete("fill{$index}");
         }
         $blocks = $free($Cache);
         for ($cycle = 0; $cycle < 20_000; $cycle++) {
            $Cache->increment("cycle{$cycle}" . str_repeat('k', $cycle % 300), 1, 2);
            if ($cycle % 40 === 0) {
               $Clock->advance(1);
            }
         }
         $Clock->advance(5);
         $Cache->purge();
         $kept = 0;
         for ($index = 0; $index < 20; $index++) {
            $kept += $Cache->fetch("kept{$index}") === "kept{$index}" ? 1 : 0;
         }
         $Cache->check('kept0');
         $left = $free($Cache);
         yield assert(
            assertion: $left === $blocks && $fill($Cache, 'fill', 200) === $before && $kept === 20,
            description: "20,000 create/expire cycles leave the capacity as it was ({$left} of {$blocks} blocks, {$kept} kept records)"
         );

         // # Space in pieces still holds a large value
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 32_768);
         $count = $fill($Cache, 'piece', 1);
         for ($index = 0; $index < $count; $index += 2) {
            $Cache->delete("piece{$index}");
         }
         $large = random_bytes(6_000);
         $stored = $Cache->store('large', $large);
         $neighbors = true;
         for ($index = 1; $index < $count; $index += 2) {
            $neighbors = $neighbors && $Cache->fetch("piece{$index}") === 'x';
         }
         $read = $Cache->fetch('large') === $large;
         $Cache->delete('large');
         $again = $Cache->store('large', $large);
         // ! Over a small one this cache knows, and removed by what it knows
         $Cache->delete('large');
         $blocks = $free($Cache);
         $Cache->store('large', 1);
         $Cache->fetch('large');
         $Cache->store('large', $large);
         $Cache->store('large', 2);
         $Cache->delete('large');
         yield assert(
            assertion: $stored && $read && $neighbors && $again && $free($Cache) === $blocks,
            description: "A value of 6000 bytes is written over free blocks that are never neighbors, and given back ({$count} pieces)"
         );

         // # The same, where each free run holds the bytes this cache remembers
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 65_536);
         try {
            for ($count = 0; ; $count++) {
               $Cache->store("run{$count}", $count);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         for ($index = 0; $index < $count; $index++) {
            $index % 6 === 0 || $Cache->delete("run{$index}");
         }
         $blocks = $free($Cache);
         $large = random_bytes(900);
         $Cache->store('known', 1);
         $Cache->fetch('known');
         $Cache->store('known', $large);
         $read = $Cache->fetch('known') === $large;
         $Cache->delete('known');
         yield assert(
            assertion: $read && $Cache->fetch('run0') === 0 && $Cache->fetch('run6') === 6 && $free($Cache) === $blocks,
            description: 'A value of 900 bytes in runs of five blocks, over a small one this cache knows, reads back whole'
         );

         // # A value may be cut into 1024 pieces and no more: a longer chain would
         //   read as corrupt, and take every other record with it
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 524_288);
         // ! One block each: an integer takes no bytes of its own
         try {
            for ($count = 0; ; $count++) {
               $Cache->store("piece{$count}", $count);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         for ($index = 0; $index < $count; $index += 2) {
            $Cache->delete("piece{$index}");
         }
         $under = random_bytes(57_200);
         $stored = $Cache->store('pieces', $under) && $Cache->fetch('pieces') === $under;
         $Cache->delete('pieces');
         $refused = '';
         try {
            $Cache->store('pieces', random_bytes(57_444));
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }
         $last = $count - ($count % 2) - 1;
         yield assert(
            assertion: $stored
               && str_contains($refused, 'capacity exhausted')
               && $Cache->fetch('pieces') === null
               && $Cache->fetch('piece1') === 1 && $Cache->fetch("piece{$last}") === $last,
            description: "A value just under 1024 pieces round-trips; one just over is refused and its neighbors stay ({$refused})"
         );

         // # A replacement may use the space of the value it replaces; one that
         //   does not fit even there leaves everything as it was
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 32_768);
         $Cache->store('big', str_repeat('a', 20_000));
         $fill($Cache, 'rest', 1);
         $replaced = $Cache->store('big', str_repeat('b', 20_000)) && $Cache->fetch('big') === str_repeat('b', 20_000);
         $refused = '';
         try {
            $Cache->store('big', str_repeat('c', 30_000));
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }
         yield assert(
            assertion: $replaced
               && str_contains($refused, 'Shared-memory capacity exhausted while writing variable')
               && $Cache->fetch('big') === str_repeat('b', 20_000)
               && $Cache->fetch('rest0') === 'x',
            description: "In a full segment a same-size replacement fits and a larger one is refused with the old value kept ({$refused})"
         );

         // # increment() on a live counter needs no space; a new one reclaims
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 32_768);
         $Cache->store('counter', 7);
         $fill($Cache, 'soon', 100, 5);
         $fill($Cache, 'rest', 1, 5);
         $full = $Cache->increment('counter');
         $Clock->advance(6);
         yield assert(
            assertion: $full === 8 && $Cache->increment('new', 3) === 3 && $Cache->fetch('counter') === 8,
            description: 'A full segment still counts, and a new counter reclaims what expired'
         );

         // # The reclaim goes on over as many batches as it takes, from where the
         //   last one stopped, and until the counter really fits
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 1_048_576);
         $Cache->check('any');
         $locate = static function (string $key) use ($Cache): int {
            $Segment = (fn (): object => $this->Segment)->call($Cache->Driver);

            return (function () use ($key): int {
               $this->locate("p:{$key}");

               return $this->bucket;
            })->call($Segment);
         };
         $Cache->store('live', 'live');
         $picked = [];
         $last = -2;
         try {
            for ($count = 0; ; $count++) {
               $bucket = $locate("k{$count}");
               // ! Three to expire in the first batch and one far from it, never
               //   neighbors: three blocks apart hold less than three together
               $range = match (true) {
                  $bucket < 256 => 'first',
                  $bucket >= 2_048 && $bucket < 2_304 => 'far',
                  $bucket >= 512 && $bucket < 768 => 'second',
                  default => ''
               };
               $wanted = ['first' => 3, 'far' => 1, 'second' => 1][$range] ?? 0;
               $pick = $count > $last + 1 && count($picked[$range] ?? []) < $wanted;
               $Cache->increment("k{$count}", 1, $pick ? ($range === 'second' ? 50 : 5) : 0);
               if ($pick) {
                  $picked[$range][] = $count;
                  $last = $count;
               }
            }
         }
         catch (RuntimeException) {
            // Full
         }
         $Clock->advance(6);
         $wide = $Cache->increment(str_repeat('w', 139), 1, 40);
         yield assert(
            assertion: count($picked['first']) === 3 && count($picked['far']) === 1 && $wide === 1,
            description: "A counter that takes four separate blocks waits for the fourth, eight batches further ({$count} live counters)"
         );
         // ! The next reclaim starts after bucket 2048: what it needs is behind it
         $Cache->delete(str_repeat('w', 139));
         for ($index = 0; $index < 4; $index++) {
            $Cache->increment("again{$index}");
         }
         $Clock->advance(50);
         yield assert(
            assertion: $Cache->increment('wrapped') === 1,
            description: 'A reclaim that starts halfway goes round to the buckets before it'
         );
         $refused = '';
         try {
            $Cache->increment('none left');
         }
         catch (RuntimeException $Exception) {
            $refused = $Exception->getMessage();
         }
         yield assert(
            assertion: str_contains($refused, 'capacity exhausted') && $Cache->fetch('live') === 'live',
            description: 'With nothing expired a new counter is refused, and the live ones stay'
         );

         // # A free count somebody spoiled does not outlive a complete visit
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 65_536);
         $Cache->store('kept', 'kept');
         $blocks = $free($Cache);
         $Memory = shmop_open($Cache->Config->segment, 'w', 0, 0);
         $repaired = [];
         foreach (['increment', 'purge', 'probe'] as $operation) {
            shmop_write($Memory, pack('V', 0), 16);
            $Clock->advance(1);
            match ($operation) {
               'increment' => $Cache->increment('spoiled'),
               'purge' => $Cache->purge(),
               'probe' => $Cache->Driver->probe()
            };
            $Cache->check('kept');
            // ! For every process, not this one alone
            $repaired[$operation] = min($free($Cache), (int) unpack('V', shmop_read($Memory, 16, 4))[1]);
         }
         yield assert(
            assertion: $repaired === ['increment' => $blocks - 1, 'purge' => $blocks - 1, 'probe' => $blocks - 1]
               && $Cache->fetch('kept') === 'kept',
            description: 'A free count of zero is counted again by increment(), purge() and probe()'
         );

         // # What a counter keeps of the value it replaces
         $Cache->store('text', 'not a counter', 5, ['group']);
         $counted = [$Cache->increment('text'), $Cache->remain('text')];
         $Cache->invalidate('group');
         yield assert(
            assertion: $counted === [1, 5] && $Cache->fetch('text') === null,
            description: 'A counter over another live value keeps its expiry and its tags'
         );
         $Cache->store('gone', 'gone', 1);
         $Clock->advance(1);
         yield assert(
            assertion: $Cache->renew('gone', 60) === false && $Cache->fetch('gone') === null,
            description: 'renew() does not bring an expired record back'
         );

         // # The index of each segment has a seed of its own, and no write leaves it
         $seeds = [];
         foreach ([1, 2] as $turn) {
            $Other = $open(random_int(0x20000000, 0x6fffffff), 32_768);
            $Other->check('any');
            $Segment = (fn (): object => $this->Segment)->call($Other->Driver);
            $seeds[] = (fn (): string => $this->seed)->call($Segment);
         }
         $outside = [];
         foreach ([-1, 32_764] as $offset) {
            try {
               (fn () => $this->put($offset, 'ABCDEFGH'))->call($Segment);
            }
            catch (RuntimeException $Exception) {
               $outside[] = $Exception->getMessage();
            }
         }
         yield assert(
            assertion: strlen($seeds[0]) === 16 && $seeds[0] !== $seeds[1] && count($outside) === 2,
            description: 'Two segments have two seeds, and a write past either end is refused whole'
         );

         // # A SysV key has 32 bits, and the kernel reads the upper half as negative
         $keys = [];
         foreach ([0xDEC00004, -5, 0x7fffffff, 0x80000000, 0xffffffff, -0x80000000, 0x1DEC00004, -0x80000001] as $key) {
            try {
               $Other = $open($key, 32_768);
               $Other->store('k', $key);
               $keys[] = $open($key, 32_768)->fetch('k') === $key;
            }
            catch (RuntimeException $Exception) {
               $keys[] = $Exception->getMessage();
            }
         }
         yield assert(
            assertion: $keys === [
               true, true, true, true, true, true,
               'A SysV key has 32 bits: 8032092164 does not fit.',
               'A SysV key has 32 bits: -2147483649 does not fit.'
            ],
            description: 'A key of the upper half works, and one that does not fit is refused by name: ' . json_encode($keys)
         );
         $Cache = $open(random_int(0x20000000, 0x6fffffff), 65_536);

         // # The integer range has ends, not a wrap
         $Cache->store('high', PHP_INT_MAX - 1);
         $Cache->store('low', PHP_INT_MIN);
         yield assert(
            assertion: $Cache->increment('high', 5) === PHP_INT_MAX
               && $Cache->decrement('low') === PHP_INT_MIN
               && $Cache->increment('low', 1) === PHP_INT_MIN + 1
               && $Cache->decrement('low', 5_000) === PHP_INT_MIN,
            description: 'A counter stays at the end of the integer range'
         );

         // # Another cache on the segment outlives its removal
         $segment = random_int(0x20000000, 0x6fffffff);
         $One = $open($segment, 32_768);
         $Two = $open($segment, 32_768);
         $One->store('k', 1);
         $Two->fetch('k');
         $warnings = [];
         set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            if ((error_reporting() & $level) !== 0) {
               $warnings[] = $message;
            }

            return true;
         });
         try {
            $One->Driver->destroy();
            $after = [$Two->fetch('k'), $Two->store('k', 2), $One->fetch('k')];
            $One->Driver->destroy();
            $Two->Driver->destroy();
         }
         finally {
            restore_error_handler();
         }
         yield assert(
            assertion: $after === [null, true, 2] && $warnings === [],
            description: 'A cache whose segment another one destroyed starts a new one, and a second destroy() is silent: '
               . json_encode([$after, $warnings])
         );

         // # Every type reads back as itself
         $segment = $Cache->Config->segment;
         // ! Caches that never read the value: what one read last is not decoded
         //   again
         $ask = static fn (): array => [
            $open($segment, 32_768)->check('value'),
            $open($segment, 32_768)->remain('value'),
            $open($segment, 32_768)->renew('value', 50),
            $open($segment, 32_768)->remain('value'),
         ];
         $values = [0, -1, PHP_INT_MIN, 1.5, '', '5', false, true, [], ['a' => [null]], str_repeat("\0\xff", 5_000)];
         $same = true;
         foreach ($values as $value) {
            $Cache->store('value', $value, 9);
            $same = $same && $ask() === [true, 9, true, 50];
            $Cache->store('value', $value);
            $same = $same
               && $Cache->fetch('value') === $value
               && $Cache->check('value')
               && $Cache->remain('value') === -1
               && $Cache->swap('value', $value, 'next')
               && $Cache->evict('value', 'next');
         }
         $Cache->store('value', null, 9);
         $same = $same && $ask() === [true, 9, true, 50];
         $Cache->store('value', null);
         yield assert(
            assertion: $same && $Cache->fetch('value') === null && $Cache->check('value') === true,
            description: 'Integers, false, empty and binary values round-trip and compare by identity'
         );
      }
      finally {
         foreach ($Opened as $Driver) {
            if ($Driver instanceof Shared) {
               $Driver->destroy();
            }
         }
      }
   }
);
