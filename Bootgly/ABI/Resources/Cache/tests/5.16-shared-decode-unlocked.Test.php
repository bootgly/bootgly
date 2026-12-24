<?php


use Bootgly\ABI\Clock;
use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Drivers\Shared;
use Bootgly\ACI\Tests\Suite\Test;


final class CacheItem_5_16
{
   public static null|Closure $Hook = null;
   public int $number = 1;


   public function __wakeup (): void
   {
      // ! Once: what it does may decode this very value again
      $Hook = self::$Hook;
      self::$Hook = null;
      $Hook === null || $Hook();
   }
}


return new Test(
   description: 'Cache(Shared): a value is decoded with the lock released, and a change needs the bytes that were judged',
   skip: extension_loaded('shmop') === false
      || extension_loaded('sysvsem') === false
      || function_exists('pcntl_fork') === false
      || function_exists('posix_kill') === false,
   test: function () {
      $config = [
         'driver' => 'shared',
         'prefix' => 'd:',
         'segment' => random_int(0x20000000, 0x6fffffff),
         'size' => 65_536,
      ];
      $Cache = new Cache($config + ['classes' => [CacheItem_5_16::class]]);
      $Plain = new Cache($config);
      // ! In a process of its own, ended after 10 s: a deadlock fails the case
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

      try {
         // # A class that uses this cache while it wakes up
         $Cache->store('item', new CacheItem_5_16);
         $Cache->store('other', 7);
         $answers = [];
         foreach (['fetch', 'check', 'remain', 'renew', 'swap', 'evict'] as $operation) {
            $answers[$operation] = $run(static function () use ($Cache, $operation): array {
               $read = null;
               CacheItem_5_16::$Hook = static function () use ($Cache, &$read): void {
                  $read = $Cache->fetch('other');
               };
               $answer = match ($operation) {
                  'fetch' => $Cache->fetch('item') instanceof CacheItem_5_16,
                  'check' => $Cache->check('item'),
                  'remain' => $Cache->remain('item'),
                  'renew' => $Cache->renew('item', 60),
                  'swap' => $Cache->swap('item', 'something else', 'new'),
                  'evict' => $Cache->evict('item', 'something else')
               };

               return [$answer, $read];
            });
         }
         yield assert(
            assertion: $answers === [
               'fetch' => [true, 7],
               'check' => [true, 7],
               'remain' => [-1, 7],
               'renew' => [true, 7],
               'swap' => [false, 7],
               'evict' => [false, 7],
            ],
            description: 'It reads the cache in the middle of every operation: ' . json_encode($answers)
         );

         // # The record changes while the value of the one before is judged: a
         //   number with decimals is told by decoding it, between two locks
         // ! The clock is read once under each lock: what it does there is what
         //   another worker did right before
         $Clock = new class extends Clock {
            // * Data
            public null|Closure $Hook = null;

            // * Metadata
            public int $locks = 0;
            public int $time {
               get {
                  $this->locks++;
                  $this->Hook === null || ($this->Hook)($this->locks);

                  return time();
               }
            }
         };
         $Judging = new Cache($config + ['clock' => $Clock]);
         $plant = static fn (string $bytes): bool => (function () use ($bytes): bool {
            $Segment = $this->Segment;

            return $Segment->write('d:item', 2, '', $bytes, 0, $Segment->find('d:item'));
         })->call($Judging->Driver);
         $results = [];
         foreach ([
            // : What is there under the second lock, and how many it takes
            'the same' => ['d:1.5;', 2],
            'the same, in other bytes' => ['d:1.50;', 3],
            'another' => ['d:2.5;', 2],
         ] as $case => [$bytes, $locks]) {
            $Cache->store('item', 1.5);
            $Clock->locks = 0;
            $Clock->Hook = static function (int $lock) use ($bytes, $plant): void {
               $lock === 2 && $plant($bytes);
            };
            $swapped = $Judging->swap('item', 1.5, 'next');
            $Clock->Hook = null;
            $results[$case] = [$swapped, $Clock->locks === $locks, $Cache->fetch('item')];
         }
         yield assert(
            assertion: $results === [
               'the same' => [true, true, 'next'],
               'the same, in other bytes' => [true, true, 'next'],
               'another' => [false, true, 2.5],
            ],
            description: 'A change waits until the value it was judged by is the one there: ' . json_encode($results)
         );

         // # What this cache cannot decode is a miss for every operation
         $Cache->store('item', new CacheItem_5_16, 20);
         $answers = [
            $Plain->fetch('item'),
            $Plain->check('item'),
            $Plain->remain('item'),
            $Plain->renew('item', 500),
            $Plain->swap('item', null, 'y'),
            $Plain->evict('item', null),
         ];
         yield assert(
            assertion: $answers === [null, false, -2, false, false, false]
               && $Cache->remain('item') <= 20 && $Cache->remain('item') > 0,
            description: 'renew() refuses a record it cannot decode, and leaves its expiry: ' . json_encode($answers)
         );
         // ! Another worker writes while this one finds out
         CacheItem_5_16::$Hook = static function () use ($Plain): void {
            $Plain->store('item', 'newer', 30);

            throw new RuntimeException('It does not wake up.');
         };
         $message = '';
         try {
            $Cache->renew('item', 500);
         }
         catch (RuntimeException $Exception) {
            $message = $Exception->getMessage();
         }
         yield assert(
            assertion: $message === 'It does not wake up.'
               && $Cache->fetch('item') === 'newer' && $Cache->remain('item') > 20 && $Cache->remain('item') <= 30,
            description: 'A failed renewal never touches the record written after it'
         );
         // ! With the very expiry the renewal gave
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static function () use ($Plain): void {
            $Plain->store('item', 'newer', 500);

            throw new RuntimeException('It does not wake up.');
         };
         try {
            $Cache->renew('item', 500);
         }
         catch (RuntimeException) {
            // As above
         }
         yield assert(
            assertion: $Cache->fetch('item') === 'newer' && $Cache->remain('item') > 400,
            description: 'Nor when it expires at the same second'
         );
         // ! The very record, renewed by somebody else meanwhile
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static function () use ($Cache): void {
            $Cache->renew('item', 300);

            throw new RuntimeException('It does not wake up.');
         };
         try {
            $Cache->renew('item', 500);
         }
         catch (RuntimeException) {
            // As above
         }
         yield assert(
            assertion: $Cache->remain('item') > 200 && $Cache->remain('item') <= 300,
            description: 'Nor the expiry somebody else gave it'
         );

         // ! One it can never renew: the expiry it had stays, whatever happens
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static fn (): never => throw new RuntimeException('It does not wake up.');
         $thrown = 0;
         try {
            $Cache->renew('item', 500);
         }
         catch (RuntimeException) {
            $thrown++;
         }
         yield assert(
            assertion: $thrown === 1 && $Cache->remain('item') <= 20 && $Cache->remain('item') > 0,
            description: 'A renewal that throws gives no other expiry'
         );
         // ! A number written meanwhile, that would be a length if it were read so
         $Cache->store('keep', 'keep');
         CacheItem_5_16::$Hook = static function () use ($Plain): void {
            $Plain->store('item', PHP_INT_MAX - 1, 500);

            throw new RuntimeException('It does not wake up.');
         };
         try {
            $Cache->renew('item', 500);
         }
         catch (RuntimeException) {
            // As above
         }
         CacheItem_5_16::$Hook = null;
         yield assert(
            assertion: $Cache->fetch('item') === PHP_INT_MAX - 1 && $Cache->fetch('keep') === 'keep',
            description: 'Nor when a number took its place'
         );
         // ! In the same second, with the same TTL: another cache renews the value
         //   while this one judges it, and finds that it cannot decode it
         $Mixed = new Cache($config + ['classes' => [CacheItem_5_16::class, stdClass::class]]);
         do {
            $second = time();
            $Mixed->store('item', new CacheItem_5_16, 5);
            $answers = [];
            CacheItem_5_16::$Hook = static function () use ($Mixed, &$answers): void {
               $answers[] = $Mixed->renew('item', 100);

               throw new RuntimeException('It does not wake up.');
            };
            try {
               $Cache->renew('item', 100);
            }
            catch (RuntimeException) {
               $answers[] = false;
            }
            $answers[] = $Mixed->remain('item');
         }
         while (time() !== $second);
         yield assert(
            assertion: $answers === [true, false, 100],
            description: 'A renewal that is refused never takes back one that was not: ' . json_encode($answers)
         );
         // ! The record changed while its value was judged: the new one is judged
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static function () use ($Plain): void {
            $Plain->store('item', 'newer', 30);
         };
         $renewed = [$Cache->renew('item', 500), $Cache->fetch('item'), $Cache->remain('item') > 490];
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static function () use ($Plain): void {
            $Plain->delete('item');
         };
         $renewed[] = $Cache->renew('item', 500);
         $renewed[] = $Cache->check('item');
         // ! And one this cache cannot decode
         $Cache->store('item', new CacheItem_5_16, 20);
         CacheItem_5_16::$Hook = static function () use ($Mixed): void {
            $Mixed->store('item', [new stdClass], 30);
         };
         $renewed[] = $Cache->renew('item', 500);
         $renewed[] = $Mixed->remain('item') <= 30;
         yield assert(
            assertion: $renewed === [true, 'newer', true, false, false, false, true],
            description: 'A renewal is of the value that is there: ' . json_encode($renewed)
         );
         // ! Bytes that no cache can decode are not taken for the ones read last
         (function (): void {
            $Segment = $this->Segment;
            $Segment->write('d:item', 2, '', 'x:1:{s:1:"a";i:1;}', time() + 20, $Segment->find('d:item'));
         })->call($Cache->Driver);
         $answers = [$Cache->fetch('item'), $Cache->renew('item', 500), $Cache->check('item'), $Cache->remain('item')];
         yield assert(
            assertion: $answers === [null, false, false, -2],
            description: 'What fetch() could not decode, nothing takes for a value: ' . json_encode($answers)
         );

         // ! Nor bytes that a `Serializable` class reads once and not twice
         $level = error_reporting(E_ALL & ~E_DEPRECATED);
         eval(<<<'PHP'
         final class CacheOnce_5_16 implements Serializable
         {
            public static int $reads = 0;
            public function serialize (): string { return 'body'; }
            public function unserialize (string $data): void
            {
               if (++self::$reads > 1) {
                  throw new RuntimeException('Once.');
               }
            }
         }
         PHP);
         error_reporting($level);
         $Once = new Cache($config + ['classes' => ['CacheOnce_5_16']]);
         (function (): void {
            $Segment = $this->Segment;
            $Segment->write('d:item', 2, '', 'C:14:"CacheOnce_5_16":4:{body}', time() + 20, $Segment->find('d:item'));
         })->call($Cache->Driver);
         $answers = [is_object($Once->fetch('item'))];
         try {
            $answers[] = $Once->renew('item', 500);
         }
         catch (RuntimeException $Exception) {
            $answers[] = $Exception->getMessage();
         }
         $answers[] = $Plain->remain('item') <= 20;
         yield assert(
            assertion: $answers === [true, 'Once.', true],
            description: 'What a class read is read again before it is renewed: ' . json_encode($answers)
         );

         // # What swap() writes
         $Cache->store('item', 'a');
         $swapped = [$Cache->swap('item', 'a', 'b', 30, ['group']), $Cache->remain('item') > 28 && $Cache->remain('item') <= 30];
         $Cache->invalidate('group');
         $swapped[] = $Cache->fetch('item');
         // ! With no room for it, not even in the place of the old one
         $full = '';
         $Cache->store('item', 'a');
         try {
            $Cache->swap('item', 'a', str_repeat('b', 100_000));
         }
         catch (RuntimeException $Exception) {
            $full = $Exception->getMessage();
         }
         yield assert(
            assertion: $swapped === [true, true, null] && str_contains($full, 'capacity exhausted') && $Cache->fetch('item') === 'a',
            description: 'A swapped value has its TTL, its tags and its prefix, and one that does not fit is an error: '
               . json_encode([$swapped, $full])
         );

         // # A comparison reads what serialize() wrote, whatever the type
         $values = ['text', '', 7, 1.5, true, null, ['a' => [1, 'b']]];
         $same = true;
         foreach ($values as $value) {
            $Cache->store('value', $value);
            $same = $same
               && $Cache->swap('value', ['another'], 'never') === false
               && $Cache->swap('value', $value, 'next')
               && $Cache->evict('value', 'never') === false
               && $Cache->evict('value', 'next')
               && $Cache->evict('value', 'next') === false;
         }
         yield assert(
            assertion: $same,
            description: 'swap() and evict() act on the exact value alone'
         );
      }
      finally {
         CacheItem_5_16::$Hook = null;
         if ($Cache->Driver instanceof Shared) {
            $Cache->Driver->destroy();
         }
      }
   }
);
