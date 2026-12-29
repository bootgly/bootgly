<?php

namespace Demo\Edge {
   use Attribute;
   use SensitiveParameter;

   use Bootgly\ABI\Syntax\Relaxation;

   const DEFAULT_CIPHER = 'AES-256-GCM';

   #[Attribute(Attribute::TARGET_ALL)]
   class WithCallback
   {
      public function __construct (public mixed $fn)
      {}
   }

   class DefaultDriver {}
   class AlternateDriver {}

   class EdgeClient
   {
      public const string DEFAULT = 'strict';
      public const bool DEFAULT_ANON = false;

      private static array $pool = [];

      public function __construct (
         public readonly mixed $onError = static function (#[SensitiveParameter] string $secret): void {},
         #[Relaxation('accepts unauthenticated clients')]
         public readonly bool $anonymous = self::DEFAULT_ANON,
         #[Relaxation('changes policy')]
         public readonly string $policy = self::DEFAULT,
         #[Relaxation('changes driver')]
         public readonly string $driver = DefaultDriver::class,
         #[Relaxation('widens trusted proxies')]
         public readonly array $proxies = ['127.0.0.1', '::1'],
         #[Relaxation('changes TLS verify map')]
         public readonly array $map = ['verify_peer' => true],
         #[WithCallback(static function (#[SensitiveParameter] string $s): void {}), Relaxation('disables TLS verify')]
         public readonly bool $verify = true,
         #[Relaxation('changes cipher')]
         public readonly string $cipher = namespace\DEFAULT_CIPHER
      )
      {}

      public static function &connect (
         string $url,
         #[Relaxation('allows plaintext HTTP')]
         bool $insecure = false
      ): array
      {
         return self::$pool;
      }

      public static function create (): static
      {
         return new static(anonymous: static::DEFAULT_ANON);
      }
   }

   class HookedClient
   {
      public function __construct (
         #[Relaxation('allows cross-origin')]
         public array $origins = [] {
            set => $value;
         },
         #[Relaxation('accepts unauthenticated')]
         public private(set) bool $anonymous = false
      )
      {}
   }

   trait BaseRelaxedTrait
   {
      public function __construct (
         #[Relaxation('trait accepts unauthenticated')]
         bool $anonymous = false
      )
      {}

      public static function connect (
         string $url,
         #[Relaxation('trait allows plaintext HTTP')]
         bool $insecure = false
      ): void
      {}
   }
}

namespace Demo\ShadowTrait {
   trait Endpoint
   {}
}
