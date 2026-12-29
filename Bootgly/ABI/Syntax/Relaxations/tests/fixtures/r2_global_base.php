<?php

use Bootgly\ABI\Syntax\Relaxation;


class GlobalGate
{
   public function __construct (
      #[Relaxation('accepts unauthenticated global gate')]
      bool $anonymous = false
   )
   {}

   public static function connect (
      string $url,
      #[Relaxation('allows plaintext global gate')]
      bool $insecure = false
   ): void
   {}
}
