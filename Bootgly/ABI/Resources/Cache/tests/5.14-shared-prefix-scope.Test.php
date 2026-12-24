<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): clear() and invalidate() stay under the prefix of the cache',
   skip: extension_loaded('shmop') === false || extension_loaded('sysvsem') === false,
   test: function () {
      $segment = random_int(0x20000000, 0x6fffffff);
      $open = static fn (string $prefix): Cache => new Cache([
         'driver' => 'shared',
         'segment' => $segment,
         'size' => 262_144,
         'prefix' => $prefix,
      ]);
      $A = $open('tenantA:');
      $B = $open('tenantB:');
      $Bare = $open('');

      try {
         foreach ([$A, $B, $Bare] as $Cache) {
            $Cache->store('k', 'v', 0, ['group', 'other']);
            $Cache->store('plain', 'p');
         }

         // # Tags
         $A->invalidate('group');
         yield assert(
            assertion: $A->fetch('k') === null && $A->fetch('plain') === 'p'
               && $B->fetch('k') === 'v' && $Bare->fetch('k') === 'v',
            description: 'A tag of one prefix leaves the same tag of another alone'
         );
         $Bare->invalidate('group');
         yield assert(
            assertion: $Bare->fetch('k') === null && $B->fetch('k') === 'v',
            description: 'An empty prefix owns its own tags only'
         );
         $B->store('k', 'untagged');
         $B->invalidate('group');
         $B->store('n', 1, 0, ['group']);
         $B->increment('n');
         $counted = $B->fetch('n');
         $B->invalidate('group');
         yield assert(
            assertion: $B->fetch('k') === 'untagged' && $counted === 2 && $B->fetch('n') === null,
            description: 'A record stored again without the tag stays, and a counter keeps the ones it has'
         );
         $B->store('t', 'v', 0, ['group-long', '', "bin\0ary"]);
         $B->invalidate('group');
         $B->invalidate('long');
         $stayed = $B->fetch('t');
         $B->invalidate("bin\0ary");
         // ! A tag that holds the bytes of another one, its length included
         $B->store('t', 'v', 0, ["x\5\0\0\0group", 'y']);
         $B->invalidate('group');
         $stayed = $stayed === 'v' && $B->fetch('t') === 'v' ? 'v' : null;
         $B->invalidate('y');
         // ! And of a cache with no prefix, past the bytes one read brings
         $Bare->store(str_repeat('k', 300), 'v', 0, ['far', 'group']);
         $Bare->store('near', 'v', 0, ["x\5\0\0\0group"]);
         $Bare->invalidate('group');
         $stayed = $Bare->fetch(str_repeat('k', 300)) === null && $Bare->fetch('near') === 'v' ? $stayed : null;
         yield assert(
            assertion: $stayed === 'v' && $B->fetch('t') === null,
            description: 'Tags match whole, any bytes'
         );

         // # Under a prefix the records are found by its text, wherever it is
         $inside = static fn (Closure $Work): mixed => (function () use ($Work): mixed {
            return $Work->call($this->Segment);
         })->call($A->Driver);
         $Long = $open('tenantA:a prefix of more bytes than one block holds:');
         $Short = $open('t');
         $Long->store('k', 'long', 0, ['group']);
         $Short->store('enantA:q', 'short', 0, ['group']);
         $A->store('k', 'v', 0, ['x', 'group']);
         $A->store('n', 7, 0, ['group']);
         $A->store('tenantA:', str_repeat('tenantA:', 400), 0, ['tenantA:']);
         $A->store('big', str_repeat('b', 5_000), 0, [str_repeat('t', 300), 'group']);
         $A->invalidate('group');
         yield assert(
            assertion: $A->fetch('k') === null && $A->fetch('n') === null && $A->fetch('big') === null
               && $A->fetch('tenantA:') === str_repeat('tenantA:', 400) && $A->fetch('plain') === 'p'
               && $Long->fetch('k') === 'long' && $Short->fetch('enantA:q') === 'short',
            description: 'A tag of one prefix leaves those of a longer and of a shorter one that starts alike'
         );
         $Long->invalidate('group');
         $Short->invalidate('group');
         yield assert(
            assertion: $Long->fetch('k') === null && $Short->fetch('enantA:q') === null
               && $A->fetch('tenantA:') !== null,
            description: 'And a prefix longer than a block is matched whole'
         );
         // ! clear() too, when what tells two of them apart is past that block
         $Twin = $open('tenantA:a prefix of more bytes than one block HOLDS:');
         $Long->store('k', 'long');
         $Twin->store('k', 'twin');
         $Long->clear();
         yield assert(
            assertion: $Long->fetch('k') === null && $Twin->fetch('k') === 'twin' && $A->fetch('plain') === 'p',
            description: 'clear() leaves a prefix that is alike for its first bytes'
         );
         $Twin->clear();
         // ! Bytes that are a record of this cache, in a value and in no index
         $A->store('real', 'r', 0, ['group']);
         $fake = $inside(function (): string {
            $Record = $this->find('tenantA:real');

            return shmop_read($this->Memory, $this->point($Record->block), $Record->length);
         });
         // ! 64 of them, 77 bytes each: every one starts at another place of a
         //   block, and one of them at the first byte
         $fakes = str_repeat($fake, 64);
         $B->store('fake', $fakes);
         // ! Whoever writes the segment may say that a record starts in each block
         $inside(function (): void {
            $Record = $this->find('tenantB:fake');
            $this->put($this->map + $Record->block - 1, str_repeat("\1", $Record->span));
         });
         $A->check('any');
         $free = $inside(fn (): int => $this->free);
         $A->invalidate('group');
         yield assert(
            assertion: strlen($fake) === 77 && $A->fetch('real') === null && $B->fetch('fake') === $fakes
               && $inside(fn (): int => $this->free) === $free + 2,
            description: 'What only reads like a record of this cache is not one: '
               . json_encode([$A->check('real'), $B->fetch('fake') === $fakes, $free, $inside(fn (): int => $this->free)])
         );
         $A->delete('tenantA:');
         $B->delete('fake');

         // # As many locks as it takes
         $removed = [];
         foreach (['invalidate', 'clear'] as $operation) {
            for ($index = 0; $index < 900; $index++) {
               $A->store("many{$index}", $index, 0, $index % 3 === 0 ? ['group'] : ['none']);
               $index % 9 === 0 && $B->store("many{$index}", $index, 0, ['group']);
            }
            $locks = 0;
            $next = 0;
            $blocks = $inside(fn (): int => $this->blocks);
            // ! What one lock goes over
            $one = $inside(function (): array {
               $count = $this->sift(0, 'tenantA:', 'nobody');

               return [$count, $this->visited];
            });
            $operation === 'invalidate' ? $A->invalidate('group') : $A->clear();
            $left = [0, 0, 0];
            for ($index = 0; $index < 900; $index++) {
               $left[$index % 3 === 0 ? 0 : 1] += $A->check("many{$index}") ? 1 : 0;
               $left[2] += $B->check("many{$index}") ? 1 : 0;
            }
            $removed[$operation] = [$one[0], $one[1] > 0 && $one[1] < 1_000 && $blocks > 3_000, $left];
         }
         yield assert(
            assertion: $removed === ['invalidate' => [0, true, [0, 600, 100]], 'clear' => [0, true, [0, 0, 100]]],
            description: '900 records take more than one lock, and exactly those of the cache go: ' . json_encode($removed)
         );
         // ! In pieces, with a prefix that is not whole in the first one
         $Wide = $open('tenantA:' . str_repeat('w', 150) . ':');
         try {
            for ($count = 0; ; $count++) {
               $B->store("piece{$count}", $count);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         for ($index = 0; $index < $count; $index += 2) {
            $B->delete("piece{$index}");
         }
         $Wide->store('k', str_repeat('l', 500), 0, ['group']);
         $Wide->store('n', 1);
         $pieces = [$Wide->check('k'), $Wide->invalidate('group'), $Wide->check('k'), $Wide->fetch('n')];
         $Wide->clear();
         $pieces[] = $Wide->check('n');
         yield assert(
            assertion: $pieces === [true, true, false, 1, false] && $B->fetch('piece1') === 1,
            description: 'A record in pieces is found by the first bytes of its prefix: ' . json_encode($pieces)
         );
         $A->store('plain', 'p');
         $B->clear();
         $B->store('plain', 'p');
         // ! A prefix whose text is in the header of a record as well: a lock may
         //   end between the two
         $Byte = $open("\1");
         for ($index = 0; $index < 700; $index++) {
            $Byte->store((string) $index, $index, 0, ['group']);
         }
         $Byte->invalidate('group');
         $left = 0;
         for ($index = 0; $index < 700; $index++) {
            $left += $Byte->check((string) $index) ? 1 : 0;
         }
         yield assert(
            assertion: $left === 0 && $A->fetch('plain') === 'p' && $B->fetch('plain') === 'p',
            description: "A prefix of one byte that every record holds: {$left} of 700 left"
         );
         // ! In the last blocks of the heap
         $ends = $inside(function (): array {
            $removed = [];
            foreach ([$this->blocks - 1, $this->blocks - 2] as $hint) {
               $this->settle();
               $this->hint = $hint;
               $this->write('tenantA:end', 8, "\5\0\0\0group", 1, 0, $this->find('tenantA:end'));
               $block = $this->find('tenantA:end')->block;
               $count = 0;
               for ($next = 0; $next < $this->blocks; $next += $this->visited) {
                  $count += $this->sift($next, 'tenantA:', 'group');
               }
               $removed[] = [$block, $count, $this->sift($this->blocks, 'tenantA:')];
            }

            return [$this->blocks, $removed];
         });
         yield assert(
            assertion: $ends[1][1] === [$ends[0] - 1, 1, 0] && $ends[1][0][1] === 1,
            description: 'A record at the end of the heap is found: ' . json_encode($ends)
         );

         // # A text that reads like records, each with a key of 2,000 blocks
         $marks = static fn (string $key): string => $inside(function () use ($key): string {
            $marks = '';
            foreach ($this->measure($this->find($key)) as [$block, $span]) {
               $marks .= shmop_read($this->Memory, $this->map + $block - 1, $span) . '|';
            }

            return $marks;
         });
         // ! At each place of a block, so that one of them starts where it should
         $forge = static function (int $span, int $key, int $tags, int $times): string {
            $cell = pack('V4P2V4', 1, 0, $span, 0, 0, 0, $key, $tags, 8, 0) . 'tenantA:AAAAAAAA';
            $text = '';
            for ($shift = 0; $shift < 64; $shift++) {
               $text .= str_repeat($cell, $times) . '.';
            }

            return $text;
         };
         $size = 2_000 * 64;
         $text = $forge(2_000, $size - 48, 0, 16);
         $B->store('text', $text);
         $A->store('last', 1, 0, ['group']);
         // ! One of few blocks, read together with the record after it
         $B->store('short', $forge(200, 200 * 64 - 48, 0, 1));
         $B->store('after', 1);
         // ! Its own view of the segment, up to date
         $A->check('any');
         // ! What is read as a key is what was located last
         $longest = [];
         foreach ([null, 'group'] as $tag) {
            $longest[] = $inside(function () use ($tag): int {
               $this->locate('');
               $this->sift(0, 'tenantA:', $tag);

               return strlen($this->key);
            });
         }
         yield assert(
            assertion: preg_match('/^\x01\x02{200,}\|$/', $marks('tenantB:text')) === 1
               && max($longest) < 64 && $B->fetch('text') === $text,
            description: 'Text is never read for a record: only its first block may start one: ' . json_encode($longest)
         );
         $B->delete('short');
         $B->delete('after');
         // ! Its tags end one byte past its first block, the last one that is read
         $A->store('e', 1, 0, ['edge']);
         $edge = $inside(fn (): int => $this->find('tenantA:e')->block - 1 - (int) strrpos(
            shmop_read($this->Memory, $this->map, $this->blocks), "\1"
         ));
         $A->invalidate('edge');
         yield assert(
            assertion: $edge === 0 && $A->fetch('e') === null,
            description: "A tag cut by the end of what was read is looked for in the record: {$edge}"
         );
         // ! With a map that says so, and with long keys, long tags and neither:
         //   the lock is given back after a few of the long ones
         $batches = [];
         foreach ([[$size - 48, 0], [16, $size - 64], [16, 0]] as [$key, $tags]) {
            $forged = $forge(2_000, $key, $tags, 16);
            $B->delete('text');
            $A->check('any');
            $batches[] = $inside(function () use ($forged): int {
               // ! From the first block on, where what it claims fits in the heap
               $this->settle();
               $this->hint = 0;
               $this->write('tenantB:text', 8, '', serialize($forged), 0, $this->find('tenantB:text'));
               $Record = $this->find('tenantB:text');
               $this->put($this->map + $Record->block - 1, str_repeat("\1", $Record->span));
               $batches = 0;
               for ($next = 0; $next < $this->blocks; $next += $this->visited) {
                  $this->sift($next, 'tenantA:');
                  $batches++;
               }

               return $batches;
            });
         }
         yield assert(
            assertion: min($batches[0], $batches[1]) >= $batches[2] + 3 && $B->fetch('text') === $forged,
            description: 'What was read counts for the work of a lock: ' . json_encode($batches)
         );
         $B->delete('text');

         // # What the map says of a record, whole and in pieces
         $A->store('one', 1);
         $A->store('long', str_repeat('l', 300));
         $before = $inside(function (): array {
            $free = $this->free;
            $this->recount();

            return [$free, $this->free];
         });
         yield assert(
            assertion: $marks('tenantA:long') === "\1\2\2\2\2\2|" && $before[0] === $before[1],
            description: 'Its first block is told from the others, and both are used: ' . json_encode($before)
         );
         try {
            for ($count = 0; ; $count++) {
               $B->store("hole{$count}", $count);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         for ($index = 0; $index < 40; $index += 2) {
            $B->delete("hole{$index}");
         }
         $A->store('pieces', str_repeat('l', 500), 0, ['group']);
         $pieces = $marks('tenantA:pieces');
         $A->invalidate('group');
         yield assert(
            assertion: preg_match('/^\x01\x02*(\|\x02+)+\|$/', $pieces) === 1 && $A->fetch('pieces') === null,
            description: 'A record in pieces starts in the first one: ' . bin2hex($pieces)
         );
         // ! A tag past the bytes one read brings, in the last record of them
         $A->store('far', 1, 0, [str_repeat('t', 200), 'group']);
         $A->store('other', 1, 0, [str_repeat('t', 200), 'grou', 'roup']);
         $A->invalidate('group');
         yield assert(
            assertion: $A->fetch('far') === null && $A->fetch('other') === 1,
            description: 'A long list of tags is read whole'
         );

         // # Clear
         $A->clear();
         yield assert(
            assertion: $A->fetch('plain') === null
               && $B->fetch('plain') === 'p' && $Bare->fetch('plain') === 'p',
            description: 'clear() of one prefix leaves the others'
         );
         $A->store('plain', 'p');
         $Bare->clear();
         yield assert(
            assertion: $A->fetch('plain') === null && $B->fetch('plain') === null && $Bare->fetch('plain') === null,
            description: 'clear() with an empty prefix empties the whole segment'
         );
      }
      finally {
         if ($A->Driver instanceof Shared) {
            $A->Driver->destroy();
         }
      }
   }
);
