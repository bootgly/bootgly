<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache(Shared): a writer killed between any two writes loses its own write at most',
   skip: extension_loaded('shmop') === false
      || extension_loaded('sysvsem') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: function () {
      $config = [
         'driver' => 'shared',
         'prefix' => 'k:',
         'segment' => random_int(0x20000000, 0x6fffffff),
         'size' => 32_768,
      ];
      $Cache = new Cache($config);
      $Whole = new Cache(['prefix' => ''] + $config);

      // ! A copy of the format whose process is killed right before the write
      //   number `$left`, and which notes the offset and the bytes of each one
      $source = (string) file_get_contents(new ReflectionClass(Segment::class)->getFileName());
      $source = str_replace(
         ['final class Segment', 'shmop_write($this->Memory, $bytes, $offset)'],
         [
            "final class Segment_5_12\n{\n   public static int \$left = -1;\n   public static int \$throw = 0;\n   /** @var array<int,array{0:int,1:string}> */\n   public static array \$writes = [];\n",
            '$this->cut($offset, $bytes)',
         ],
         $source,
         $replaced
      );
      $source = str_replace("public static array \$writes = [];\n\n{\n", <<<'PHP'
      public static array $writes = [];

      private function cut (int $offset, string $bytes): int
      {
         if (self::$left-- === 0) {
            \posix_kill(\posix_getpid(), SIGKILL);
         }
         // ! What a signal handler that throws does to it
         if (self::$throw === 1) {
            throw new RuntimeException('Interrupted.');
         }
         self::$writes[] = [$offset, $bytes];

         return shmop_write($this->Memory, $bytes, $offset);
      }

      PHP, $source, $opened);
      if ($replaced !== 2 || $opened !== 1) {
         throw new RuntimeException('The source of Segment changed: this spec cannot instrument it.');
      }
      eval(substr($source, strlen('<?php')));
      $twin = 'Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment_5_12';

      // : Null when the map, the free count and the journal say what the chains do
      $audit = static function () use ($Cache): null|string {
         $Cache->check('any');
         $Segment = (fn (): object => $this->Segment)->call($Cache->Driver);

         return (function (): null|string {
            $owned = [];
            for ($bucket = 0; $bucket < $this->buckets; $bucket++) {
               for ($block = $this->follow($bucket, 0); $block !== 0; $block = $Record->next) {
                  $Record = $this->load($block);
                  if ($Record === null) {
                     return "corrupt record at {$block}";
                  }
                  foreach ($this->measure($Record) as [$start, $span]) {
                     for ($index = $start; $index < $start + $span; $index++) {
                        if (isset($owned[$index])) {
                           return "two owners of {$index}";
                        }
                        $owned[$index] = true;
                     }
                  }
               }
            }
            $map = shmop_read($this->Memory, $this->map, $this->blocks);
            for ($index = 1; $index <= $this->blocks; $index++) {
               if (($map[$index - 1] !== "\0") !== isset($owned[$index])) {
                  return "map of {$index}";
               }
            }
            $free = $this->blocks - count($owned);

            return $this->free === $free ? null : "{$this->free} free, not {$free}";
         })->call($Segment);
      };

      // ! The state each operation starts from: one record in each case
      $large = str_repeat('l', 9_000);
      $prepare = static function (bool $full) use ($Cache, $Whole, $large): void {
         $Whole->clear();
         $Cache->store('large', $large);
         $Cache->store('kept', 'kept');
         $Cache->store('old', 'old', 0, ['tag']);
         $Cache->store('counter', 41);
         // ? No free block at all
         try {
            for ($index = 0; $full; $index++) {
               $Cache->store("fill{$index}", $index);
            }
         }
         catch (RuntimeException) {
            // Full
         }
         // ? Three free blocks, never neighbors
         foreach ($full ? [3, 5, 7] : [] as $index) {
            $Cache->delete("fill{$index}");
         }
      };
      $write = static fn (string $key, int|string $value): Closure => static function (object $Twin) use ($key, $value): void {
         $Twin->write("k:{$key}", 2, '', $value, 0, $Twin->find("k:{$key}"));
      };
      // # What each one may leave: the old answer or the new one, of its key alone
      $operations = [
         'create' => [false, $write('new', serialize('new')), 'new', [null, 'new']],
         'create in pieces' => [true, $write('new', serialize(str_repeat('n', 60))), 'new', [null, str_repeat('n', 60)]],
         'create a large one' => [
            false,
            $write('new', serialize(str_repeat('n', 17_000))),
            'new',
            [null, str_repeat('n', 17_000)]
         ],
         'replace' => [false, $write('old', serialize('next')), 'old', ['old', 'next']],
         'replace in its own space' => [
            true,
            $write('large', serialize(str_repeat('L', 9_000))),
            'large',
            [$large, null, str_repeat('L', 9_000)]
         ],
         'delete' => [false, static function (object $Twin): void {
            $Twin->remove($Twin->find('k:old'));
         }, 'old', ['old', null]],
         // ! Every record of the prefix but the untagged ones: `old` alone changes
         'remove by tag' => [false, static function (object $Twin): void {
            $Twin->sift(0, 'k:', 'tag');
         }, 'old', ['old', null]],
         'count' => [false, static function (object $Twin): void {
            $Twin->advance($Twin->find('k:counter'), 42);
         }, 'counter', [41, 42]],
         'format' => [false, static function (object $Twin): void {
            $Twin->format();
         }, null, []],
      ];

      try {
         foreach ($operations as $operation => [$full, $Operate, $changed, $answers]) {
            $broken = [];
            $seen = [];
            // @@ Killed before its first write, its second, … until it survives
            for ($left = 0; $left < 60; $left++) {
               $prepare($full);
               $PID = pcntl_fork();
               if ($PID === -1) {
                  throw new RuntimeException('Failed to fork.');
               }
               if ($PID === 0) {
                  try {
                     $Twin = new $twin(shmop_open($config['segment'], 'w', 0, 0));
                     $Twin->open();
                     $twin::$left = $left;
                     $Operate($Twin);
                  }
                  finally {
                     // ! It survived. Never back into the test runner, whose
                     //   shutdown an exit() would run
                     pcntl_signal(SIGALRM, SIG_DFL);
                     posix_kill(posix_getpid(), SIGALRM);
                     sleep(10);
                  }
               }
               pcntl_waitpid($PID, $status);

               $kept = [];
               foreach (['large' => $large, 'kept' => 'kept', 'old' => 'old', 'counter' => 41] as $key => $value) {
                  if ($key !== $changed) {
                     $kept[] = $Cache->fetch($key) === $value;
                  }
               }
               $wrong = match (true) {
                  // ? A format cut in the middle empties the segment, or did not begin
                  $changed === null => in_array($kept, [[true, true, true, true], [false, false, false, false]], true) === false,
                  default => in_array(false, $kept, true)
                     || in_array($seen[] = $Cache->fetch($changed), $answers, true) === false
               };
               $structure = $audit();
               if ($wrong || $structure !== null || $Cache->increment('counter') < 1) {
                  $broken[$left] = $structure ?? 'a value';
               }

               // ?: It got to its end
               if (pcntl_wtermsig($status) !== SIGKILL) {
                  break;
               }
            }

            yield assert(
               assertion: $broken === []
                  && $left > 0 && $left < 60
                  && ($changed === null || end($seen) === end($answers)),
               description: "{$operation}: killed before each of its {$left} writes, every other record and every block is accounted for: "
                  . json_encode($broken)
            );
         }

         // # Many removed under one lock: each one is whole, or gone
         $broken = [];
         for ($left = 0; $left < 60; $left++) {
            $prepare(false);
            for ($index = 0; $index < 8; $index++) {
               $Cache->store("many{$index}", str_repeat('m', $index * 40), 0, ['many']);
            }
            $PID = pcntl_fork();
            if ($PID === -1) {
               throw new RuntimeException('Failed to fork.');
            }
            if ($PID === 0) {
               try {
                  $Twin = new $twin(shmop_open($config['segment'], 'w', 0, 0));
                  $Twin->open();
                  $twin::$left = $left;
                  $Twin->sift(0, 'k:', 'many');
               }
               finally {
                  pcntl_signal(SIGALRM, SIG_DFL);
                  posix_kill(posix_getpid(), SIGALRM);
                  sleep(10);
               }
            }
            pcntl_waitpid($PID, $status);
            $whole = $Cache->fetch('large') === $large && $Cache->fetch('kept') === 'kept' && $Cache->fetch('old') === 'old';
            for ($index = 0; $index < 8; $index++) {
               $whole = $whole && in_array($Cache->fetch("many{$index}"), [null, str_repeat('m', $index * 40)], true);
            }
            $structure = $audit();
            if ($whole === false || $structure !== null) {
               $broken[$left] = $structure ?? 'a value';
            }
            if (pcntl_wtermsig($status) !== SIGKILL) {
               break;
            }
         }
         yield assert(
            assertion: $broken === [] && $left >= 25 && $left < 60 && $Cache->check('many0') === false && $Cache->check('many7') === false,
            description: "Eight records removed by tag, killed before each of the {$left} writes: " . json_encode($broken)
         );

         // # A process that outlives its own recovery finishes it later
         $prepare(false);
         $Dying = new $twin(shmop_open($config['segment'], 'w', 0, 0));
         $Living = new $twin(shmop_open($config['segment'], 'w', 0, 0));
         $Living->open();
         $Living->find('k:kept');
         $Dying->open();
         $twin::$writes = [];
         // ! As if killed right after the journal opened, with its blocks taken
         $Record = $Dying->find('k:old');
         (fn () => $this->begin(0, $Record->block))->call($Dying);
         (fn () => $this->link($Record->bucket, $Record->previous, $Record->next))->call($Dying);
         $twin::$throw = 1;
         $thrown = 0;
         try {
            $Living->open();
         }
         catch (RuntimeException) {
            $thrown++;
         }
         $twin::$throw = 0;
         $Living->open();
         $Living->write('k:next', 2, '', 7, 0, $Living->find('k:next'));
         $structure = $audit();
         yield assert(
            assertion: $thrown === 1 && $structure === null && $Cache->fetch('next') === 7 && $Cache->fetch('old') === null,
            description: 'An exception that crosses the recovery leaves it to the next lock of the same process: '
               . json_encode([$thrown, $structure])
         );

         // # The journal opens with its names in one aligned copy: the blocks an
         //   old one names may belong to somebody else by now
         $prepare(false);
         $Twin = new $twin(shmop_open($config['segment'], 'w', 0, 0));
         $Twin->open();
         $twin::$writes = [];
         $write('old', serialize('next'))($Twin);
         $Twin->remove($Twin->find('k:kept'));
         $orders = [];
         foreach ($twin::$writes as [$offset, $bytes]) {
            if ($offset < 16 && $offset + strlen($bytes) > 8) {
               $orders[] = [$offset, strlen($bytes), substr($bytes, 0, 8) === str_repeat("\0", 8)];
            }
         }
         yield assert(
            assertion: $orders === [[8, 8, false], [8, 16, true], [8, 8, false], [8, 16, true]]
               && $audit() === null,
            description: 'The journal opens with its names in one copy of 8 bytes, and closes: ' . json_encode($orders)
         );
      }
      finally {
         if ($Cache->Driver instanceof Shared) {
            $Cache->Driver->destroy();
         }
      }
   }
);
