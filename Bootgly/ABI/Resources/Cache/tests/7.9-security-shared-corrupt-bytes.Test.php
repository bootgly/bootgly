<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): corrupt bytes empty the segment; they never loop, raise or read outside it',
   skip: extension_loaded('shmop') === false
      || extension_loaded('sysvsem') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: function () {
      $segment = random_int(0x20000000, 0x6fffffff);
      $size = 65_536;
      $Cache = new Cache(['driver' => 'shared', 'segment' => $segment, 'size' => $size, 'prefix' => 'c:']);
      // ! Every warning is a failure here: a read outside the segment raises one
      set_error_handler(static function (int $level, string $message): bool {
         return (error_reporting() & $level) === 0 ? false : throw new ErrorException($message);
      });

      try {
         // ! CPU time: a pause of the machine is not a loop
         $spend = static function (): float {
            $usage = getrusage();

            return $usage['ru_utime.tv_sec'] + $usage['ru_stime.tv_sec']
               + ($usage['ru_utime.tv_usec'] + $usage['ru_stime.tv_usec']) / 1e6;
         };
         // ! In a process of its own, ended after 10 s: a loop fails the case
         //   instead of stopping the run
         $run = static function (Closure $Work): mixed {
            [$Ours, $Theirs] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
            $PID = pcntl_fork();
            if ($PID === -1) {
               throw new RuntimeException('Failed to fork.');
            }
            if ($PID === 0) {
               pcntl_signal(SIGALRM, SIG_DFL);
               pcntl_alarm(10);
               try {
                  fwrite($Theirs, (string) json_encode($Work()));
               }
               catch (Throwable $Throwable) {
                  fwrite($Theirs, (string) json_encode($Throwable->getMessage()));
               }
               finally {
                  // ! Never back into the test runner
                  posix_kill(posix_getpid(), SIGKILL);
               }
            }
            fclose($Theirs);
            $answer = (string) stream_get_contents($Ours);
            pcntl_waitpid($PID, $status);

            return $answer === '' ? 'it never ended' : json_decode($answer, true);
         };

         $Cache->store('a', 'A');
         $Cache->store('large', str_repeat('L', 1_000));
         $Memory = shmop_open($segment, 'w', 0, 0);
         [$heap, $map] = (function (): array {
            $Segment = $this->Segment;

            return (fn (): array => [$this->heap, $this->map])->call($Segment);
         })->call($Cache->Driver);
         $find = static function (string $key) use ($Cache): int {
            $Cache->check($key);

            return (function () use ($key): int {
               $Segment = $this->Segment;

               return (fn (): int => $this->point($this->find("c:{$key}")->block))->call($Segment);
            })->call($Cache->Driver);
         };

         $neighbor = static function (string $key) use ($Cache): string {
            $Segment = (fn (): object => $this->Segment)->call($Cache->Driver);

            return (function () use ($key): string {
               $this->locate("c:{$key}");
               $bucket = $this->bucket;
               for ($index = 0; ; $index++) {
                  $this->locate("c:absent{$index}");
                  if ($this->bucket === $bucket) {
                     return "absent{$index}";
                  }
               }
            })->call($Segment);
         };

         // # Each number of a record and of the header, at its worst
         $damages = [
            'a record linked to itself' => [4, null],
            'a link past the heap' => [4, pack('V', 0xffffffff)],
            'no blocks' => [8, pack('V', 0)],
            'more blocks than the heap' => [8, pack('V', 0xffffffff)],
            'an extent that does not exist' => [8, pack('VV', 1, 0xfffffff0)],
            'a negative value length' => [24, pack('P', -1)],
            'the longest value length' => [24, pack('P', PHP_INT_MAX)],
            'a key longer than the segment' => [32, pack('V', 0xffffffff)],
            'tags longer than the segment' => [36, pack('V', 0xffffffff)],
            'a prefix longer than the key' => [40, pack('V', 0xffffffff)],
            'an unknown flag' => [44, pack('V', 0xff)],
         ];
         foreach ($damages as $damage => [$offset, $bytes]) {
            $Cache->store('large', str_repeat('L', 1_000));
            $at = $find('large');
            shmop_write($Memory, $bytes ?? pack('V', intdiv($at - $heap, 64) + 1), $at + $offset);

            // ? Absent keys of the same bucket: a lookup follows the whole chain
            $absent = $neighbor('large');
            $bytes = shmop_read($Memory, 0, $size);
            $answers = [];
            foreach (['fetch', 'check', 'increment', 'store', 'large', 'purge', 'invalidate', 'clear'] as $path) {
               shmop_write($Memory, $bytes, 0);
               $answers[$path] = $run(static fn (): mixed => match ($path) {
                  'fetch', 'check', 'increment' => $Cache->{$path}($absent),
                  'store' => $Cache->store($absent, 'x'),
                  'large' => $Cache->fetch('large'),
                  'purge' => $Cache->purge(),
                  'invalidate' => $Cache->invalidate('tag'),
                  'clear' => $Cache->clear()
               });
            }
            $large = $answers['large'];
            unset($answers['large']);

            yield assert(
               assertion: $answers === [
                  'fetch' => null,
                  'check' => false,
                  'increment' => 1,
                  'store' => true,
                  'purge' => 0,
                  'invalidate' => true,
                  'clear' => true,
               ]
                  && ($large === null || is_string($large) && $large !== 'it never ended')
                  && $Cache->increment('after') === 1
                  && $Cache->store('large', 'fine')
                  && $Cache->fetch('large') === 'fine',
               description: "{$damage}: every path ends, with a miss, and the cache goes on: " . json_encode($answers)
            );
         }

         // # The same, in a record of one block, where no other number tells
         $quiet = [];
         foreach ([
            'a link past the heap' => [4, pack('V', 0xffffffff)],
            'a value one byte below zero' => [24, pack('P', -1)],
            'a prefix longer than the key' => [40, pack('V', 0xffffffff)],
         ] as $damage => [$offset, $bytes]) {
            $Cache->store('one', 'x');
            $Cache->store('a', 'A');
            shmop_write($Memory, $bytes, $find('one') + $offset);
            if ($Cache->fetch('one') !== null || $Cache->fetch('a') !== null) {
               $quiet[] = $damage;
            }
         }
         yield assert(
            assertion: $quiet === [],
            description: 'A damaged record of one block empties the segment: ' . json_encode($quiet)
         );

         // # A value of no bytes is none: 0 is all up to the end for `shmop_read()`
         $Cache->clear();
         // ! Its header and its key fill five blocks: the value would start in the next
         $long = str_repeat('k', 270);
         $Cache->store($long, 'x');
         $at = $find($long);
         shmop_write($Memory, pack('VV', 5, 0), $at + 8);
         shmop_write($Memory, pack('P', 0), $at + 24);
         shmop_write($Memory, serialize('NOT ITS OWN'), $at + 320);
         $read = (function () use ($long): null|string {
            $Segment = $this->Segment;

            return $Segment->extract($Segment->find("c:{$long}"));
         })->call($Cache->Driver);
         $empty = [strlen((string) $read), $Cache->fetch($long), $Cache->check($long), $Cache->store('b', 'B')];
         yield assert(
            assertion: $empty === [0, null, false, true],
            description: 'A record of an empty value reads nothing, and is a miss: ' . json_encode($empty)
         );
         $Cache->clear();

         // # A chain that loops empties the segment, whatever key asked
         $Cache->store('large', str_repeat('L', 1_000));
         $Cache->store('a', 'A');
         $at = $find('large');
         $absent = $neighbor('large');
         shmop_write($Memory, pack('V', intdiv($at - $heap, 64) + 1), $at + 4);
         yield assert(
            assertion: $Cache->fetch($absent) === null && $Cache->fetch('large') === null && $Cache->fetch('a') === null,
            description: 'A looped chain is not followed twice: the segment is emptied'
         );

         // # The same, where the text of a prefix leads to a record its own bucket
         //   does not lead to any more
         $behind = [];
         foreach ([
            'a loop' => null,
            'a link past the heap' => pack('V', 0xffffffff),
         ] as $damage => $bytes) {
            $Cache->store('large', str_repeat('L', 1_000));
            $absent = $neighbor('large');
            $Cache->delete('large');
            // ! The last one stored is the first of the chain
            $Cache->store($absent, 'behind', 0, ['tag']);
            $Cache->store('large', str_repeat('L', 1_000));
            $at = $find('large');
            shmop_write($Memory, $bytes ?? pack('V', intdiv($at - $heap, 64) + 1), $at + 4);
            $behind[$damage] = [
               $run(static fn (): mixed => $Cache->invalidate('tag')), $Cache->fetch('large'), $Cache->increment('after')
            ];
         }
         yield assert(
            assertion: $behind === ['a loop' => [true, null, 1], 'a link past the heap' => [true, null, 1]],
            description: 'A search by prefix ends in a corrupt chain, and empties the segment: ' . json_encode($behind)
         );

         // ! 500 blocks announced for the 17 its bytes take: removing it would
         //   give back what belongs to others
         $Cache->store('large', str_repeat('L', 1_000));
         $Cache->store('a', 'A');
         shmop_write($Memory, pack('V', 500), $find('large') + 8);
         yield assert(
            assertion: $Cache->fetch('large') === null && $Cache->fetch('a') === null,
            description: 'A record in more blocks than its bytes take is corrupt'
         );

         // # The later extents of a value in pieces
         $Whole = new Cache(['driver' => 'shared', 'segment' => $segment, 'prefix' => '']);
         $damages = [
            'no blocks' => pack('V', 0),
            'more blocks than the heap' => pack('V', 0xffffffff),
            'more blocks than it needs' => pack('V', 500),
            'a next one outside the heap' => pack('VV', 1, 0xffffffff),
            'a next one before the heap' => pack('VV', 1, 0),
         ];
         foreach ($damages as $damage => $bytes) {
            $Whole->clear();
            for ($count = 0; $count < 400; $count++) {
               $Cache->store("piece{$count}", 1);
            }
            for ($index = 0; $index < 400; $index += 2) {
               $Cache->delete("piece{$index}");
            }
            // ! The rest of the heap in one record: what is left are single blocks
            $rest = (function (): int {
               $Segment = $this->Segment;

               return (fn (): int => $this->blocks - 400 - 2)->call($Segment);
            })->call($Cache->Driver);
            $Cache->store('rest', str_repeat('r', $rest * 64));
            $whole = random_bytes(3_000);
            $Cache->store('pieces', $whole);
            $read = $Cache->fetch('pieces') === $whole;
            $at = $find('pieces');
            $second = (int) unpack('V', shmop_read($Memory, $at + 12, 4))[1];
            shmop_write($Memory, $bytes, $heap + (($second - 1) * 64));
            // ! What block 0 would be reads like an extent
            shmop_write($Memory, pack('VV', 1, 0), $heap - 64);
            yield assert(
               assertion: $read && $second > 0
                  && $run(static fn (): mixed => $Cache->fetch('pieces')) === null
                  && $Cache->fetch('piece1') === null
                  && $Cache->store('pieces', 'fine') && $Cache->fetch('pieces') === 'fine',
               description: "{$damage} in the second extent of a value: a miss, and the cache goes on"
            );
         }

         // # A journal that points anywhere
         $Cache->store('a', 'A');
         shmop_write($Memory, pack('VV', 0xffffffff, 0xffffffff), 8);
         yield assert(
            assertion: $Cache->fetch('a') === null && $Cache->increment('n') === 1,
            description: 'A forged journal empties the segment'
         );
         // ! One whose record is in a bucket that holds a loop
         $Cache->store('large', str_repeat('L', 1_000));
         $at = $find('large');
         $block = intdiv($at - $heap, 64) + 1;
         shmop_write($Memory, pack('V', $block), $at + 4);
         shmop_write($Memory, pack('VV', $block, 0), 8);
         yield assert(
            assertion: $run(static fn (): mixed => $Cache->fetch('a')) === null
               && $Cache->fetch('large') === null
               && $Cache->increment('n') === 1,
            description: 'A journal that names a looped bucket is settled, not followed'
         );

         // # Numbers that pass every check one by one, and ask for the work of a
         //   thousand segments: buckets that share a chain of expired records,
         //   records that share their extents
         $Cache->clear();
         $Cache->store('kept', 'kept');
         $plant = static function (array $fields, string $key) use ($Memory, $heap): void {
            for ($block = 1; $block <= 255; $block++) {
               $next = $block < 255 ? $block + 1 : 0;
               shmop_write($Memory, pack('VVVVPPVVVV', 0, $next, ...$fields) . $key, $heap + (($block - 1) * 64));
            }
            shmop_write($Memory, str_repeat(pack('V', 1), 200), 64);
         };
         $spent = [];
         foreach ([
            'purge' => [[1, 300, 1, 30_000, 1, 0, 0, 0], 'k'],
            'invalidate' => [[900, 0, 0, 1, 2, 57_000, 2, 1], 'c:'],
            'clear' => [[1, 0, 0, 1, 2, 0, 2, 1], 'c:'],
         ] as $operation => [$fields, $key]) {
            $Whole->clear();
            $plant($fields, $key);
            for ($index = 0; $index < 600; $index++) {
               shmop_write($Memory, pack('VV', 1, 301 + $index), $heap + ((299 + $index) * 64));
            }
            $start = $spend();
            $operation === 'invalidate' ? $Cache->invalidate('zz') : $Cache->{$operation}();
            $spent[$operation] = round(($spend() - $start) * 1_000);
            $spent["{$operation} after"] = $Cache->increment('after');
         }
         yield assert(
            assertion: $spent['purge'] < 500 && $spent['invalidate'] < 500 && $spent['clear'] < 500
               && $spent['purge after'] === 1 && $spent['invalidate after'] === 1 && $spent['clear after'] === 1,
            description: 'A sweep never does more work than a sound segment can ask for: ' . json_encode($spent)
         );

         // # A graph of arrays that refer to each other multiplies its paths, not
         //   its size
         $bytes = 's:5:"O:1:"";';
         for ($depth = 200; $depth >= 1; $depth--) {
            $child = $depth + 1;
            $bytes = "a:2:{i:0;{$bytes}i:1;R:{$child};}";
         }
         $Raw = new Segment($Memory);
         $planted = $Raw->open() && $Raw->write('c:graph', 2, '', $bytes, 0, null);
         yield assert(
            assertion: $planted
               && $run(static fn (): string => gettype($Cache->fetch('graph'))) === 'array'
               && $run(static fn (): bool => $Cache->swap('graph', 'x', 'y')) === false,
            description: 'A record of 200 nested references is read once'
         );
         $hidden = 'a:2:{i:0;a:1:{i:0;O:4:"Evil":0:{}}i:1;R:2;}';
         $Raw->open() && $Raw->write('c:hidden', 2, '', $hidden, 0, null);
         yield assert(
            assertion: $Cache->fetch('hidden') === null && $Cache->check('hidden') === false,
            description: 'An undeclared class inside a referenced array is still found'
         );

         // # Random damage between operations
         mt_srand(20261224);
         $worst = 0.0;
         for ($round = 0; $round < 1_500; $round++) {
            try {
               $Cache->store('r' . ($round % 20), str_repeat('r', mt_rand(0, 500)), 0, ['tag']);
            }
            catch (RuntimeException) {
               // Refused for space: the damage left a wrong count
            }
            for ($count = mt_rand(1, 5); $count > 0; $count--) {
               [$low, $high] = match (mt_rand(0, 3)) {
                  0 => [8, 63],
                  1 => [64, $map - 1],
                  2 => [$map, $heap - 1],
                  default => [$heap, $heap + 6_000]
               };
               $bytes = match (mt_rand(0, 2)) {
                  0 => pack('V', mt_rand(0, 60)),
                  1 => "\xff\xff\xff\xff",
                  default => random_bytes(4)
               };
               shmop_write($Memory, $bytes, mt_rand($low, $high));
            }

            $start = $spend();
            foreach (['fetch', 'check', 'remain', 'delete', 'increment', 'invalidate'] as $operation) {
               try {
                  $Cache->{$operation}('r' . mt_rand(0, 19));
               }
               catch (RuntimeException) {
                  // Refused for space
               }
            }
            $worst = max($worst, ($spend() - $start) * 1_000);
         }
         $Whole->clear();
         yield assert(
            assertion: $worst < 1_000 && $Cache->store('a', 'A') && $Cache->fetch('a') === 'A',
            description: '1,500 rounds of random damage raise nothing and never hang (worst round: '
               . round($worst, 2) . ' ms of CPU)'
         );
      }
      finally {
         restore_error_handler();
         if ($Cache->Driver instanceof Shared) {
            $Cache->Driver->destroy();
         }
      }
   }
);
