<?php

use Bootgly\ABI\Resources\Cache;
use Bootgly\ABI\Resources\Cache\Atomic;
use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Resources\Cache\Driver;
use Bootgly\ABI\Resources\Cache\Drivers\Memory;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\JWT\Vault;


return new Test(
   description: 'JWT: vault on an injected Cache storage backend',
   test: function () {
      $path = sys_get_temp_dir() . '/bootgly-jwt-vault-storage-' . bin2hex(random_bytes(4));
      $clean = static function (string $path): void {
         if (is_dir($path) === false) {
            return;
         }
         // ! The vault storage backend shards records into subdirectories
         $Iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
         );
         foreach ($Iterator as $Info) {
            $Info->isDir() ? rmdir($Info->getPathname()) : unlink($Info->getPathname());
         }
         rmdir($path);
      };

      // ! Clock-controlled storage backend (any driver works; file is always available)
      $offset = 0;
      $Storage = new Cache([
         'driver' => 'file',
         'path' => $path,
         'clock' => function () use (&$offset): int {
            return time() + $offset;
         },
      ]);
      $secret = bin2hex(random_bytes(32));

      $Vault = new Vault($Storage, secret: $secret);
      $written = $Vault->write('record', 'value', 60);

      yield assert(
         assertion: $written === true
            && $Vault->read('record') === 'value'
            && $Vault->Storage === $Storage,
         description: 'vault accepts a prepared Cache facade and round-trips records through it'
      );

      $Peer = new Vault($Storage, secret: $secret);

      yield assert(
         assertion: $Peer->read('record') === 'value',
         description: 'vault instances sharing storage and secret read each other\'s records'
      );

      $Stranger = new Vault($Storage, secret: bin2hex(random_bytes(32)));

      yield assert(
         assertion: $Stranger->read('record') === null,
         description: 'vault rejects records signed with a different secret'
      );

      $guarded = false;
      try {
         new Vault($Storage, secret: 'short');
      }
      catch (InvalidArgumentException) {
         $guarded = true;
      }

      yield assert(
         assertion: $guarded === true,
         description: 'vault rejects shared secrets shorter than 32 bytes'
      );

      $unsupported = false;
      try {
         new Vault(new Cache(['driver' => 'apcu']), secret: $secret);
      }
      catch (InvalidArgumentException $Exception) {
         $unsupported = str_contains($Exception->getMessage(), 'atomic create, swap and evict');
      }

      yield assert(
         assertion: $unsupported === true,
         description: 'vault rejects a Cache driver without complete atomic primitives'
      );

      $atomic = [];
      foreach (['file', 'memory', 'shared', 'redis'] as $driver) {
         $atomic[$driver] = (new Cache(['driver' => $driver]))->Driver instanceof Atomic;
      }

      yield assert(
         assertion: $atomic === [
            'file' => true,
            'memory' => true,
            'shared' => true,
            'redis' => true,
         ],
         description: 'Vault-supported Cache drivers declare the complete atomic contract'
      );

      // @ An authentic legacy envelope can outlive its protected expiry when
      //   the backend clock/TTL lags. Replace it concurrently after claim()
      //   reads: only CAS keeps that new winner from being overwritten.
      $expiredPayload = json_encode([
         'expires' => time() - 1,
         'value' => 'expired',
      ], JSON_THROW_ON_ERROR);
      $expiredRecord = hash_hmac('sha256', $expiredPayload, $secret) . $expiredPayload;
      $concurrentPayload = json_encode([
         'expires' => time() + 60,
         'value' => 'concurrent',
         'nonce' => bin2hex(random_bytes(16)),
      ], JSON_THROW_ON_ERROR);
      $concurrentRecord = hash_hmac('sha256', $concurrentPayload, $secret) . $concurrentPayload;
      $expiredKey = 'jwt_' . hash('sha256', 'expired-claim');
      $CASPath = "{$path}-cas";
      $CASStorage = new class([
         'driver' => 'file',
         'path' => $CASPath,
      ], $expiredKey, $concurrentRecord) extends Cache implements Atomic {
         // * Data
         private string $target;
         private string $replacement;

         // * Metadata
         private bool $intervened = false;
         private int $swaps = 0;


         /** @param array<string,mixed> $config */
         public function __construct (array $config, string $target, string $replacement)
         {
            parent::__construct($config);

            // * Data
            $this->target = $target;
            $this->replacement = $replacement;
         }

         public function fetch (string $key): mixed
         {
            $value = parent::fetch($key);
            if ($this->intervened === false && $key === $this->target) {
               $this->intervened = true;
               parent::store($key, $this->replacement, 60);
            }

            return $value;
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
            $this->swaps++;

            return parent::swap($key, $expected, $value, $TTL, $tags);
         }

         /** @return array{intervened:bool,swaps:int} */
         public function report (): array
         {
            return [
               'intervened' => $this->intervened,
               'swaps' => $this->swaps,
            ];
         }
      };
      $CASVault = new Vault($CASStorage, secret: $secret);
      $CASStorage->store($expiredKey, $expiredRecord, 60);
      $CASClaimed = $CASVault->claim('expired-claim', 'fresh', 60);
      $CASValue = $CASVault->read('expired-claim');
      $CASState = $CASStorage->report();

      yield assert(
         assertion: $CASClaimed === false
            && $CASValue === 'concurrent'
            && $CASState['intervened'] === true
            && $CASState['swaps'] === 1,
         description: 'claim CAS preserves a concurrent replacement of an expired envelope'
      );

      // @ Two same-value writes in one second must still have distinct raw
      //   identities, so a stale compare-and-evict cannot delete the newer one.
      $ABAKey = 'jwt_' . hash('sha256', 'aba');
      $oldABA = null;
      $newABA = null;
      $OldPayload = null;
      $NewPayload = null;
      for ($attempt = 0; $attempt < 5; $attempt++) {
         $second = time();
         $Vault->write('aba', 'same', 60);
         $oldABA = $Storage->fetch($ABAKey);
         $Vault->write('aba', 'same', 60);
         $newABA = $Storage->fetch($ABAKey);

         if (time() === $second && is_string($oldABA) && is_string($newABA)) {
            $OldPayload = json_decode(substr($oldABA, 64), true, flags: JSON_THROW_ON_ERROR);
            $NewPayload = json_decode(substr($newABA, 64), true, flags: JSON_THROW_ON_ERROR);
            break;
         }
      }
      $staleEvicted = $Storage->evict($ABAKey, $oldABA);

      yield assert(
         assertion: is_string($oldABA)
            && is_string($newABA)
            && is_array($OldPayload)
            && is_array($NewPayload)
            && $OldPayload['expires'] === $NewPayload['expires']
            && is_string($OldPayload['nonce'] ?? null)
            && is_string($NewPayload['nonce'] ?? null)
            && $OldPayload['nonce'] !== $NewPayload['nonce']
            && $oldABA !== $newABA
            && $staleEvicted === false
            && $Vault->read('aba') === 'same',
         description: 'unique envelopes prevent stale ABA eviction of a replacement record'
      );

      $first = $Vault->claim('claimed', 'a', 60);
      $second = $Vault->claim('claimed', 'b', 60);

      yield assert(
         assertion: $first === true
            && $second === false
            && $Vault->read('claimed') === 'a',
         description: 'vault claim writes only when the key is absent'
      );

      $taken = $Vault->take('claimed');

      yield assert(
         assertion: $taken === 'a'
            && $Vault->read('claimed') === null
            && $Vault->claim('claimed', 'c', 60) === true,
         description: 'vault take returns and removes the record, releasing the claim'
      );

      $deleted = $Vault->delete('claimed');

      yield assert(
         assertion: $deleted === true && $Vault->read('claimed') === null,
         description: 'vault delete removes the record'
      );

      $Vault->write('volatile', 'soon-gone', 1);
      $offset = 2;
      $expired = $Vault->read('volatile');
      $purged = $Vault->purge();
      $offset = 0;

      yield assert(
         assertion: $expired === null && $purged === true,
         description: 'vault records expire through the storage TTL and purge succeeds'
      );

      // @ A backend other hosts can reach needs one secret for all of them:
      //   a per-host derived secret would read every peer's record as a miss
      $accepted = [];
      foreach (['memory', 'file', 'shared'] as $driver) {
         try {
            $accepted[$driver] = (new Vault(new Cache(['driver' => $driver])))->Storage->Driver instanceof Atomic;
         }
         catch (InvalidArgumentException) {
            $accepted[$driver] = false;
         }
      }

      yield assert(
         assertion: $accepted === [
            'memory' => true,
            'file' => true,
            'shared' => true,
         ],
         description: 'vault accepts an injected host-local backend (memory, file, shared) without a secret'
      );

      $message = '';
      try {
         new Vault(new Cache(['driver' => 'redis']), prefix: 'fleet_');
      }
      catch (InvalidArgumentException $Exception) {
         $message = $Exception->getMessage();
      }
      $storage = BOOTGLY_STORAGE_DIR;
      $derived = "{$storage}security/jwt/fleet_.secret";

      yield assert(
         assertion: str_contains($message, 'secret is required')
            && str_contains($message, $derived),
         description: 'vault refuses an injected redis backend without a secret and names the derived secret file'
      );

      // ! A third-party atomic driver, registered under a test-unique name
      $Driver = new class (new Config([])) extends Driver implements Atomic {
         public function fetch (string $key): mixed
         {
            return null;
         }

         /** @param array<int,string> $tags */
         public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
         {
            return false;
         }

         public function delete (string $key): bool
         {
            return false;
         }

         public function clear (): bool
         {
            return false;
         }

         public function check (string $key): bool
         {
            return false;
         }

         public function increment (string $key, int $by = 1, int $TTL = 0): int
         {
            return 0;
         }

         public function remain (string $key): int
         {
            return 0;
         }

         public function invalidate (string $tag): bool
         {
            return false;
         }

         public function purge (): int
         {
            return 0;
         }
      };
      $Custom = new class (['driver' => 'memory'], $Driver::class) extends Cache {
         /**
          * @param array<string,mixed> $config
          * @param class-string<Driver> $driver
          */
         public function __construct (array $config, string $driver)
         {
            parent::__construct($config);

            $this->Drivers->register('jwt-vault-storage-custom', $driver);
            $this->Driver = $this->Drivers->fetch('jwt-vault-storage-custom');
         }
      };
      $custom = false;
      try {
         new Vault($Custom);
      }
      catch (InvalidArgumentException $Exception) {
         $custom = str_contains($Exception->getMessage(), 'secret is required');
      }

      yield assert(
         assertion: $Custom->Driver instanceof Atomic
            && $Custom->Driver instanceof Memory === false
            && $custom === true,
         description: 'vault refuses an injected custom atomic backend without a secret'
      );

      // @ Injecting a custom Atomic Driver directly via Cache::__construct(Driver:) needs no Cache subclass
      $InjectedAtomic = new class (new Config(['driver' => 'custom-vault', 'prefix' => 'vlt:'])) extends Driver implements Atomic {
         /** @var array<string,array{e:int,v:mixed}> */
         private array $entries = [];


         public function fetch (string $key): mixed
         {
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
            $this->entries[$key] = [
               'e' => $TTL > 0 ? $this->Config->Clock->time + $TTL : 0,
               'v' => $value,
            ];

            return true;
         }

         /** @param array<int,string> $tags */
         public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
         {
            $now = $this->Config->Clock->time;
            if (isset($this->entries[$key]) === true) {
               $expiry = $this->entries[$key]['e'];
               if ($expiry === 0 || $expiry > $now) {
                  return false;
               }
               unset($this->entries[$key]);
            }
            $this->entries[$key] = ['e' => $TTL > 0 ? $now + $TTL : 0, 'v' => $value];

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
            $now = $this->Config->Clock->time;
            if (isset($this->entries[$key]) === false) {
               return false;
            }
            $record = $this->entries[$key];
            if (($record['e'] !== 0 && $record['e'] <= $now) || $record['v'] !== $expected) {
               return false;
            }
            $this->entries[$key] = ['e' => $TTL > 0 ? $now + $TTL : 0, 'v' => $value];

            return true;
         }

         public function evict (string $key, mixed $expected): bool
         {
            $now = $this->Config->Clock->time;
            if (isset($this->entries[$key]) === false) {
               return false;
            }
            $record = $this->entries[$key];
            if (($record['e'] !== 0 && $record['e'] <= $now) || $record['v'] !== $expected) {
               return false;
            }
            unset($this->entries[$key]);

            return true;
         }

         public function delete (string $key): bool
         {
            unset($this->entries[$key]);

            return true;
         }

         public function clear (): bool
         {
            $this->entries = [];

            return true;
         }

         public function check (string $key): bool
         {
            return $this->fetch($key) !== null;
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
      $DirectStorage = new Cache(Driver: $InjectedAtomic);
      $directMissingSecret = false;
      try {
         new Vault($DirectStorage);
      }
      catch (InvalidArgumentException $Exception) {
         $directMissingSecret = str_contains($Exception->getMessage(), 'secret is required');
      }
      $DirectVault = new Vault($DirectStorage, secret: $secret);
      $directWritten = $DirectVault->write('direct', 'hello', 60);
      $directRead = $DirectVault->read('direct');
      $directClaim1 = $DirectVault->claim('once', 'winner', 60);
      $directClaim2 = $DirectVault->claim('once', 'loser', 60);
      $directTake = $DirectVault->take('once');
      $directDelete = $DirectVault->delete('direct');
      $directPurge = $DirectVault->purge();

      yield assert(
         assertion: $DirectStorage->Driver === $InjectedAtomic
            && $directMissingSecret === true
            && $directWritten === true
            && $directRead === 'hello'
            && $directClaim1 === true
            && $directClaim2 === false
            && $directTake === 'winner'
            && $DirectVault->read('once') === null
            && $directDelete === true
            && $DirectVault->read('direct') === null
            && $directPurge === true,
         description: 'vault works directly with Cache(Driver: $CustomAtomicDriver) without subclassing Cache'
      );

      $InjectedNonAtomic = new class (new Config(['driver' => 'custom-non-atomic'])) extends Driver {
         public function fetch (string $key): mixed
         {
            return null;
         }

         /** @param array<int,string> $tags */
         public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
         {
            return false;
         }

         public function delete (string $key): bool
         {
            return false;
         }

         public function clear (): bool
         {
            return false;
         }

         public function check (string $key): bool
         {
            return false;
         }

         public function increment (string $key, int $by = 1, int $TTL = 0): int
         {
            return 0;
         }

         public function remain (string $key): int
         {
            return -2;
         }

         public function invalidate (string $tag): bool
         {
            return false;
         }

         public function purge (): int
         {
            return 0;
         }
      };
      $directNonAtomic = false;
      try {
         new Vault(new Cache(Driver: $InjectedNonAtomic), secret: $secret);
      }
      catch (InvalidArgumentException $Exception) {
         $directNonAtomic = str_contains($Exception->getMessage(), 'atomic create, swap and evict');
      }

      yield assert(
         assertion: $directNonAtomic === true,
         description: 'vault rejects a non-atomic Driver injected directly via Cache(Driver:)'
      );

      $Shared = null;
      try {
         $Shared = new Vault(new Cache(['driver' => 'redis']), secret: str_repeat('k', 32));
      }
      catch (InvalidArgumentException) {
      }

      yield assert(
         assertion: $Shared instanceof Vault,
         description: 'vault accepts an injected redis backend with a 32-byte shared secret'
      );

      $unsupported = '';
      try {
         new Vault(new Cache(['driver' => 'apcu']));
      }
      catch (InvalidArgumentException $Exception) {
         $unsupported = $Exception->getMessage();
      }

      yield assert(
         assertion: str_contains($unsupported, 'atomic create, swap and evict'),
         description: 'vault reports a non-atomic driver before a missing secret'
      );

      $clean($CASPath);
      $clean($path);
   }
);
