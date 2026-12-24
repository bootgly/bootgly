<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Suite\Test;


final class CacheCart_7_10
{
   public int $number = 1;
   protected mixed $protected;
   private mixed $private;


   public function __construct (mixed $private = null, mixed $protected = null)
   {
      $this->private = $private;
      $this->protected = $protected;
   }
}

final class CacheLine_7_10
{
   public static int $built = 0;
   public int $price = 5;


   public function __wakeup (): void
   {
      self::$built++;
   }
}

/** Its next node is made when it is read: a walk of its properties never ends. */
final class CachePage_7_10
{
   public int $number = 0;
   private null|CachePage_7_10 $Made = null;
   public CachePage_7_10 $Next {
      get => $this->Made ??= new CachePage_7_10;
   }


   /** @return array<string,int> */
   public function __serialize (): array
   {
      return ['number' => $this->number];
   }

   /** @param array<string,int> $data */
   public function __unserialize (array $data): void
   {
      $this->number = $data['number'];
   }
}

/** Its nodes refer to the list that holds them. */
final class CacheTree_7_10
{
   /** @var array<int,array<string,mixed>> */
   public array $nodes = [];


   /** @return array<string,mixed> */
   public function __serialize (): array
   {
      return get_object_vars($this);
   }

   /** @param array<string,mixed> $data */
   public function __unserialize (array $data): void
   {
      $this->nodes = $data['nodes'];
   }
}


return new Test(
   description: 'Cache: a class that was not declared is a miss wherever it is, and no value is walked to tell',
   test: function () {
      $dir = sys_get_temp_dir() . '/bootgly-cache-nested-' . uniqid('', true);
      $open = static fn (array $classes): Cache => new Cache(
         ['driver' => 'file', 'path' => $dir, 'prefix' => 'n:', 'classes' => $classes]
      );
      $Cache = $open([
         CacheCart_7_10::class, CachePage_7_10::class, CacheTree_7_10::class,
         ArrayObject::class, SplObjectStorage::class, SplDoublyLinkedList::class,
      ]);
      $Whole = $open([
         CacheCart_7_10::class, CacheLine_7_10::class, ArrayObject::class, SplObjectStorage::class,
         SplDoublyLinkedList::class,
      ]);
      $decode = static fn (string $bytes): mixed => (fn (): mixed => $this->decode($bytes))->call($Cache->Driver);

      try {
         // # Where a placeholder would hide
         $Line = new CacheLine_7_10;
         $Storage = new SplObjectStorage;
         $Storage[new CacheCart_7_10] = $Line;
         $Keys = new SplObjectStorage;
         $Keys[$Line] = null;
         $List = new SplDoublyLinkedList;
         $List[] = $Line;
         $values = [
            'a private property' => new CacheCart_7_10([$Line]),
            'a protected property' => new CacheCart_7_10(null, $Line),
            'a private property, some levels down' => ['a' => [new CacheCart_7_10(new CacheCart_7_10($Line))]],
            'an ArrayObject' => new ArrayObject([$Line]),
            'the data of an SplObjectStorage' => $Storage,
            'the objects of an SplObjectStorage' => $Keys,
            'an SplDoublyLinkedList' => $List,
         ];
         $wrong = [];
         foreach ($values as $place => $value) {
            $Whole->store('value', $value);
            CacheLine_7_10::$built = 0;
            $refused = [$Cache->check('value'), $Cache->fetch('value')];
            $built = CacheLine_7_10::$built;
            if ($refused !== [false, null] || $built !== 0 || serialize($Whole->fetch('value')) !== serialize($value)) {
               $wrong[] = $place;
            }
         }
         yield assert(
            assertion: $wrong === [],
            description: 'An undeclared class is a miss, and a hit once declared, inside: ' . json_encode($wrong)
         );

         // ! Few bytes, with text that is not one before it
         $None = $open([]);
         $few = [];
         foreach ([['INFO: O:1', 'TODO: O:2'], ['INFO: O:1'], ['a;O:b'], ['O:'], ['O:' => $Line]] as $texts) {
            $Whole->store('value', [...$texts, $Line, 'INFO: O:3']);
            $few[] = [$None->fetch('value'), $Whole->fetch('value') == [...$texts, $Line, 'INFO: O:3']];
         }
         yield assert(
            assertion: $few === array_fill(0, 5, [null, true]),
            description: 'An undeclared class after a short text is a miss too: ' . json_encode($few)
         );

         // ! The bodies that `Serializable` classes read: PHP writes none any more
         $body = static function (string $class, string $body): string {
            $length = strlen($class);
            $size = strlen($body);

            return "C:{$length}:\"{$class}\":{$size}:{{$body}}";
         };
         $line = CacheLine_7_10::class;
         $size = strlen($line);
         yield assert(
            assertion: $decode($body('ArrayObject', 'x:i:0;a:1:{i:0;i:7;};m:a:0:{}')) == new ArrayObject([7])
               && $decode($body('ArrayObject', "x:i:0;a:1:{i:0;O:{$size}:\"{$line}\":0:{}};m:a:0:{}")) === false
               && $decode($body('ArrayObject', "x:i:0;a:1:{i:0;s:18:\"see O:3:\"Foo\" E:3:\";};m:a:0:{}"))
                  == new ArrayObject(['see O:3:"Foo" E:3:'])
               && $decode($body($line, 'text')) === false
               && $decode('a:1:{i:0;' . $body($line, 'text') . '}') === false,
            description: 'The body of a `Serializable` class is judged too'
         );

         // # What a declared class beside it does while it wakes up never runs
         $Half = $open([CacheLine_7_10::class]);
         $Whole->store('value', [$Line, new CacheCart_7_10]);
         CacheLine_7_10::$built = 0;
         yield assert(
            assertion: $Half->fetch('value') === null && CacheLine_7_10::$built === 0,
            description: 'Nothing of a refused record is built'
         );

         // # Values whose walk has no end, beside text that reads like an object
         $text = 'O:1:"x"';
         $Tree = new CacheTree_7_10;
         $Tree->nodes = [['name' => 'a', 'siblings' => null]];
         $Tree->nodes[0]['siblings'] = &$Tree->nodes;
         $Cache->store('tree', ['tree' => $Tree, 'note' => $text]);
         $Cache->store('page', ['page' => new CachePage_7_10, 'note' => $text]);
         // ! A walk with no end would hold the run: it is stopped by time
         $timer = function_exists('pcntl_alarm') && function_exists('pcntl_async_signals');
         if ($timer) {
            $signals = pcntl_async_signals(true);
            $handler = pcntl_signal_get_handler(SIGALRM);
            pcntl_signal(SIGALRM, static fn (): never => throw new RuntimeException('It does not end.'));
            pcntl_alarm(5);
         }
         try {
            $answers = [
               'a list inside itself' => $decode('a:2:{i:0;a:1:{i:0;R:1;}i:1;s:7:"O:1:"x"";}')[1] ?? null,
               'with a sibling' => $decode('a:2:{i:0;a:2:{i:0;R:1;i:1;a:1:{i:0;i:1;}}i:1;s:7:"O:1:"x"";}')[1] ?? null,
               'nodes that refer to their list' => $Cache->fetch('tree')['note'] ?? null,
               'a property made when it is read' => $Cache->fetch('page')['note'] ?? null,
            ];
            $refused = $decode('a:2:{i:1;O:1:"x":0:{}i:0;a:2:{i:0;R:1;i:1;a:1:{i:0;i:1;}}}');
         }
         catch (RuntimeException $Exception) {
            $answers = [$Exception->getMessage()];
            $refused = null;
         }
         finally {
            if ($timer) {
               pcntl_alarm(0);
               pcntl_signal(SIGALRM, $handler);
               pcntl_async_signals($signals);
            }
         }
         yield assert(
            assertion: array_unique(array_values($answers)) === [$text] && count($answers) === 4 && $refused === false,
            description: 'A value that loops is read once, and a refused class in one is a miss: ' . json_encode($answers)
         );

         // # Text is never a class, however it looks
         $texts = [
            'short' => ['a' => 'x;O:3:"Foo":0:{}', 'b' => ';C:3:"Foo":0:{}'],
            'long' => ['a' => str_repeat('x;O:3:"Foo":0:{}', 1_000), 'b' => 1],
            'a long list' => array_fill(0, 1_000, 'x;O:3:"Foo":0:{}'),
         ];
         $wrong = [];
         foreach ($texts as $case => $value) {
            $Cache->store('text', $value);
            if ($Cache->fetch('text') !== $value) {
               $wrong[] = $case;
            }
         }
         // ! And beside a class that is none
         $Whole->store('text', ['a' => $texts['long'], 'b' => $Line]);
         yield assert(
            assertion: $wrong === [] && $Cache->fetch('text') === null && $Whole->fetch('text') == ['a' => $texts['long'], 'b' => $Line],
            description: 'Text that reads like an object is a plain hit: ' . json_encode($wrong)
         );

         // # A thousand declared classes cost what two do, whatever a record names
         $two = [CacheCart_7_10::class, CacheLine_7_10::class];
         $others = [];
         for ($number = 0; $number < 1_000; $number++) {
            $others[] = "App\\Models\\Model{$number}";
         }
         $size = strlen(CacheCart_7_10::class);
         $names = [CacheCart_7_10::class, CacheLine_7_10::class, 'cacheCART_7_10', 'CACHELINE_7_10'];
         $rows = '';
         foreach ($names as $place => $name) {
            $rows .= "i:{$place};O:{$size}:\"{$name}\":0:{}";
         }
         // ! The first byte is no token: PHP gives up there, and only the names are read
         $bytes = '?;' . str_repeat($rows, 5_000);
         $spent = [];
         $built = [];
         foreach ([$two, [...$others, ...$two]] as $classes) {
            $Driver = $open($classes)->Driver;
            $best = INF;
            // ! The best of some: another process may take the CPU meanwhile
            for ($run = 0; $run < 5; $run++) {
               $start = hrtime(true);
               $refused = (fn (): mixed => $this->decode($bytes))->call($Driver);
               $best = min($best, hrtime(true) - $start);
            }
            $spent[] = $best;
            $built[] = [
               $refused,
               array_map(get_class(...), (fn (): mixed => $this->decode("a:4:{{$rows}}"))->call($Driver) ?: [])
            ];
         }
         yield assert(
            assertion: $built === array_fill(0, 2, [false, [...$two, ...$two]]),
            description: 'A declared class is a hit in any case, among few or many: ' . json_encode($built)
         );
         yield assert(
            assertion: $spent[1] < $spent[0] * 10,
            description: '20,000 names are looked up among 1,002 classes as among two: ' . json_encode($spent)
         );

         // # The nesting has a limit, with classes and without them
         $nest = static function (int $levels, string $core): string {
            return str_repeat('a:1:{i:0;', $levels) . $core . str_repeat('}', $levels);
         };
         $size = strlen(ArrayObject::class);
         $object = "O:{$size}:\"ArrayObject\":4:{i:0;i:0;i:1;a:0:{}i:2;a:0:{}i:3;N;}";
         yield assert(
            assertion: is_array($decode($nest(250, 'i:1;'))) && $decode($nest(300, 'i:1;')) === false
               && is_array($decode($nest(200, $object))) && $decode($nest(300, $object)) === false,
            description: 'A value nested past 256 levels is a miss'
         );
      }
      finally {
         $Cache->clear();
         foreach (array_reverse(glob("{$dir}/*") ?: []) as $path) {
            @rmdir($path);
         }
         @unlink("{$dir}/.cache.lock");
         @rmdir($dir);
      }
   }
);
