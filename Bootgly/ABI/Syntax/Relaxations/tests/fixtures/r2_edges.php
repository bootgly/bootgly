<?php

namespace Demo\R2Cases;


use Demo\Edge\BaseRelaxedTrait;
use Demo\Edge\EdgeClient;
use Demo\GlobalNet\GrandGlobal;
use Demo\GlobalNet\SubGlobal;
use Demo\Net\Endpoint;
use Demo\R2Override\SubWithSafeTrait;


class PlainBase {}

class UnrelatedHelper
{
   public function __construct (bool $anonymous = false)
   {}

   public static function connect (string $url, bool $insecure = false): void
   {}
}

trait SafeConnectTrait
{
   public static function connect (string $url, bool $insecure = false): void
   {}
}

// @ R2S-05c: nested trait direct override cuts off inner marked trait
trait OuterSafeTrait
{
   use BaseRelaxedTrait;

   public static function connect (string $url, bool $insecure = false): void
   {}
}

class OuterSafeConsumer
{
   use OuterSafeTrait;
}

// @ R2S-05b: `insteadof` conflict resolution
class SafeWinsConsumer
{
   use SafeConnectTrait, BaseRelaxedTrait {
      SafeConnectTrait::connect insteadof BaseRelaxedTrait;
   }
}

class RelaxedWinsConsumer
{
   use SafeConnectTrait, BaseRelaxedTrait {
      BaseRelaxedTrait::connect insteadof SafeConnectTrait;
   }
}

// @ R2S-05a: trait `as` method aliases (both static method and constructor)
class AliasConsumer
{
   use BaseRelaxedTrait {
      connect as public rawConnect;
      __construct as private initRelaxed;
   }

   public function __construct ()
   {
      self::initRelaxed(anonymous: true);
   }
}

// @ R2S-03: typed class constant named `use` must NOT fool trait `use` parser
class PlainConstUse
{
   public const string use = BaseRelaxedTrait::class;

   public static function __callStatic (string $name, array $args): void
   {}
}

class BypassSub extends Endpoint
{
   public const string use = UnrelatedHelper::class;
}

// @ M_R2_10d: standalone same-file trait consumer (file NEVER passed to Pass 1)
class LocalTraitUser
{
   use BaseRelaxedTrait;
}

// === ACCEPTED (must produce ZERO issues) ===
// M_R2_06b: cross-form ::class <-> FQCN string equivalence
new EdgeClient(driver: 'Demo\Edge\DefaultDriver');
// R2S-03: typed const `use = BaseRelaxedTrait::class` does NOT mix trait
PlainConstUse::connect('http://a.test', insecure: true);
// R2S-05b/c: SafeWinsConsumer & OuterSafeConsumer override BaseRelaxedTrait::connect
SafeWinsConsumer::connect('http://a.test', insecure: true);
OuterSafeConsumer::connect('http://a.test', insecure: true);
// R2S-08: cross-file unmarked SafeOverrideTrait overrides Endpoint::__construct & connect
new SubWithSafeTrait(anonymous: true);
SubWithSafeTrait::connect('http://a.test', insecure: true);

// === REJECTED (every call below MUST be flagged!) ===
new SubGlobal(anonymous: true);
SubGlobal::connect('http://a.test', insecure: true);
new GrandGlobal(anonymous: true);
new BypassSub(anonymous: true);
BypassSub::connect('http://a.test', insecure: true);
new class (anonymous: true) {
   use BaseRelaxedTrait;
};
new class (anonymous: true) extends PlainBase {
   use BaseRelaxedTrait;
};
AliasConsumer::rawConnect('http://a.test', insecure: true);
RelaxedWinsConsumer::connect('http://a.test', insecure: true);
new LocalTraitUser(anonymous: true);
