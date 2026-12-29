<?php

namespace Demo\Net {
   use SensitiveParameter;

   use Bootgly\ABI\Syntax\Relaxation;
   use Bootgly\ABI\Syntax\Relaxation as Relax;

   class Endpoint
   {
      public const string DEFAULT_POLICY = "default-src 'self'";

      public function __construct (
         #[Relaxation('accepts unauthenticated clients')]
         bool $anonymous = false,
         #[Relaxation(description: 'allows cross-origin pages')]
         array $origins = [],
         #[SensitiveParameter, Relaxation('disables TLS verification')]
         bool $verify = true,
         #[Relaxation]
         null|string $algorithm = 'RS256',
         #[Relaxation]
         string $policy = self::DEFAULT_POLICY,
         int $timeout = 30
      )
      {}

      public static function connect (
         string $url,
         #[Relaxation('allows plaintext HTTP')]
         bool $insecure = false,
         #[Relaxation]
         int $depth = 0
      ): void
      {}

      public static function require (
         string $url,
         #[Relaxation('allows non-public addresses')]
         bool $allowPrivate
      ): void
      {}
   }

   class Aliased
   {
      public function __construct (
         #[Relax('aliased attribute')]
         bool $flag = false
      )
      {}
   }

   class FullyQualified
   {
      public function __construct (
         #[\Bootgly\ABI\Syntax\Relaxation('fqcn attribute')]
         bool $open = false
      )
      {}
   }

   class Inherited extends Endpoint
   {}

   class Overridden extends Endpoint
   {
      public function __construct (bool $anonymous = false)
      {
         parent::__construct();
      }
   }
}

namespace Demo\Other {
   use Attribute;

   #[Attribute(Attribute::TARGET_PARAMETER)]
   final class Relaxation
   {}

   class Endpoint
   {
      public function __construct (
         #[Relaxation]
         bool $fake = false
      )
      {}
   }

   class Upgrade
   {
      public function __construct (bool $anonymous = false)
      {}
   }
}
