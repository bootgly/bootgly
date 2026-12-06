<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\Security\Tests\JWTRemoteCacheOutage;


use const JSON_THROW_ON_ERROR;
use function array_fill;
use function assert;
use function base64_encode;
use function function_exists;
use function in_array;
use function is_object;
use function json_encode;
use function rtrim;
use function str_contains;
use function str_repeat;
use function strtr;
use function time;
use Closure;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Resources\Cache as Storage;
use Bootgly\ACI\Tests\Doubles\Fake\Clock;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\Security\JWT;
use Bootgly\API\Security\JWT\Cache;
use Bootgly\API\Security\JWT\Failures;
use Bootgly\API\Security\JWT\Key;
use Bootgly\API\Security\JWT\KeySet;
use Bootgly\API\Security\JWT\Remote;
use Bootgly\API\Security\JWT\Remote\Response;
use Bootgly\API\Security\JWT\Vault;


/**
 * A shared JWKS cache whose chosen operations throw (by default with the Redis
 * driver's own message), and that counts every operation the resolver
 * attempted.
 */
final class Outage implements Cache
{
   // * Config
   /** @var array<int,string> Operations that throw. */
   public array $fail;
   /** Result of a `claim()` that does not throw: false = another worker won. */
   public bool $claimed;

   // * Data
   /** @var array<string,string> */
   public array $store = [];
   /** The message a failing operation throws. */
   public string $reason = 'Redis connection closed or timed out.';

   // * Metadata
   /** @var array<string,int> */
   public private(set) array $attempts = [];


   /**
    * @param array<int,string> $fail Operations that throw.
    */
   public function __construct (array $fail = [], bool $claimed = true)
   {
      // * Config
      $this->fail = $fail;
      $this->claimed = $claimed;
   }

   public function lock (Closure $Closure): mixed
   {
      return $Closure();
   }

   public function read (string $key): null|string
   {
      $this->trip('read');

      return $this->store[$key] ?? null;
   }

   public function write (string $key, string $value, int $TTL): bool
   {
      $this->trip('write');
      $this->store[$key] = $value;

      return true;
   }

   public function claim (string $key, string $value, int $TTL): bool
   {
      $this->trip('claim');

      return $this->claimed;
   }

   public function take (string $key): null|string
   {
      $this->trip('take');

      return null;
   }

   public function delete (string $key): bool
   {
      $this->trip('delete');
      unset($this->store[$key]);

      return true;
   }

   public function purge (): bool
   {
      return true;
   }

   /**
    * Count an attempted operation and throw when it is set to fail.
    */
   private function trip (string $operation): void
   {
      $this->attempts[$operation] = ($this->attempts[$operation] ?? 0) + 1;

      if (in_array($operation, $this->fail, true)) {
         throw new RuntimeException($this->reason);
      }
   }
}


/**
 * Regression — a shared JWKS cache is an optimization, never a dependency.
 * Before the fix, a cache operation that threw (a Redis outage under the
 * documented fleet recipe) escaped `Remote::fetch()`, `resolve()` and
 * `JWT::inspect()`, and the origin was never asked while the outage lasted:
 * every request on a JWT-protected route ended in an uncaught exception
 * although the IdP was reachable.
 */

return new Test(
   description: 'JWT: a throwing shared JWKS cache counts as a miss, never a verdict',
   skip: function_exists('openssl_pkey_get_details') === false
      || function_exists('openssl_pkey_get_private') === false,
   test: function () {
      /** @var array{first:array{body:string,jwk:array{kid:string},private:string,public:string},second:array{body:string,jwk:array{kid:string},private:string,public:string}} $fixtures */
      $fixtures = require __DIR__ . '/fixtures/jwt_rs256.php';
      $first = $fixtures['first'];
      $second = $fixtures['second'];
      $both = json_encode(['keys' => [$first['jwk'], $second['jwk']]], JSON_THROW_ON_ERROR);
      $all = ['read', 'write', 'claim', 'take', 'delete'];
      $outcomes = [];
      $Record = static function (bool $passed, string $description, string $diagnostic = '') use (&$outcomes): void {
         $outcomes[] = [
            'passed' => $passed,
            'description' => $passed ? $description : "{$description}. {$diagnostic}",
         ];
      };

      // ! Tokens — valid ones per key, a forged one and one for an unpublished key
      $pack = static fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
      $forge = static fn (array $header): string => $pack(json_encode($header, JSON_THROW_ON_ERROR))
         . '.' . $pack(json_encode(['sub' => 'forged', 'exp' => time() + 300], JSON_THROW_ON_ERROR))
         . '.' . $pack('garbage-signature');
      $sign = static function (array $material): string {
         $Signer = new JWT($material['private'], 'RS256');
         $Signer->select(new Key($material['private'], 'RS256', $material['jwk']['kid']));

         return $Signer->sign(['sub' => 'user', 'exp' => time() + 300]);
      };
      $valid = $sign($first);
      $rotated = $sign($second);
      $forged = $forge(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $first['jwk']['kid']]);
      $unknown = $forge(['alg' => 'RS256', 'typ' => 'JWT', 'kid' => 'not-published']);

      // ! A counting origin whose answer a leg can swap
      $origin = static function (int &$calls, Closure &$Answer): Closure {
         return static function () use (&$calls, &$Answer): Response {
            $calls++;
            return $Answer();
         };
      };
      $serve = static fn (string $body): Closure => static fn (): Response => new Response(200, $body);
      $inspect = static function (JWT $Verifier, string $token): string {
         $Verification = $Verifier->inspect($token);

         return $Verification->valid ? 'valid' : ($Verification->failure->name ?? 'none');
      };
      $shape = static fn (mixed $value): string => $value instanceof Failures
         ? "Failures::{$value->name}"
         : (is_object($value) ? $value::class : json_encode($value, JSON_THROW_ON_ERROR));

      // @ A cold worker whose every cache operation throws verifies like one
      //   without a cache — one origin fetch, no exception — and leaves the
      //   cache alone for the cooldown: one read, no write
      $run = static function (null|Outage $Cache, string $URI) use ($origin, $serve, $first, $inspect, $valid, $forged, $shape): string {
         $calls = 0;
         $Answer = $serve($first['body']);
         $Remote = new Remote($URI, $origin($calls, $Answer));
         if ($Cache !== null) {
            $Remote->cache($Cache);
         }
         $Verifier = new JWT($Remote, 'RS256');
         $fetched = $shape($Remote->fetch());
         $resolved = $shape($Remote->resolve($first['jwk']['kid'], 'RS256'));
         $verdicts = "{$inspect($Verifier, $valid)},{$inspect($Verifier, $forged)}";

         return "{$fetched}|{$resolved}|{$verdicts}|calls={$calls}";
      };
      try {
         $Broken = new Outage($all);
         $observed = $run($Broken, 'https://issuer.example/outage/cold');
         $control = $run(null, 'https://issuer.example/outage/cold-control');
         $expected = KeySet::class . '|' . Key::class . '|valid,Signature|calls=1';
         $Record(
            $observed === $expected && $control === $expected
               && $Broken->attempts === ['read' => 1],
            'a cold worker whose cache throws fetches, resolves and inspects like one without a cache',
            "observed={$observed}; control={$control}; expected={$expected}; attempts="
               . json_encode($Broken->attempts, JSON_THROW_ON_ERROR)
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a cold worker whose cache throws', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ The origin is down too: the failure is a verdict, replayed under the
      //   cooldown — the outage never turns into one origin fetch per call, nor
      //   into one cache timeout per call (a hung store stalls the worker)
      try {
         $calls = 0;
         $Answer = static function (): never {
            throw new RuntimeException('origin unreachable');
         };
         $Down = new Outage($all);
         $Remote = new Remote('https://issuer.example/outage/down', $origin($calls, $Answer));
         $Remote->cache($Down);
         $results = [];
         for ($i = 0; $i < 5; $i++) {
            $results[] = $shape($Remote->fetch());
         }
         $Record(
            $calls === 1 && $results === array_fill(0, 5, 'Failures::Network')
               && $Down->attempts === ['read' => 1]
               && $Remote->outage === 'RuntimeException: Redis connection closed or timed out.',
            'with the origin down too, fetch() returns Network and asks the origin and the cache once per cooldown',
            "calls={$calls}; results=" . json_encode($results, JSON_THROW_ON_ERROR) . '; attempts='
               . json_encode($Down->attempts, JSON_THROW_ON_ERROR) . "; outage={$Remote->outage}"
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'with the origin down too', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ A corrupt shared record whose delete throws falls through to the origin
      try {
         $calls = 0;
         $Answer = $serve($first['body']);
         $URI = 'https://issuer.example/outage/corrupt';
         $Corrupt = new Outage(['delete']);
         $Corrupt->store["jwt:jwks:body:v2:RS256:{$URI}"] = 'corrupt-record';
         $Remote = new Remote($URI, $origin($calls, $Answer));
         $Remote->cache($Corrupt);
         $fetched = $shape($Remote->fetch());
         $Record(
            $fetched === KeySet::class && $calls === 1 && ($Corrupt->attempts['delete'] ?? 0) === 1,
            'a corrupt shared record whose delete throws falls through to the origin',
            "fetched={$fetched}; calls={$calls}; attempts=" . json_encode($Corrupt->attempts, JSON_THROW_ON_ERROR)
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a corrupt shared record whose delete throws', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ A write that throws after the origin answered keeps the worker's set
      try {
         $calls = 0;
         $Answer = $serve($first['body']);
         $Unwritable = new Outage(['write']);
         $Remote = new Remote('https://issuer.example/outage/write', $origin($calls, $Answer));
         $Remote->cache($Unwritable);
         $results = [];
         for ($i = 0; $i < 4; $i++) {
            $results[] = $shape($Remote->fetch());
         }
         $Record(
            $calls === 1 && $results === array_fill(0, 4, KeySet::class)
               && ($Unwritable->attempts['write'] ?? 0) === 1,
            'a shared write that throws keeps the origin answer as the worker set',
            "calls={$calls}; results=" . json_encode($results, JSON_THROW_ON_ERROR) . '; attempts='
               . json_encode($Unwritable->attempts, JSON_THROW_ON_ERROR)
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a shared write that throws', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ A fleet claim that throws elects no one: the worker throttles itself,
      //   as without a cache — a rotated key is picked up once per cooldown
      $rotate = static function (null|Outage $Cache, string $URI) use ($origin, $serve, $first, $both, $inspect, $valid, $rotated, $unknown): string {
         $calls = 0;
         $Answer = $serve($first['body']);
         $Remote = new Remote($URI, $origin($calls, $Answer));
         if ($Cache !== null) {
            $Remote->cache($Cache);
         }
         $Verifier = new JWT($Remote, 'RS256');
         $warm = $inspect($Verifier, $valid);
         $Answer = $serve($both);
         $picked = $inspect($Verifier, $rotated);
         $after = $calls;
         $throttled = $inspect($Verifier, $unknown);

         return "{$warm},{$picked}|calls={$after}|{$throttled}|calls={$calls}";
      };
      try {
         $Unclaimable = new Outage(['claim']);
         $observed = $rotate($Unclaimable, 'https://issuer.example/outage/claim');
         $control = $rotate(null, 'https://issuer.example/outage/claim-control');
         $expected = 'valid,valid|calls=2|Key|calls=2';
         $Record(
            $observed === $expected && $control === $expected && ($Unclaimable->attempts['claim'] ?? 0) === 1,
            'a claim that throws refreshes once per worker cooldown, like a worker without a cache',
            "observed={$observed}; control={$control}; expected={$expected}; attempts="
               . json_encode($Unclaimable->attempts, JSON_THROW_ON_ERROR)
         );

         // ? Control: a claim another worker won still holds this worker back
         $Lost = new Outage([], claimed: false);
         $lost = $rotate($Lost, 'https://issuer.example/outage/claim-lost');
         $Record(
            $lost === 'valid,Key|calls=1|Key|calls=1' && ($Lost->attempts['claim'] ?? 0) === 2,
            'a fleet claim another worker won still refuses this worker\'s refresh',
            "lost={$lost}; attempts=" . json_encode($Lost->attempts, JSON_THROW_ON_ERROR)
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a claim that throws', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ The skip lasts one cooldown on the resolver's monotonic clock: no
      //   shared read, write or fleet claim until it ends; then the cache
      //   answers again and `outage` clears
      try {
         $calls = 0;
         $Answer = $serve($first['body']);
         $Clock = new Clock(1_000_000);
         $Flaky = new Outage(['read']);
         $Remote = new Remote('https://issuer.example/outage/skip', $origin($calls, $Answer), cooldown: 60, Clock: $Clock);
         $Remote->cache($Flaky);
         $fetched = $shape($Remote->fetch());
         $unknown = $shape($Remote->resolve('not-published', 'RS256'));
         $during = json_encode($Flaky->attempts, JSON_THROW_ON_ERROR);
         $reason = $Remote->outage;
         $Flaky->fail = [];
         $Clock->advance(59);
         $Remote->refresh();
         $edge = json_encode($Flaky->attempts, JSON_THROW_ON_ERROR);
         $Clock->advance(1);
         $Remote->refresh();
         $after = json_encode($Flaky->attempts, JSON_THROW_ON_ERROR);
         $Record(
            $fetched === KeySet::class && $unknown === 'null' && $calls === 4
               && $during === '{"read":1}' && $edge === '{"read":1}' && $after === '{"read":1,"write":1}'
               && $reason === 'RuntimeException: Redis connection closed or timed out.' && $Remote->outage === '',
            'a cache that threw is skipped for one cooldown, then used again and its outage cleared',
            "fetched={$fetched}; unknown={$unknown}; calls={$calls}; during={$during}; edge={$edge}; "
               . "after={$after}; reason={$reason}; outage={$Remote->outage}"
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a cache that threw is skipped for one cooldown', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ `outage` never carries the credentials of a URL in the cache's message
      try {
         $Leaky = new Outage(['read']);
         $Leaky->reason = 'cannot reach redis://fleet:SYNTH-cache-pw@cache.internal:6379';
         $Remote = new Remote('https://issuer.example/outage/redacted', $serve($first['body']));
         $Remote->cache($Leaky);
         $fetched = $shape($Remote->fetch());
         $Record(
            $fetched === KeySet::class
               && $Remote->outage === 'RuntimeException: cannot reach redis://cache.internal:6379'
               && str_contains($Remote->outage, 'SYNTH-cache-pw') === false,
            'the outage reason is shown with any URL credentials redacted',
            "fetched={$fetched}; outage={$Remote->outage}"
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'the outage reason is redacted', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ The documented fleet recipe on a Redis that refuses connections
      try {
         $calls = 0;
         $Answer = $serve($first['body']);
         $Redis = new Storage(['driver' => 'redis', 'host' => '127.0.0.1', 'port' => 1]);
         $Remote = new Remote('https://issuer.example/outage/vault', $origin($calls, $Answer));
         $Remote->cache(new Vault($Redis, secret: str_repeat('S', 32))); // SYNTH
         $Verifier = new JWT($Remote, 'RS256');
         $verdicts = [$inspect($Verifier, $valid), $inspect($Verifier, $valid)];
         $Record(
            $verdicts === ['valid', 'valid'] && $calls === 1,
            'a Vault on an unreachable Redis verifies through the origin',
            "verdicts=" . json_encode($verdicts, JSON_THROW_ON_ERROR) . "; calls={$calls}"
         );
      }
      catch (Throwable $Exception) {
         $Record(false, 'a Vault on an unreachable Redis', 'threw ' . $Exception::class . ': ' . $Exception->getMessage());
      }

      // @ Yield only after every probe ran
      foreach ($outcomes as $outcome) {
         yield assert(
            assertion: $outcome['passed'],
            description: $outcome['description']
         );
      }
   }
);
