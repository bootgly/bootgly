<?php

namespace Demo\R2Hooks;


use Bootgly\ABI\Syntax\Relaxation;
use Demo\Edge\DefaultDriver;


class HookedConstClient
{
   public const string MATCH = 'strict';
   public const string FUNCTION = 'safe';

   public function __construct (
      #[Relaxation('no default hooked')]
      public bool $anonymous {
         set => $this->anonymous = $value;
      },
      #[Relaxation('changes driver')]
      public string $driver = DefaultDriver::class {
         set => $value;
      },
      #[Relaxation('changes mode')]
      public string $mode = self::MATCH {
         set => $value;
      },
      #[Relaxation('changes fn')]
      public string $fn = self::FUNCTION {
         set => $value;
      }
   )
   {}
}

class HookedClosureClient
{
   public function __construct (
      public mixed $cb = static function () { return 1; } {
         get => $this->cb;
      },
      #[Relaxation('after closure hook')]
      public bool $anonymous = false
   )
   {}
}

new HookedConstClient(
   driver: DefaultDriver::class,
   mode: HookedConstClient::MATCH,
   fn: HookedConstClient::FUNCTION,
   anonymous: false
);
new HookedClosureClient(anonymous: true);
