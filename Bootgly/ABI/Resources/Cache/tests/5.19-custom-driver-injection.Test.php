<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache;


use function assert;
use function bin2hex;
use function in_array;
use function ini_get;
use function ini_set;
use function is_dir;
use function is_int;
use function print_r;
use function random_bytes;
use function str_contains;
use function sys_get_temp_dir;
use InvalidArgumentException;
use ReflectionProperty;
use SensitiveParameterValue;
use stdClass;

use Bootgly\ABI\Context;
use Bootgly\ABI\Data\Registry;
use Bootgly\ABI\Events\Emission;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Atomic;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers\Memory;
use Bootgly\ABI\Resources\Cache\Events;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;


return new Test(
   description: 'Cache: optional injected Driver bypasses registry resolution, shares Config (refusing separate config), and routes all operations and events',
   test: function () {
      $buildDriver = static function (Config $Config, bool $atomic = true): Driver {
         if ($atomic === false) {
            return new class ($Config) extends Driver {
               public function fetch (string $key): mixed
               {
                  return null;
               }

               /** @param array<int,string> $tags */
               public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
               {
                  return true;
               }

               public function delete (string $key): bool
               {
                  return true;
               }

               public function clear (): bool
               {
                  return true;
               }

               public function check (string $key): bool
               {
                  return false;
               }

               public function increment (string $key, int $by = 1, int $TTL = 0): int
               {
                  return $by;
               }

               public function remain (string $key): int
               {
                  return -2;
               }

               public function invalidate (string $tag): bool
               {
                  return true;
               }

               public function purge (): int
               {
                  return 0;
               }
            };
         }

         return new class ($Config) extends Driver implements Atomic {
            /** @var array<int,array{0:string,1:string,2:int}> */
            public array $calls = [];
            /** @var array<string,array{e:int,v:mixed}> */
            private array $entries = [];
            /** @var array<string,array<int,string>> */
            private array $tags = [];


            public function fetch (string $key): mixed
            {
               $this->calls[] = ['fetch', $key, 0];
               if (isset($this->entries[$key]) === false) {
                  return null;
               }
               $record = $this->entries[$key];
               if ($record['e'] !== 0 && $record['e'] <= $this->Config->Clock->time) {
                  unset($this->entries[$key]);

                  return null;
               }

               return $record['v'];
            }

            /** @param array<int,string> $tags */
            public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
            {
               $this->calls[] = ['store', $key, $TTL];
               $now = $this->Config->Clock->time;
               $this->entries[$key] = ['e' => $TTL > 0 ? $now + $TTL : 0, 'v' => $value];
               foreach ($tags as $tag) {
                  $this->tags[$tag] ??= [];
                  if (in_array($key, $this->tags[$tag], true) === false) {
                     $this->tags[$tag][] = $key;
                  }
               }

               return true;
            }

            /** @param array<int,string> $tags */
            public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
            {
               $this->calls[] = ['create', $key, $TTL];
               $now = $this->Config->Clock->time;
               if (isset($this->entries[$key]) === true) {
                  $expiry = $this->entries[$key]['e'];
                  if ($expiry === 0 || $expiry > $now) {
                     return false;
                  }
                  unset($this->entries[$key]);
               }
               $this->entries[$key] = ['e' => $TTL > 0 ? $now + $TTL : 0, 'v' => $value];
               foreach ($tags as $tag) {
                  $this->tags[$tag] ??= [];
                  if (in_array($key, $this->tags[$tag], true) === false) {
                     $this->tags[$tag][] = $key;
                  }
               }

               return true;
            }

            /** @param array<int,string> $tags */
            public function swap (
               string $key,
               mixed $expected,
               mixed $value,
               int $TTL = 0,
               array $tags = [],
            ): bool
            {
               $this->calls[] = ['swap', $key, $TTL];
               $now = $this->Config->Clock->time;
               if (isset($this->entries[$key]) === false) {
                  return false;
               }
               $record = $this->entries[$key];
               if ($record['e'] !== 0 && $record['e'] <= $now) {
                  unset($this->entries[$key]);

                  return false;
               }
               if ($record['v'] !== $expected) {
                  return false;
               }
               $this->entries[$key] = ['e' => $TTL > 0 ? $now + $TTL : 0, 'v' => $value];
               foreach ($tags as $tag) {
                  $this->tags[$tag] ??= [];
                  if (in_array($key, $this->tags[$tag], true) === false) {
                     $this->tags[$tag][] = $key;
                  }
               }

               return true;
            }

            public function evict (string $key, mixed $expected): bool
            {
               $this->calls[] = ['evict', $key, 0];
               $now = $this->Config->Clock->time;
               if (isset($this->entries[$key]) === false) {
                  return false;
               }
               $record = $this->entries[$key];
               if ($record['e'] !== 0 && $record['e'] <= $now) {
                  unset($this->entries[$key]);

                  return false;
               }
               if ($record['v'] !== $expected) {
                  return false;
               }
               unset($this->entries[$key]);

               return true;
            }

            public function renew (string $key, int $TTL = 0): bool
            {
               $this->calls[] = ['renew', $key, $TTL];
               $now = $this->Config->Clock->time;
               if (isset($this->entries[$key]) === false) {
                  return false;
               }
               $expiry = $this->entries[$key]['e'];
               if ($expiry !== 0 && $expiry <= $now) {
                  unset($this->entries[$key]);

                  return false;
               }
               $this->entries[$key]['e'] = $TTL > 0 ? $now + $TTL : 0;

               return true;
            }

            public function delete (string $key): bool
            {
               $this->calls[] = ['delete', $key, 0];
               unset($this->entries[$key]);

               return true;
            }

            public function clear (): bool
            {
               $this->calls[] = ['clear', '', 0];
               $this->entries = [];
               $this->tags = [];

               return true;
            }

            public function check (string $key): bool
            {
               $this->calls[] = ['check', $key, 0];
               if (isset($this->entries[$key]) === false) {
                  return false;
               }
               $expiry = $this->entries[$key]['e'];
               if ($expiry !== 0 && $expiry <= $this->Config->Clock->time) {
                  unset($this->entries[$key]);

                  return false;
               }

               return true;
            }

            public function increment (string $key, int $by = 1, int $TTL = 0): int
            {
               $this->calls[] = ['increment', $key, $TTL];
               $now = $this->Config->Clock->time;
               $base = 0;
               $expiry = 0;
               $live = false;
               if (isset($this->entries[$key]) === true) {
                  $record = $this->entries[$key];
                  if ($record['e'] === 0 || $record['e'] > $now) {
                     if (is_int($record['v']) === true) {
                        $base = $record['v'];
                     }
                     $expiry = $record['e'];
                     $live = true;
                  }
               }
               $value = $base + $by;
               if ($TTL > 0 && $live === false) {
                  $expiry = $now + $TTL;
               }
               $this->entries[$key] = ['e' => $expiry, 'v' => $value];

               return $value;
            }

            public function remain (string $key): int
            {
               $this->calls[] = ['remain', $key, 0];
               if (isset($this->entries[$key]) === false) {
                  return -2;
               }
               $expiry = $this->entries[$key]['e'];
               if ($expiry === 0) {
                  return -1;
               }
               if ($expiry <= $this->Config->Clock->time) {
                  return -2;
               }

               return $expiry - $this->Config->Clock->time;
            }

            public function invalidate (string $tag): bool
            {
               $this->calls[] = ['invalidate', $tag, 0];
               if (isset($this->tags[$tag]) === true) {
                  foreach ($this->tags[$tag] as $key) {
                     unset($this->entries[$key]);
                  }
                  unset($this->tags[$tag]);
               }

               return true;
            }

            public function purge (): int
            {
               $this->calls[] = ['purge', '', 0];
               $now = $this->Config->Clock->time;
               $removed = 0;
               foreach ($this->entries as $key => $record) {
                  if ($record['e'] !== 0 && $record['e'] <= $now) {
                     unset($this->entries[$key]);
                     $removed++;
                  }
               }

               return $removed;
            }
         };
      };

      $RegistryItems = new ReflectionProperty(Registry::class, 'items');

      // # 1. new Cache(Driver: $CustomDriver) inherits $CustomDriver->Config and skips registry/storage
      $Clock = new Clock(1_700_000_000);
      $tmp = sys_get_temp_dir();
      $suffix = bin2hex(random_bytes(4));
      $untouched = "{$tmp}/bootgly-cache-injected-never-created-{$suffix}";
      $DriverConfig = new Config([
         'driver' => 'unregistered-custom',
         'prefix' => 'custom:',
         'TTL' => 45,
         'classes' => [stdClass::class],
         'clock' => $Clock,
         'path' => $untouched,
      ]);
      $CustomDriver = $buildDriver($DriverConfig);

      // @ Even while a project context is mounted, empty $config inherits $CustomDriver->Config directly
      //   (both custom prefix and explicit empty prefix stay intact without Context::qualify())
      $EmptyPrefixConfig = new Config(['prefix' => '', 'TTL' => 20, 'path' => $untouched]);
      $EmptyPrefixDriver = $buildDriver($EmptyPrefixConfig);
      $previousProject = Context::$project;
      $previousRoot = Context::$root;
      try {
         Context::bind('Demo~Injected');
         $Cache = new Cache(Driver: $CustomDriver);
         $PositionalCache = new Cache([], $CustomDriver);
         $EmptyPrefixCache = new Cache(Driver: $EmptyPrefixDriver);
      }
      finally {
         Context::bind($previousProject, $previousRoot);
      }

      yield assert(
         assertion: $Cache->Driver === $CustomDriver
            && $Cache->Driver instanceof Atomic
            && $Cache->Config === $DriverConfig
            && $Cache->Drivers->Config === $DriverConfig
            && $RegistryItems->getValue($Cache->Drivers) === []
            && $PositionalCache->Driver === $CustomDriver
            && $PositionalCache->Config === $DriverConfig
            && $RegistryItems->getValue($PositionalCache->Drivers) === []
            && $EmptyPrefixCache->Config === $EmptyPrefixConfig
            && $EmptyPrefixCache->Config->prefix === ''
            && $EmptyPrefixCache->Config->driver === 'file'
            && $RegistryItems->getValue($EmptyPrefixCache->Drivers) === []
            && $Cache->Config->prefix === 'custom:'
            && $Cache->Config->TTL === 45
            && $Cache->Config->Clock === $Clock
            && $Cache->Config->classes === [stdClass::class]
            && is_dir($untouched) === false,
         description: 'new Cache(Driver: $CustomDriver) and new Cache([], $CustomDriver) inherit $Driver->Config intact without populating Drivers registry (even for default file driver)'
      );

      // @ Route every facade operation through the injected driver with inherited prefix and TTL
      $stored = $Cache->store('k', 'v');
      $fetched = $Cache->fetch('k');
      $checked = $Cache->check('k');
      $remained = $Cache->remain('k');
      $createdDup = $Cache->create('k', 'v2');
      $createdNew = $Cache->create('fresh', 'a');
      $swappedBad = $Cache->swap('fresh', 'wrong', 'b');
      $swappedOk = $Cache->swap('fresh', 'a', 'b', 90);
      $Clock->advance(20);
      $renewed = $Cache->renew('fresh');
      $renewedRemain = $Cache->remain('fresh');
      $evictedBad = $Cache->evict('fresh', 'wrong');
      $evictedOk = $Cache->evict('fresh', 'b');
      $deleted = $Cache->delete('k');
      $inc1 = $Cache->increment('hits');
      $inc2 = $Cache->increment('hits', 4);
      $dec = $Cache->decrement('hits', 2);
      $freshDec = $Cache->decrement('fresh-counter', 3);
      $freshDecRemain = $Cache->remain('fresh-counter');
      $Cache->store('p1', 'x', tags: ['posts']);
      $Cache->store('p2', 'y', tags: ['posts']);
      $invalidated = $Cache->invalidate('posts');
      $afterInvalidate = [$Cache->check('p1'), $Cache->check('p2')];
      $Cache->store('short', 'z', 10);
      $Clock->advance(15);
      $purged = $Cache->purge();
      $computations = 0;
      $resolved1 = $Cache->resolve('comp', 0, static function () use (&$computations): string {
         $computations++;

         return 'computed';
      });
      $resolved2 = $Cache->resolve('comp', 0, static function () use (&$computations): string {
         $computations++;

         return 'recomputed';
      });
      $cleared = $Cache->clear();
      $afterClear = $Cache->check('comp');

      $recorded = $CustomDriver->calls ?? [];
      yield assert(
         assertion: $stored === true
            && $fetched === 'v'
            && $checked === true
            && $remained === 45
            && $createdDup === false
            && $createdNew === true
            && $swappedBad === false
            && $swappedOk === true
            && $renewed === true
            && $renewedRemain === 45
            && $evictedBad === false
            && $evictedOk === true
            && $Cache->fetch('fresh') === null
            && $deleted === true
            && $Cache->check('k') === false
            && $inc1 === 1
            && $inc2 === 5
            && $dec === 3
            && $freshDec === -3
            && $freshDecRemain === 45
            && $invalidated === true
            && $afterInvalidate === [false, false]
            && $purged >= 1
            && $resolved1 === 'computed'
            && $resolved2 === 'computed'
            && $computations === 1
            && $cleared === true
            && $afterClear === false
            && in_array(['store', 'custom:k', 45], $recorded, true)
            && in_array(['create', 'custom:fresh', 45], $recorded, true)
            && in_array(['swap', 'custom:fresh', 90], $recorded, true)
            && in_array(['renew', 'custom:fresh', 45], $recorded, true)
            && in_array(['evict', 'custom:fresh', 0], $recorded, true)
            && in_array(['delete', 'custom:k', 0], $recorded, true)
            && in_array(['increment', 'custom:hits', 45], $recorded, true)
            && in_array(['increment', 'custom:fresh-counter', 45], $recorded, true)
            && in_array(['invalidate', 'posts', 0], $recorded, true)
            && in_array(['purge', '', 0], $recorded, true)
            && in_array(['clear', '', 0], $recorded, true)
            && in_array(['store', 'custom:comp', 45], $recorded, true),
         description: 'All 15 Cache facade operations route through the injected custom Driver with inherited prefix and TTL'
      );

      // # 2. Passing the exact $Driver->Config instance alongside $Driver succeeds and skips registry resolution
      $SharedConfigDriver = $buildDriver($DriverConfig);
      $SameConfigCache = new Cache($DriverConfig, $SharedConfigDriver);
      $SameConfigCache->store('entry', 'ok');
      $MemoryNamedConfig = new Config(['driver' => 'memory', 'prefix' => 'mem-custom:', 'TTL' => 25]);
      $MemoryNamedDriver = $buildDriver($MemoryNamedConfig);
      $MemoryNamedCache = new Cache($MemoryNamedConfig, $MemoryNamedDriver);

      yield assert(
         assertion: $SameConfigCache->Config === $DriverConfig
            && $SameConfigCache->Driver === $SharedConfigDriver
            && $SameConfigCache->Drivers->Config === $DriverConfig
            && $RegistryItems->getValue($SameConfigCache->Drivers) === []
            && $SameConfigCache->fetch('entry') === 'ok'
            && $SameConfigCache->remain('entry') === 45
            && in_array(['store', 'custom:entry', 45], $SharedConfigDriver->calls ?? [], true)
            && $MemoryNamedCache->Driver === $MemoryNamedDriver
            && $MemoryNamedCache->Driver instanceof Memory === false
            && $RegistryItems->getValue($MemoryNamedCache->Drivers) === [],
         description: 'new Cache($Driver->Config, $Driver) succeeds with identical Config and never resolves registered or unregistered drivers'
      );

      // # 3. Separate $config alongside $Driver is refused to prevent prefix/allow-list split-brain
      $refused = [];
      $secretToken = bin2hex(random_bytes(8));
      $secretProbe = "super-secret-redis-pass-{$secretToken}";
      $secretRedacted = false;
      $conflicts = [
         'array override' => ['prefix' => 'override:', 'TTL' => 30, 'driver' => 'unregistered-custom'],
         'partial TTL array' => ['TTL' => 30],
         'classes array' => ['classes' => []],
         'distinct Config' => new Config(['driver' => 'unregistered-custom', 'prefix' => 'custom:', 'TTL' => 45]),
         'cloned Config' => clone $DriverConfig,
         'secret array' => ['password' => $secretProbe],
      ];
      $previousIgnoreArgs = ini_get('zend.exception_ignore_args');
      $previousParamMaxLen = ini_get('zend.exception_string_param_max_len');
      ini_set('zend.exception_ignore_args', '0');
      ini_set('zend.exception_string_param_max_len', '1000000');
      try {
         foreach ($conflicts as $label => $conflict) {
            try {
               new Cache($conflict, $SharedConfigDriver);
               $refused[$label] = false;
            }
            catch (InvalidArgumentException $Exception) {
               $refused[$label] = str_contains($Exception->getMessage(), 'separate config');
               if ($label === 'secret array') {
                  $args = $Exception->getTrace()[0]['args'] ?? [];
                  $secretRedacted = ($args[0] ?? null) instanceof SensitiveParameterValue
                     && str_contains(print_r($args, true), $secretProbe) === false
                     && str_contains($Exception->getMessage(), $secretProbe) === false;
               }
            }
         }
      }
      finally {
         if ($previousIgnoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $previousIgnoreArgs);
         }
         if ($previousParamMaxLen !== false) {
            ini_set('zend.exception_string_param_max_len', $previousParamMaxLen);
         }
      }
      $negativeRefused = false;
      try {
         $SameConfigCache->store('bad', 'x', -1);
      }
      catch (InvalidArgumentException) {
         $negativeRefused = true;
      }

      yield assert(
         assertion: $refused === [
            'array override' => true,
            'partial TTL array' => true,
            'classes array' => true,
            'distinct Config' => true,
            'cloned Config' => true,
            'secret array' => true,
         ]
            && $secretRedacted === true
            && $negativeRefused === true
            && $SharedConfigDriver->Config === $DriverConfig
            && $SharedConfigDriver->Config->prefix === 'custom:'
            && $SharedConfigDriver->Config->TTL === 45,
         description: 'Separate array or distinct/cloned Config alongside injected Driver is refused cleanly without leaking secrets or mutating $Driver->Config'
      );

      // # 4. Non-atomic custom Driver can also be injected and stays non-Atomic
      $NonAtomicDriver = $buildDriver(new Config(['driver' => 'custom-plain', 'prefix' => 'plain:']), atomic: false);
      $NonAtomicCache = new Cache(Driver: $NonAtomicDriver);

      yield assert(
         assertion: $NonAtomicCache->Driver === $NonAtomicDriver
            && $NonAtomicCache->Driver instanceof Atomic === false
            && $NonAtomicCache->create('k', 'v') === false
            && $NonAtomicCache->swap('k', 'a', 'b') === false
            && $NonAtomicCache->evict('k', 'a') === false,
         description: 'Non-atomic custom Driver injects cleanly and preserves Driver fail-closed defaults'
      );

      // # 5. Default path ($Driver = null) remains unchanged (array and Config)
      $DefaultMemory = new Cache(['driver' => 'memory', 'prefix' => 'mem:']);
      $DefaultMemory->store('a', 123);
      $PassedConfig = new Config(['driver' => 'memory', 'prefix' => 'cfg:']);
      $ConfigMemory = new Cache($PassedConfig);
      $ConfigMemory->store('b', 456);
      $unregisteredThrew = false;
      try {
         new Cache(['driver' => 'unregistered-custom']);
      }
      catch (InvalidArgumentException $Exception) {
         $unregisteredThrew = str_contains($Exception->getMessage(), 'Cache driver is not registered: unregistered-custom');
      }

      yield assert(
         assertion: $DefaultMemory->Driver instanceof Memory
            && $DefaultMemory->fetch('a') === 123
            && $ConfigMemory->Config === $PassedConfig
            && $ConfigMemory->Driver instanceof Memory
            && $ConfigMemory->fetch('b') === 456
            && $unregisteredThrew === true,
         description: 'Default registry path ($Driver = null) resolves built-in drivers from array or Config and rejects unregistered ones as before'
      );

      // # 6. Cache events (Hit, Miss, Evict) fire properly with an injected custom Driver
      $PreviousEmitter = Emitter::$Instance;
      try {
         Emitter::$Instance = new Emitter();
         $Emitter = Emitter::$Instance;

         $hits = [];
         $misses = [];
         $evicts = [];
         $Emitter->listen(Events::Hit, static function (Emission $Emission) use (&$hits): void {
            $hits[] = $Emission->payload;
         });
         $Emitter->listen(Events::Miss, static function (Emission $Emission) use (&$misses): void {
            $misses[] = $Emission->payload;
         });
         $Emitter->listen(Events::Evict, static function (Emission $Emission) use (&$evicts): void {
            $evicts[] = $Emission->payload;
         });

         $EventDriver = $buildDriver(new Config(['driver' => 'event-custom', 'prefix' => 'ev:']));
         $EventCache = new Cache(Driver: $EventDriver);
         $EventCache->store('k', 'v');
         $hitValue = $EventCache->fetch('k');
         $missValue = $EventCache->fetch('absent');
         $evicted = $EventCache->delete('k');

         yield assert(
            assertion: $hitValue === 'v'
               && $missValue === null
               && $evicted === true
               && $hits === [['k', 'v']]
               && $misses === [['absent']]
               && $evicts === [['k', true]],
            description: 'Cache Events::Hit, Events::Miss and Events::Evict fire with unprefixed keys on an injected Driver'
         );
      }
      finally {
         Emitter::$Instance = $PreviousEmitter;
      }
   }
);
