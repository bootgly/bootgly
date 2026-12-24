<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Suite\Test;


final class CacheKnown_5_17
{
   public static int $awake = 0;
   public int $number = 1;


   public function __wakeup (): void
   {
      self::$awake++;
   }
}


return new Test(
   description: 'Cache(Shared): a record read before is read again, whatever was remembered of it',
   skip: extension_loaded('shmop') === false || extension_loaded('sysvsem') === false,
   test: function () {
      $config = [
         'driver' => 'shared',
         'prefix' => 'n:',
         'segment' => random_int(0x20000000, 0x6fffffff),
         'size' => 262_144,
         'classes' => [CacheKnown_5_17::class],
      ];
      // ! Two objects with one segment: what a worker does is news to the other
      $One = new Cache($config);
      $Two = new Cache($config);
      $Whole = new Cache(['prefix' => ''] + $config);
      $inside = static fn (Cache $Cache, Closure $Work): mixed => (function () use ($Work): mixed {
         return $Work->call($this->Segment);
      })->call($Cache->Driver);

      try {
         // # Whatever changes a record this cache knows is seen
         $changes = [
            'another value of the same size' => [static fn () => $Two->store('k', 'BBBB', 50), ['BBBB', 50]],
            'a longer value' => [static fn () => $Two->store('k', str_repeat('B', 900), 50), [str_repeat('B', 900), 50]],
            'an integer' => [static fn () => $Two->store('k', 7, 50), [7, 50]],
            'another expiry' => [static fn () => $Two->renew('k', 90), ['AAAA', 90]],
            'its removal' => [static fn () => $Two->delete('k'), [null, -2]],
            'its removal and another in its blocks' => [
               static fn () => $Two->delete('k') && $Two->store('j', 'JJJJ', 50),
               [null, -2]
            ],
            'an empty segment' => [static fn () => $Whole->clear(), [null, -2]],
            'an empty segment, and the record again' => [
               static fn () => $Whole->clear() && $Two->store('k', 'CCCC', 50),
               ['CCCC', 50]
            ],
         ];
         foreach ($changes as $change => [$Change, [$value, $left]]) {
            $One->store('k', 'AAAA', 20);
            $known = $One->fetch('k') === 'AAAA' && $One->remain('k') > 0;
            $Change();
            $answers = [$One->fetch('k'), $One->remain('k'), $One->check('k')];
            yield assert(
               assertion: $known
                  && $answers[0] === $value
                  && $answers[1] <= $left && $answers[1] >= $left - 2
                  && $answers[2] === ($value !== null),
               description: "{$change}: the other cache answers by it: " . json_encode([substr((string) json_encode($answers[0]), 0, 9), $answers[1]])
            );
         }

         // # The same bytes in other blocks: what is written goes to those
         $moved = [];
         foreach (['store', 'increment', 'renew'] as $operation) {
            // ! In one second, or the expiry would tell them apart
            do {
               $second = time();
               $One->store('k', 5, 50);
               $One->fetch('k');
               $Two->store('k', 5, 50);
            }
            while (time() !== $second);
            match ($operation) {
               'store' => $One->store('k', 6, 50),
               'increment' => $One->increment('k'),
               'renew' => $One->renew('k', 90)
            };
            $moved[$operation] = [$Two->fetch('k'), $Two->remain('k') > 50, $One->fetch('k')];
         }
         yield assert(
            assertion: $moved === ['store' => [6, false, 6], 'increment' => [6, false, 6], 'renew' => [5, true, 5]],
            description: 'A record another cache wrote again is changed where it is now: ' . json_encode($moved)
         );

         // # What this cache wrote over a record it knows, it knows as well
         $One->store('own', str_repeat('o', 300), 50, ['before']);
         $own = [];
         foreach ([
            [7, 20, []], ['text', 0, ['tag', 'other']], [[1, 2], 70, []], [str_repeat('p', 700), 0, ['last']], [8, 0, []],
         ] as [$value, $TTL, $tags]) {
            $One->store('own', $value, $TTL, $tags);
            $left = $One->remain('own');
            $own[] = $One->fetch('own') === $value && $Two->fetch('own') === $value
               && ($TTL === 0 ? $left === -1 : $left <= $TTL && $left >= $TTL - 2)
               && $One->renew('own', 30) && $One->remain('own') >= 28
               && $Two->remain('own') >= 28;
         }
         $One->store('own', 'tagged', 0, ['tag']);
         $One->invalidate('tag');
         yield assert(
            assertion: $own === [true, true, true, true, true] && $One->check('own') === false,
            description: 'Each value written over another one reads back whole: ' . json_encode($own)
         );

         // # A counter two workers share, turn by turn
         $sums = [];
         for ($turn = 0; $turn < 6; $turn++) {
            $sums[] = ($turn % 2 === 0 ? $One : $Two)->increment('count', 2, 60);
         }
         yield assert(
            assertion: $sums === [2, 4, 6, 8, 10, 12] && $One->fetch('count') === 12 && $Two->fetch('count') === 12,
            description: 'Two caches count together: ' . json_encode($sums)
         );

         // # One chain: a known record whose neighbors come and go
         $buckets = $inside($One, fn (): int => $this->buckets);
         $locate = static fn (string $key): int => $inside($One, function () use ($key): int {
            $this->locate("n:{$key}");

            return $this->bucket;
         });
         $chain = [];
         $bucket = $locate('c0');
         for ($index = 0; count($chain) < 4; $index++) {
            if ($locate("c{$index}") === $bucket) {
               $chain[] = "c{$index}";
            }
         }
         [$last, $middle, $first, $other] = $chain;
         $rounds = [];
         foreach ([$last, $middle, $first] as $key) {
            $One->store($key, $key, 60);
         }
         $read = static fn (): array => [$One->fetch($last), $One->fetch($middle), $One->fetch($first)];
         $rounds[] = $read() === [$last, $middle, $first] && $read() === [$last, $middle, $first];
         $Two->delete($middle);
         $rounds[] = $read() === [$last, null, $first];
         $Two->store($middle, 'again', 60);
         $rounds[] = $read() === [$last, 'again', $first];
         $One->store($last, 'moved', 60);
         $rounds[] = $One->delete($first) && $read() === ['moved', 'again', null];
         $One->delete($last);
         $rounds[] = $read() === [null, 'again', null] && $Two->fetch($middle) === 'again';
         yield assert(
            assertion: $rounds === [true, true, true, true, true],
            description: "Three records of one bucket of {$buckets}: " . json_encode($rounds)
         );

         // # A record is linked before what its bucket holds now, not what it held
         //   when this cache searched it, under another lock
         $Fresh = new Cache($config);
         $searched = $Fresh->fetch($first);
         $Two->store($last, 'last', 60);
         $inside($Fresh, function () use ($first, $other): void {
            $this->open();
            $this->write("n:{$first}", 2, '', 7, 0, null);
            // ! And with a key of another bucket searched in between
            $this->find('n:nobody');
            $this->write("n:{$other}", 2, '', 8, 0, null);
         });
         $kept = [$Two->fetch($last), $Two->fetch($middle), $Two->fetch($first), $Two->fetch($other)];
         yield assert(
            assertion: $searched === null && $kept === ['last', 'again', 7, 8],
            description: 'A write that no search came before keeps its neighbors: ' . json_encode($kept)
         );

         // # Bytes changed with no lock and no index
         $Memory = shmop_open($config['segment'], 'w', 0, 0);
         $point = static fn (string $key): int => $inside(
            $One,
            fn (): int => $this->point($this->find("n:{$key}")->block)
         );
         $One->store('raw', 'AAAA', 60);
         $One->fetch('raw');
         $at = $point('raw');
         // ! After the 48 of the header, `n:raw` and `s:4:"`
         shmop_write($Memory, 'ZZZZ', $at + 48 + 5 + 5);
         $seen = $One->fetch('raw');
         shmop_write($Memory, pack('V', 0), $at + 8);
         yield assert(
            assertion: $seen === 'ZZZZ' && $One->fetch('raw') === null && $One->check($middle) === false,
            description: 'A known record is checked again when a byte of it changed: ' . json_encode($seen)
         );

         // # The index says which record it is, not what this cache wrote last
         $One->store('index', 'first');
         $at = $inside($One, function (): int {
            $this->find('n:index');

            return 64 + ($this->Records['n:index']->bucket * 4);
         });
         $link = shmop_read($Memory, $at, 4);
         $One->store('index', 'second');
         $second = $One->fetch('index');
         // ! The bytes of the first are still there: its blocks are only free
         shmop_write($Memory, $link, $at);
         yield assert(
            assertion: $second === 'second' && $One->fetch('index') === 'first',
            description: 'A record is found where the index leads'
         );
         $Whole->clear();

         // # Its own neighbor is not part of it
         $One->store('left', 1);
         $One->store('right', 1);
         $One->fetch('left');
         $Known = $inside($One, fn (): object => $this->Records['n:left']);
         $Two->store('right', 2);
         $Two->increment('right');
         $One->fetch('left');
         yield assert(
            assertion: strlen($Known->head) === $Known->length && $Known->length === 48 + strlen('n:left')
               && $inside($One, fn (): object => $this->Records['n:left']) === $Known,
            description: 'A record stays known while the one beside it changes'
         );

         // # A key that is in pieces is not among the bytes compared: the record is
         //   read again, and its key with it
         $Pieces = new Cache(['segment' => random_int(0x20000000, 0x6fffffff), 'size' => 4_096] + $config);
         $Other = new Cache(['segment' => $Pieces->Config->segment, 'size' => 4_096] + $config);
         try {
            for ($count = 0; ; $count++) {
               $Pieces->store("p{$count}", $count);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         for ($index = 1; $index < $count - 1; $index += 2) {
            $Pieces->delete("p{$index}");
         }
         $name = 'a key of more than sixteen bytes';
         $pieces = [];
         try {
            foreach (['searched' => false, 'written over a known one' => true] as $case => $over) {
               $Pieces->delete($name);
               if ($over) {
                  $Pieces->delete('p0');
                  $Pieces->delete('p2');
                  $Pieces->store($name, 1);
                  $Pieces->fetch($name);
                  $Pieces->store('p0', 0);
               }
               $Pieces->store($name, 'in pieces');
               $read = $Pieces->fetch($name);
               $pieces[$case] = $inside($Pieces, function () use ($name, $read): array {
                  $Record = $this->find("n:{$name}");
                  $known = isset($this->Records["n:{$name}"]);
                  // ! One byte of its key, in the second extent
                  shmop_write($this->Memory, 'X', $this->point($Record->more) + 8);

                  return [$read, $Record->span, $known];
               });
               $pieces[$case][] = $Pieces->fetch($name);
               $pieces[$case][] = $Other->fetch($name);
               $inside($Pieces, function (): void {
                  $this->open();
                  $this->format();
               });
               for ($index = 0; $index < $count; $index++) {
                  $Pieces->store("p{$index}", $index);
               }
               for ($index = 1; $index < $count - 1; $index += 2) {
                  $Pieces->delete("p{$index}");
               }
            }
         }
         finally {
            if ($Pieces->Driver instanceof Shared) {
               $Pieces->Driver->destroy();
            }
         }
         yield assert(
            assertion: $pieces['searched'] === ['in pieces', 1, false, null, null]
               && array_slice($pieces['written over a known one'], 2) === [false, null, null],
            description: 'A record whose key is in pieces is never a known one: ' . json_encode($pieces)
         );

         // # What is remembered has a limit
         for ($index = 0; $index < 1_200; $index++) {
            $One->increment("many{$index}");
            $One->fetch("many{$index}");
         }
         $known = $inside($One, fn (): int => count($this->Records));
         $long = str_repeat('l', 400);
         $One->store($long, 'long');
         $answers = [$One->fetch($long), $One->fetch($long)];
         yield assert(
            assertion: $known > 0 && $known <= 1_024 && $answers === ['long', 'long']
               && $inside($One, fn (): bool => isset($this->Records["n:{$long}"])) === false
               && $One->fetch('many0') === 1 && $One->fetch('many1199') === 1,
            description: "Of 1,200 records {$known} are remembered, and none with a key too long to compare"
         );

         // # What is remembered never shows: a key may be a session, a value a token
         $One->store('token:SECRET-KEY', ['token' => 'SECRET-VALUE'], 60);
         $One->fetch('token:SECRET-KEY');
         $One->renew('token:SECRET-KEY', 60);
         // ! And one too long to be remembered: it is in the record read last
         $long = 'SECRET-LONG-' . str_repeat('k', 300);
         $One->store($long, 'SECRET-VALUE');
         $One->fetch($long);
         $seed = $inside($One, fn (): string => $this->seed);
         ob_start();
         var_dump($One);
         print_r($One);
         $dump = (string) ob_get_clean();
         yield assert(
            assertion: str_contains($dump, 'Segment') && str_contains($dump, 'proven') && str_contains($dump, 'head')
               && str_contains($dump, 'SECRET') === false && strlen($seed) === 16 && str_contains($dump, $seed) === false,
            description: 'A dump of the cache shows no key, no value and not the seed of the index'
         );
         // ! An export asks every property, also of a record nothing was read into
         $One->store('export', 1);
         $One->fetch('export');
         $export = @var_export($One, true);
         yield assert(
            assertion: str_contains((string) $export, 'Segment'),
            description: 'A cache in use can be exported'
         );

         // # renew() after fetch(): the same bytes are not decoded twice, unless
         //   they name a class
         $One->store('object', new CacheKnown_5_17, 60);
         $One->fetch('object');
         CacheKnown_5_17::$awake = 0;
         $renewed = [$One->renew('object', 60), $One->renew('object', 60)];
         $awake = CacheKnown_5_17::$awake;
         $One->store('item', ['a' => 1], 20);
         $One->fetch('item');
         // ! Bytes that decode no more, of the same length
         $at = $point('item');
         $bytes = serialize(['a' => 1]);
         $start = $at + 48 + strlen('n:item');
         $found = shmop_read($Memory, $start, strlen($bytes)) === $bytes;
         shmop_write($Memory, 'x', $start);
         $refused = $One->renew('item', 500);
         yield assert(
            assertion: $renewed === [true, true] && $awake === 2
               && $found && $refused === false && $One->remain('item') === -2,
            description: "An object wakes up at each renewal ({$awake}), and changed bytes are decoded again"
         );

         // # Values told by their bytes, and values that are not
         $deep = [];
         for ($level = 0; $level < 20; $level++) {
            $deep = [$deep, $level];
         }
         $shared = 'x';
         $values = [
            'an array' => [['a' => [1, 'b', null, true]], true],
            'references' => [[&$shared, &$shared], true],
            'a deep array' => [$deep, true],
            'numbers with decimals' => [['a' => 1.5], true],
            'nothing is NAN' => [NAN, false],
            'nor an array with it' => [[NAN], false],
            'an object is itself alone' => [new CacheKnown_5_17, false],
            'nor an array with one' => [[new CacheKnown_5_17], false],
            'null' => [null, true],
         ];
         $wrong = [];
         foreach ($values as $case => [$value, $expected]) {
            $One->store('value', $value);
            if (
               $One->swap('value', $value, 'next') !== $expected
               || ($One->fetch('value') === 'next') !== $expected
            ) {
               $wrong[] = $case;
            }
            $One->store('value', $value);
            if ($One->evict('value', $value) !== $expected || $One->check('value') === $expected) {
               $wrong[] = "{$case} (evict)";
            }
         }
         // ! An array inside itself has no end to compare
         $loop = [1];
         $loop[1] = &$loop;
         $One->store('value', 'text');
         if ($One->swap('value', $loop, 'next') || $One->evict('value', $loop)) {
            $wrong[] = 'an array inside itself';
         }
         yield assert(
            assertion: $wrong === [],
            description: 'swap() and evict() compare by identity, whatever tells it: ' . json_encode($wrong)
         );
         // ! Bytes that no `serialize()` writes, of a value that is identical
         $inside($One, function (): void {
            $this->write('n:value', 2, '', 'a:1:{i:0;d:1.50;}', 0, $this->find('n:value'));
         });
         yield assert(
            assertion: $One->swap('value', ['another'], 'no') === false && $One->swap('value', [1.5], 'yes'),
            description: 'The same value in other bytes is found by decoding it'
         );
      }
      finally {
         if ($One->Driver instanceof Shared) {
            $One->Driver->destroy();
         }
      }

      // # A sweep goes over the whole index, however many locks it takes
      $Large = new Cache(['segment' => random_int(0x20000000, 0x6fffffff), 'size' => 6_291_456] + $config);
      try {
         $Large->check('any');
         [$buckets, $locate] = [
            $inside($Large, fn (): int => $this->buckets),
            static fn (string $key): int => $inside($Large, function () use ($key): int {
               $this->locate($key);

               return $this->bucket;
            })
         ];
         // ! In the first bucket, the last one, and at each side of the longest
         //   stretch of one lock. A key for each would take a long search: the
         //   records go where the index is told
         $edges = [0, 1, 255, 256, 4_095, 4_096, 16_383, 16_384, $buckets - 2, $buckets - 1];
         $inside($Large, function () use ($edges): void {
            foreach ($edges as $edge) {
               $this->find("edge{$edge}");
               $this->bucket = $edge;
               $this->first = 0;
               $this->write("edge{$edge}", 0, '', 1, 1, null);
            }
         });
         $removed = $Large->purge();
         yield assert(
            assertion: $buckets > 16_384 && $removed === count($edges) && $locate('edge0') !== -1
               && $inside($Large, fn (): bool => $this->free === $this->blocks),
            description: "{$removed} expired records at the edges of {$buckets} buckets are removed"
         );
         // ! Far from one another, in every block of 600: a link to a multiple of
         //   256 starts with an empty byte
         $starts = $inside($Large, function (): int {
            $starts = 0;
            for ($index = 0; $index < 600; $index++) {
               $this->find("far{$index}");
               $this->bucket = $index * 32;
               $this->first = 0;
               $this->write("far{$index}", 0, '', 1, 1, null);
               $starts += $this->follow($index * 32, 0) % 256 === 0 ? 1 : 0;
            }

            return $starts;
         });
         $removed = $Large->purge();
         yield assert(
            assertion: $starts > 0 && $removed === 600,
            description: "{$removed} of 600 expired records with empty buckets between them are removed"
         );
         for ($index = 0; $index < 2_000; $index++) {
            $Large->store("s{$index}", $index, $index % 2 === 0 ? 0 : 60, ['odd']);
         }
         $Large->invalidate('none');
         $kept = $Large->purge();
         $sweeps = $inside($Large, function (): int {
            $this->sweep(0, 0);

            return $this->visited;
         });
         $Large->invalidate('odd');
         // ! What one lock reads: 5 MiB of another cache's values take a few
         $Bulk = new Cache(['prefix' => 'bulk:', 'segment' => $Large->Config->segment] + $config);
         for ($index = 0; $index < 84; $index++) {
            $Bulk->store("text{$index}", str_repeat('.', 62_000));
         }
         $Large->check('any');
         [$read, $blocks] = $inside($Large, function (): array {
            $this->sift(0, 'n:');

            return [$this->visited, $this->blocks];
         });
         $Large->clear();
         $bulk = $Bulk->check('text0') && $Bulk->check('text83');
         $Bulk->clear();
         $Large->check('any');
         yield assert(
            assertion: $read > 0 && $read <= 35_000 && $blocks > 80_000 && $bulk,
            description: "A search under a prefix goes over {$read} used blocks of {$blocks} in one lock"
         );
         yield assert(
            assertion: $kept === 0 && $sweeps < 8_192 && $Large->check('s0') === false && $Large->check('s1999') === false
               && $inside($Large, fn (): bool => $this->free === $this->blocks),
            description: "2,000 records take more than one lock (the first goes over {$sweeps} buckets), and all are removed"
         );
      }
      finally {
         if ($Large->Driver instanceof Shared) {
            $Large->Driver->destroy();
         }
      }
   }
);
