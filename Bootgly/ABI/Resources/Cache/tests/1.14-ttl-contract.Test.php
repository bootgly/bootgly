<?php


use function Bootgly\ABI\remove_recursively;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


// ! Every driver this host can run: Memory, File and Shared always, APCu with
//   apc.enable_cli, Redis when one answers (a REDIS_HOST that is set but does not
//   answer fails the case instead of skipping it); a driver not run is shown skipped
$host = getenv('REDIS_HOST');
// ? An empty REDIS_HOST (a CI cell without Redis) is unset
$host = $host === '' ? false : $host;
$port = getenv('REDIS_PORT') !== false ? (int) getenv('REDIS_PORT') : 6379;
$Probe = @fsockopen($host !== false ? $host : '127.0.0.1', $port, $errno, $error, 0.2);
$redis = is_resource($Probe);
if ($redis === true) {
   fclose($Probe);
}

return new Test(
   description: 'Cache: a negative TTL and a renew() to no expiry are refused; a huge TTL saturates at HORIZON (every driver)',
   test: function () use ($host, $port, $redis) {
      // ?
      if ($host !== false && $redis === false) {
         yield assert(
            assertion: false,
            description: "REDIS_HOST is set ({$host}:{$port}) but no Redis answers"
         );
         return;
      }

      $id = uniqid('', true);
      $directory = Temporaries::reserve('cache-ttl-contract');
      $configs = [
         'memory' => ['driver' => 'memory'],
         'file' => ['driver' => 'file', 'path' => "{$directory}/file"],
         'shared' => ['driver' => 'shared', 'segment' => random_int(10_000_000, 2_000_000_000)],
      ];
      $SQLite = null;
      if (extension_loaded('sqlite3')) {
         $SQLite = new SQLite3(':memory:');
         $SQLite->enableExceptions(true);
         $SQLite->exec(
            'CREATE TABLE "bootgly_cache" ('
            . '"key_hash" TEXT NOT NULL PRIMARY KEY,'
            . '"prefix" TEXT NOT NULL,'
            . '"payload" TEXT NOT NULL,'
            . '"tags" TEXT NOT NULL,'
            . '"expires_at" INTEGER NOT NULL,'
            . '"updated_at" INTEGER NOT NULL'
            . ')'
         );
         $sqliteRunner = static function (string $SQL, array $parameters = []) use ($SQLite): array {
            $Statement = $SQLite->prepare($SQL);
            foreach ($parameters as $index => $parameter) {
               $Statement->bindValue($index + 1, $parameter, is_int($parameter) ? SQLITE3_INTEGER : SQLITE3_TEXT);
            }
            $Result = $Statement->execute();
            $rows = [];
            if ($Result->numColumns() > 0) {
               while (($row = $Result->fetchArray(SQLITE3_ASSOC)) !== false) {
                  $rows[] = $row;
               }
            }
            $Result->finalize();
            $Statement->close();

            return ['rows' => $rows, 'affected' => $SQLite->changes()];
         };
         $configs['database'] = [
            'driver' => 'database',
            'dialect' => 'sqlite',
            'runner' => $sqliteRunner,
         ];
      }
      else {
         yield (new Assertion(description: 'database: not run here (ext-sqlite3)'))->skip();
      }
      if (extension_loaded('apcu') && apcu_enabled()) {
         $configs['apcu'] = ['driver' => 'apcu'];
      }
      else {
         yield (new Assertion(description: 'apcu: not run here (ext-apcu with apc.enable_cli=1)'))->skip();
      }
      if ($redis) {
         $configs['redis'] = ['driver' => 'redis', 'host' => $host !== false ? $host : '127.0.0.1', 'port' => $port];
      }
      else {
         yield (new Assertion(description: "redis: not run here (no REDIS_HOST, nothing at 127.0.0.1:{$port})"))->skip();
      }

      // @ HORIZON is the largest TTL every driver keeps as a deadline: APCu truncates a TTL to 32
      //   signed bits, so the pin holds on hosts that do not run the APCu leg
      yield assert(
         assertion: Cache::HORIZON === 2 ** 31 - 1,
         description: 'HORIZON is 2^31 - 1, the largest TTL APCu keeps (32 signed bits)'
      );

      try {
         foreach ($configs as $name => $config) {
            $Cache = new Cache([...$config, 'prefix' => "ttl-contract:{$id}:"]);
            $Defaulted = new Cache([...$config, 'prefix' => "ttl-contract:{$id}:default:", 'TTL' => 60]);
            // ! A driver without renew() of its own (APCu) fails every renewal closed
            $renews = (new ReflectionMethod($Cache->Driver, 'renew'))->getDeclaringClass()->getName() !== Driver::class;
            try {
               // @ A negative TTL is refused on every write, and writes nothing
               $refused = [];
               $calls = [
                  'store' => static fn () => $Cache->store('negative', 1, -5),
                  'create' => static fn () => $Cache->create('negative', 1, -5),
                  'swap' => static fn () => $Cache->swap('negative', null, 1, -5),
                  'renew' => static fn () => $Cache->renew('negative', -5),
                  'increment' => static fn () => $Cache->increment('negative', 1, -5),
                  'decrement' => static fn () => $Cache->decrement('negative', 1, -5),
                  'resolve' => static fn () => $Cache->resolve('negative', -5, static fn (): int => 1),
               ];
               $computed = false;
               $Cache->store('hit', 1, 60);
               $calls['resolve (hit)'] = static fn () => $Cache->resolve('hit', -5, static fn (): int => 2);
               $calls['resolve (compute)'] = static function () use ($Cache, &$computed) {
                  return $Cache->resolve('computed', -5, static function () use (&$computed): int {
                     $computed = true;

                     return 1;
                  });
               };
               foreach ($calls as $method => $Call) {
                  try {
                     $Call();
                     $refused[$method] = false;
                  }
                  catch (InvalidArgumentException) {
                     $refused[$method] = true;
                  }
               }
               yield assert(
                  assertion: array_filter($refused) === $refused && $Cache->check('negative') === false
                     && $computed === false && $Cache->check('computed') === false,
                  description: "{$name}: a negative TTL throws on every write and stores nothing — " . json_encode($refused)
               );

               // @ renew() never turns a live entry into a permanent one
               $Cache->store('slid', 1, 60);
               $thrown = false;
               try {
                  $Cache->renew('slid');
               }
               catch (InvalidArgumentException) {
                  $thrown = true;
               }
               $remain = $Cache->remain('slid');
               yield assert(
                  assertion: $thrown && $remain > 0 && $remain <= 60,
                  description: "{$name}: renew() with no TTL under a Config TTL of 0 throws and keeps the entry's deadline (remain {$remain})"
               );

               $Defaulted->store('slid', 1, 5);
               $renewed = $Defaulted->renew('slid');
               $remain = $Defaulted->remain('slid');
               yield assert(
                  assertion: $renews
                     ? $renewed && $remain > 5 && $remain <= 60
                     : $renewed === false && $remain > 0 && $remain <= 5,
                  description: $renews
                     ? "{$name}: renew() with no TTL applies a Config TTL above 0 (remain {$remain})"
                     : "{$name}: renew() fails closed on a driver without it, the deadline kept (remain {$remain})"
               );

               // @ A TTL past the horizon saturates: a deadline, never "no expiry" or a TypeError
               $saturated = [];
               foreach (['store' => PHP_INT_MAX - 10, 'max' => PHP_INT_MAX] as $key => $TTL) {
                  try {
                     $Cache->store("huge-{$key}", 1, $TTL);
                     $saturated[$key] = $Cache->remain("huge-{$key}");
                  }
                  catch (Throwable $Throwable) {
                     $saturated[$key] = $Throwable::class;
                  }
               }
               if ($renews) {
                  $Cache->store('slid', 1, 60);
                  $Cache->renew('slid', PHP_INT_MAX);
                  $saturated['renew'] = $Cache->remain('slid');
               }
               $Cache->increment('counter', 1, PHP_INT_MAX);
               $saturated['increment'] = $Cache->remain('counter');
               $bounded = array_filter(
                  $saturated,
                  static fn (mixed $remain): bool => is_int($remain) && $remain > Cache::HORIZON - 120 && $remain <= Cache::HORIZON
               );
               yield assert(
                  assertion: $bounded === $saturated,
                  description: "{$name}: a TTL past HORIZON reads back as HORIZON on store, renew and increment — " . json_encode($saturated)
               );

               // @ 0 still means "no expiry" on a write
               $Cache->store('forever', 1);
               yield assert(
                  assertion: $Cache->remain('forever') === -1,
                  description: "{$name}: a write with TTL 0 under a Config TTL of 0 never expires, as before"
               );
            }
            finally {
               // ! Release
               $Cache->clear();
               $Defaulted->clear();
               if ($Cache->Driver instanceof Shared) {
                  $Cache->Driver->destroy();
               }
            }
         }
      }
      finally {
         // ! Release
         $SQLite?->close();
         remove_recursively($directory);
      }
   }
);
