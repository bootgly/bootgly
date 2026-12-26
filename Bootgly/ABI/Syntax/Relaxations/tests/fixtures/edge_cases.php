<?php

namespace Demo\EdgeCalls;


use const Demo\Edge\DEFAULT_CIPHER;
use SensitiveParameter;

use Demo\Edge\AlternateDriver;
use Demo\Edge\DefaultDriver;
use Demo\Edge\EdgeClient;
use Demo\Edge\HookedClient;
use Demo\EdgeSub\AliasedCrossSub;
use Demo\EdgeSub\CrossFileGrandchild;
use Demo\EdgeSub\CrossFileSub;
use Demo\EdgeTraits\TraitConsumer;
use Demo\Net\Endpoint;
use Demo\Net\{Aliased, Endpoint as GroupedEP};


class Router
{
   public static function use (mixed $value): void
   {}
}

function helper (string $use): void
{}

function runWith (string $class, callable $cb): void
{
   $cb();
}

// @ R1S-01: top-level `Foo::use()` and `helper(use:)` must NOT hijack `use` imports
Router::use(new \Demo\Other\Endpoint());
helper(use: \Demo\Other\Endpoint::class);

// @ M_CTX_06: top-level closure `use ($var)` must NOT corrupt `use` imports
$captured = 1;
$Closure = static function () use ($captured): int {
   return $captured;
};

// @ M_CTX_07: class-body trait `use` must NOT overwrite top-level `use Demo\Net\Endpoint`
class TraitHost
{
   use \Demo\ShadowTrait\Endpoint;
}

// @ Accepted secure defaults (must produce ZERO issues):
//   R1S-06/R1T-M1 (`::DEFAULT`, `::class`), R1S-05 (exact arrays), R1S-09 (hooked property),
//   M_CTX_04 (`use const DEFAULT_CIPHER`), M_IDX_06 (same-file override), M_ANZ_11 (`$this->prop::connect`)
new EdgeClient(
   anonymous: EdgeClient::DEFAULT_ANON,
   policy: EdgeClient::DEFAULT,
   driver: DefaultDriver::class,
   proxies: ['127.0.0.1', '::1'],
   map: ['verify_peer' => true],
   verify: true,
   cipher: DEFAULT_CIPHER
);
new HookedClient(origins: [], anonymous: false);
new TraitConsumer(anonymous: false);
TraitConsumer::connect('https://a.test', insecure: false);

class LocalOverridden extends GroupedEP
{
   public function __construct (bool $anonymous = false)
   {
      parent::__construct();
   }
}
new LocalOverridden(anonymous: true);

class DynamicPropHost
{
   public string $GroupedEP = \Demo\Other\Endpoint::class;

   public function run (): void
   {
      $this->GroupedEP::connect('http://a.test', insecure: true);
   }
}

// @ Rejected cases (every single line below MUST be flagged!):
new Endpoint(anonymous: true);                                              // R1S-01 + M_CTX_06 + M_CTX_07
new GroupedEP(anonymous: true);                                             // M_CTX_02 group use alias
new EdgeClient(anonymous: true, verify: false);                             // R1S-02 (default closure attr + multi-attr)
new EdgeClient(policy: 'loose', driver: AlternateDriver::class);            // R1S-06/R1T-M1 non-default
new EdgeClient(proxies: ['127.0.0.1,string:::1'], map: ['verify_peer=>bool:true']); // R1S-05 collision bypass
new EdgeClient(cipher: 'RC4');                                              // M_CTX_04 non-default
$Ref = &EdgeClient::connect('http://a.test', insecure: true);               // R1S-07 return-by-ref
new HookedClient(origins: ['*'], anonymous: true);                          // R1S-09 hooked non-default
new TraitConsumer(anonymous: true);                                         // R1S-10 trait constructor
TraitConsumer::connect('http://a.test', insecure: true);                    // R1S-10 trait static method
new CrossFileSub(anonymous: true);                                          // M_IDX_02 cross-file subclass
new CrossFileGrandchild(anonymous: true);                                   // M_IDX_02 2-level cross-file subclass
new AliasedCrossSub(anonymous: true);                                       // M_IDX_02 aliased cross-file subclass

// @ R1S-02c: anonymous subclass with #[SensitiveParameter] in constructor arg closure
$AnonAttr = new class (static function (#[SensitiveParameter] string $s): void {}) extends GroupedEP {
   public function __construct (callable $fn)
   {
      parent::__construct(anonymous: true);                                 // R1S-02c
   }
};

// @ R1S-03: named argument `class:` + closure and return-by-ref `&class()` inside subclass
class GuardedSub extends GroupedEP
{
   public function __construct ()
   {
      runWith(class: 'ws', cb: function () {
         parent::__construct(anonymous: true);                              // R1S-03a
         self::connect('http://a.test', insecure: true);                    // R1S-03a
      });
   }

   public function &class (): mixed
   {
      $value = null;
      parent::connect('http://a.test', insecure: true);                     // R1S-03b
      return $value;
   }
}

// @ R1S-08: `self::`, `static::`, `new self(...)`, `new static(...)` inside anonymous subclass
$AnonSelf = new class extends GroupedEP {
   public function trigger (): GroupedEP
   {
      self::connect('http://a.test', insecure: true);                       // R1S-08
      static::connect('http://a.test', depth: 2);                           // R1S-08
      $One = new self(anonymous: true);                                     // R1S-08
      $Two = new static(origins: ['*']);                                    // R1S-08
      return $One;
   }
};
