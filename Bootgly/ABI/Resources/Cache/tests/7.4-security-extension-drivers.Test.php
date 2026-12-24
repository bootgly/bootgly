<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared\Segment;
use Bootgly\ACI\Tests\Suite\Test;


/**
 * Stand-in for the in-tree gadget chain. The static counter is the assertion
 * that matters: a record REJECTED after it was built is not a defence — the
 * question is whether the class was built at all.
 */
class CacheGadget_7_4
{
   public static int $fired = 0;

   public string $target = '';


   public function __destruct ()
   {
      self::$fired++;

      if ($this->target !== '' && is_file($this->target) === true) {
         unlink($this->target);
      }
   }
}


$shared = extension_loaded('shmop') && extension_loaded('sysvsem');
$apcu = function_exists('apcu_enabled') && apcu_enabled();

return new Test(
   description: 'Cache(Shared/APCu): the extension drivers refuse an undeclared class too',
   skip: $shared === false && $apcu === false,

   test: function () use ($shared, $apcu) {
      $probe = static function (Cache $Cache, string $key): array {
         $victim = sys_get_temp_dir() . '/bootgly-ext-' . uniqid('', true) . '.probe';
         file_put_contents($victim, 'SECRET');

         $Gadget = new CacheGadget_7_4;
         $Gadget->target = $victim;
         $Cache->store($key, $Gadget);
         // ! Disarm the local instance so its own destructor is never the one measured
         $Gadget->target = '';
         unset($Gadget);
         CacheGadget_7_4::$fired = 0;

         $value = $Cache->fetch($key);
         $object = is_object($value);
         unset($value);
         gc_collect_cycles();

         $alive = is_file($victim);
         @unlink($victim);

         return ['object' => $object, 'constructed' => CacheGadget_7_4::$fired, 'victim' => $alive];
      };

      if ($shared === true) {
         // ! A per-run key: a fixed one leaks a segment between runs and makes
         //   the spec fail hard the moment anything else holds it
         $segment = 1_600_000_000 + (crc32(uniqid('', true)) % 100_000_000);

         $Shared = new Cache([
            'driver' => 'shared',
            'segment' => $segment,
            'size' => 2 * 1024 * 1024,
            'prefix' => 'x' . uniqid('', true) . ':',
         ]);

         $observed = $probe($Shared, 'g');
         yield assert(
            assertion: $observed['object'] === false
               && $observed['constructed'] === 0
               && $observed['victim'] === true,
            description: 'Shared never reconstructs an undeclared class: ' . var_export($observed, true)
         );

         // ? Declared classes still round-trip, and so do the shapes the two
         //   in-tree consumers actually store
         $Open = new Cache([
            'driver' => 'shared',
            'segment' => $segment,
            'size' => 2 * 1024 * 1024,
            'prefix' => 'y' . uniqid('', true) . ':',
            'classes' => [CacheGadget_7_4::class],
         ]);
         $Open->store('e', new CacheGadget_7_4);

         yield assert(
            assertion: $Open->fetch('e') instanceof CacheGadget_7_4
               && $Open->increment('n') === 1
               && $Open->increment('n', 2) === 3
               && $Open->store('s', 'plain') === true
               && $Open->fetch('s') === 'plain'
               && $Open->fetch('missing') === null,
            description: 'Shared still round-trips declared objects, counters and scalars'
         );

         // @ The attacker writes the segment itself: a well-formed record of the
         //   format, by a handle of its own. A harmless value planted the same
         //   way has to read back first — else a refusal below would only prove
         //   that the plant was malformed.
         $Raw = new Segment(shmop_open($segment, 'w', 0, 0));
         $prefix = $Shared->Config->prefix;
         $plant = static function (string $key, string $bytes) use ($Raw, $prefix): bool {
            return $Raw->open()
               && $Raw->write("{$prefix}{$key}", strlen($prefix), '', $bytes, 0, $Raw->find("{$prefix}{$key}"));
         };

         $planted = $plant('raw', serialize(['harmless' => 'planted']));
         yield assert(
            assertion: $planted && $Shared->fetch('raw') === ['harmless' => 'planted'],
            description: 'Control: a harmless record planted through shmop_write() reads back'
         );

         $victim = sys_get_temp_dir() . '/bootgly-ext-raw-' . uniqid('', true) . '.probe';
         file_put_contents($victim, 'SECRET');
         $Planted = new CacheGadget_7_4;
         $Planted->target = $victim;
         $bytes = serialize($Planted);
         $nested = serialize(['deep' => ['er' => $Planted]]);
         $Planted->target = '';
         unset($Planted);
         CacheGadget_7_4::$fired = 0;

         foreach (['bare' => $bytes, 'nested' => $nested] as $shape => $payload) {
            $planted = $plant('raw', $payload);
            $answers = [
               $Shared->fetch('raw'),
               $Shared->check('raw'),
               $Shared->remain('raw'),
               $Shared->swap('raw', 'x', 'y'),
               $Shared->evict('raw', 'x'),
            ];
            gc_collect_cycles();

            yield assert(
               assertion: $planted
                  && $answers === [null, false, -2, false, false]
                  && CacheGadget_7_4::$fired === 0
                  && file_get_contents($victim) === 'SECRET',
               description: "A planted gadget ({$shape}) is a miss, was never built, and the victim file is intact: "
                  . json_encode([$planted, $answers, CacheGadget_7_4::$fired])
            );
         }

         @unlink($victim);

         $Shared->clear();
         $Open->clear();

         // ! Both caches share the key, so one destroy() releases the segment
         //   and its semaphore rather than leaving them for the next run
         $Shared->Driver->destroy();
      }

      if ($apcu === true) {
         $APCu = new Cache(['driver' => 'apcu', 'prefix' => 'x' . uniqid('', true) . ':']);

         $observed = $probe($APCu, 'g');
         yield assert(
            assertion: $observed['object'] === false
               && $observed['constructed'] === 0
               && $observed['victim'] === true,
            description: 'APCu never reconstructs an undeclared class: ' . var_export($observed, true)
         );

         $Open = new Cache([
            'driver' => 'apcu',
            'prefix' => 'y' . uniqid('', true) . ':',
            'classes' => [CacheGadget_7_4::class],
         ]);
         $Open->store('e', new CacheGadget_7_4);

         yield assert(
            assertion: $Open->fetch('e') instanceof CacheGadget_7_4
               && $Open->increment('n') === 1
               && $Open->increment('n', 2) === 3
               && $Open->store('s', 'plain') === true
               && $Open->fetch('s') === 'plain'
               && $Open->fetch('missing') === null,
            description: 'APCu still round-trips declared objects, counters and scalars'
         );

         $APCu->clear();
         $Open->clear();
      }
   }
);
