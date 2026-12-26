<?php

namespace Demo\R2Override;


trait SafeOverrideTrait
{
   public function __construct (bool $anonymous = false)
   {}

   public static function connect (string $url, bool $insecure = false): void
   {}
}
