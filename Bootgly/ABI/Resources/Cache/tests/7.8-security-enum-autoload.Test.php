<?php


use Bootgly\ABI\Data\Serialized;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;


enum CacheSuit_7_8
{
   case Hearts;
}

enum CacheOther_7_8
{
   case One;
}


return new Test(
   description: 'Cache: an enum a stored record names never reaches the autoloader unless it is declared',
   test: function () {
      $enum = CacheSuit_7_8::class;
      $loaded = serialize(['suit' => CacheSuit_7_8::Hearts]);
      $unknown = 'a:1:{s:4:"suit";E:20:"App\Planted_7_8:Case";}';
      $dir = sys_get_temp_dir() . '/bootgly-cache-enum-' . uniqid('', true);
      $segment = random_int(0x20000000, 0x6fffffff);

      // ? A string the walk cannot measure, before the enum
      $escaped = 'a:2:{i:0;S:3:"a\62c";i:1;E:20:"App\Planted_7_8:Case";}';

      // ! Only what the records name: the framework loads classes of its own here
      $seen = [];
      $record = static function (string $class) use (&$seen, $enum): void {
         if ($class === $enum || str_starts_with($class, 'App\\')) {
            $seen[] = $class;
         }
      };
      $Shared = null;
      spl_autoload_register($record, prepend: true);

      try {
         // # Drivers of the stores that existed before: only the autoload stops
         $File = new Cache(['driver' => 'file', 'path' => $dir, 'prefix' => 'e:']);
         $decode = fn (string $bytes): mixed => $this->decode($bytes);
         $File->store('loaded', CacheSuit_7_8::Hearts);
         $seen = [];
         yield assert(
            assertion: $File->fetch('loaded') === CacheSuit_7_8::Hearts
               && $decode->call($File->Driver, $loaded) === ['suit' => CacheSuit_7_8::Hearts]
               && $decode->call($File->Driver, $unknown) === false
               && $decode->call($File->Driver, $escaped) === false
               && $seen === [],
            description: 'File: a loaded enum still decodes; an unknown one is a miss the autoloader never saw: '
               . json_encode($seen)
         );
         $text = ['text' => 'E:20:"App\Planted_7_8:Case";'];
         $File->store('text', $text);
         yield assert(
            assertion: $File->fetch('text') === $text && $seen === [],
            description: 'File: text that looks like an enum is a plain hit'
         );
         $Declared = new Cache(['driver' => 'file', 'path' => $dir, 'prefix' => 'e:', 'classes' => ['App\Planted_7_8']]);
         $decode->call($Declared->Driver, $unknown);
         yield assert(
            assertion: $seen === ['App\Planted_7_8'],
            description: 'File: an enum the application declared is autoloaded as before'
         );

         // # A value never stops being a hit for what its text looks like
         $limit = (string) ini_get('pcre.backtrack_limit');
         $long = ['note' => 'NOTE: ;E:1:"', 'list' => range(1, 300_000)];
         $File->store('long', $long);
         ini_set('pcre.backtrack_limit', '10');
         try {
            $read = $File->fetch('long') === $long && $File->check('long');
         }
         finally {
            ini_set('pcre.backtrack_limit', $limit);
         }
         yield assert(
            assertion: $read,
            description: 'File: a long list beside a text that looks like an enum is a hit, whatever the PCRE limits are'
         );

         // # Every enum of a record is judged, not the first one alone
         $first = serialize(CacheSuit_7_8::Hearts);
         $other = serialize(CacheOther_7_8::One);
         $second = "a:2:{i:0;{$first}i:1;E:20:\"App\Planted_7_8:Case\";}";
         $many = 'a:9:{' . implode('', array_map(static fn (int $index): string => "i:{$index};{$first}", range(0, 7)))
            . 'i:8;E:20:"App\Planted_7_8:Case";}';
         $Judge = new Cache(['driver' => 'file', 'path' => $dir, 'prefix' => 'e:', 'classes' => [$enum]]);
         $seen = [];
         yield assert(
            assertion: $decode->call($Judge->Driver, $second) === false
               && $decode->call($Judge->Driver, $many) === false
               && $seen === [],
            description: 'File: one after an enum that was declared is a miss too: ' . json_encode($seen)
         );

         // # Beside a long text, that is stepped over
         $text = str_repeat('NOTE: ;E:1:"', 1_000);
         $size = strlen($text);
         $beside = static fn (string $token): string => "a:2:{i:0;s:{$size}:\"{$text}\";i:1;{$token}}";
         $seen = [];
         yield assert(
            assertion: $decode->call($Judge->Driver, $beside('E:20:"App\Planted_7_8:Case";')) === false
               && $decode->call($Judge->Driver, $beside('O:13:"App\Planted_7":0:{}')) === false
               && $decode->call($Judge->Driver, $beside($first)) === [$text, CacheSuit_7_8::Hearts]
               && $decode->call($Judge->Driver, $beside('i:7;')) === [$text, 7]
               && $seen === [],
            description: 'File: what a long text hides is judged: ' . json_encode($seen)
         );

         // # A scan that PCRE gives up proves nothing
         $Compiled = new ReflectionProperty(Serialized::class, 'compiled');
         $compiled = $Compiled->getValue();
         $limit = (string) ini_get('pcre.backtrack_limit');
         ini_set('pcre.backtrack_limit', '1');
         $Compiled->setValue(null, false);
         try {
            $failed = Serialized::guess($second, Serialized::ENUMS);
            $answers = [$decode->call($Judge->Driver, $second), $decode->call($Judge->Driver, $many)];
         }
         finally {
            $Compiled->setValue(null, $compiled);
            ini_set('pcre.backtrack_limit', $limit);
         }
         yield assert(
            assertion: $failed === null && $answers === [false, false] && $seen === [],
            description: 'File: a planted enum is a miss when PCRE stops halfway: ' . json_encode([$failed, $answers, $seen])
         );

         // # An enum written as an object
         $Suits = new Cache(['driver' => 'file', 'path' => $dir, 'prefix' => 'e:', 'classes' => [$enum]]);
         $size = strlen($enum);
         yield assert(
            assertion: $decode->call($Suits->Driver, "O:{$size}:\"{$enum}\":0:{}") === false
               && $decode->call($Suits->Driver, "a:1:{i:0;O:{$size}:\"{$enum}\":0:{}}") === false
               // ! Nor one that is only loaded
               && $decode->call($File->Driver, "a:1:{i:0;O:{$size}:\"{$enum}\":0:{}}") === false,
            description: 'File: an object token that names a declared enum is a miss, not an Error'
         );

         // # The shared segment: the allow-list decides, loaded or not
         if (extension_loaded('shmop') === false || extension_loaded('sysvsem') === false) {
            yield (new Assertion(description: 'Shared: ext-shmop or ext-sysvsem is absent'))->skip();

            return;
         }
         $config = ['driver' => 'shared', 'segment' => $segment, 'size' => 65_536, 'prefix' => 'e:'];
         $Shared = new Cache($config);
         // ! PHP folds the case of a class name, and so does the allow-list
         $Named = new Cache($config + ['classes' => [strtoupper($enum)]]);
         $Shared->store('text', $text);
         $Shared->store('loaded', CacheSuit_7_8::Hearts);

         $Raw = new Segment(shmop_open($segment, 'w', 0, 0));
         $planted = $Raw->open()
            && $Raw->write('e:planted', 2, '', $unknown, 0, null)
            && $Raw->write('e:escaped', 2, '', $escaped, 0, null)
            && $Raw->write('e:control', 2, '', serialize(['suit' => 'none']), 0, null);
         $seen = [];
         $answers = [
            $Shared->fetch('planted'),
            $Shared->check('planted'),
            $Shared->fetch('loaded'),
            $Shared->fetch('escaped'),
         ];

         yield assert(
            assertion: $planted
               && $Shared->fetch('control') === ['suit' => 'none']
               && $answers === [null, false, null, null]
               && $Shared->fetch('text') === $text
               && $seen === [],
            description: 'Shared: a planted enum record is a miss the autoloader never saw, and an undeclared one too: '
               . json_encode([$planted, $answers, $seen])
         );
         $seen = [];
         yield assert(
            assertion: $decode->call($Named->Driver, $second) === false
               && $decode->call($Named->Driver, $many) === false
               && $decode->call($Named->Driver, "a:2:{i:0;{$first}i:1;{$other}}") === false
               && $decode->call($Named->Driver, "a:2:{i:0;{$first}i:1;{$first}}") === [CacheSuit_7_8::Hearts, CacheSuit_7_8::Hearts]
               && $seen === [],
            description: 'Shared: one after an enum that was declared is a miss, loaded or not: ' . json_encode($seen)
         );
         yield assert(
            assertion: $Named->fetch('loaded') === CacheSuit_7_8::Hearts,
            description: 'Shared: an enum named in `classes` round-trips'
         );
      }
      finally {
         spl_autoload_unregister($record);
         if ($Shared !== null && $Shared->Driver instanceof Shared) {
            $Shared->Driver->destroy();
         }
         if (isset($File)) {
            $File->clear();
         }
         foreach (array_reverse(glob("{$dir}/*") ?: []) as $path) {
            @rmdir($path);
         }
         @unlink("{$dir}/.cache.lock");
         @rmdir($dir);
      }
   }
);
