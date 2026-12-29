<?php

namespace Demo\D33Cases;


use Demo\D33Traits\AnonFactoryTrait;
use Demo\D33Traits\ParentFactoryTrait;
use Demo\D33Traits\SelfStaticFactoryTrait;
use Demo\Net\Endpoint;


class ChildViaParentTrait extends Endpoint
{
   use ParentFactoryTrait;
}

class ChildViaSelfStaticTrait extends Endpoint
{
   use SelfStaticFactoryTrait;
}

$anon = new class extends Endpoint {
   use AnonFactoryTrait;
};

// === ACCEPTED (ZERO issues) ===
// Safe defaults through parenthesized dynamic class expressions
new (Endpoint::class)(anonymous: false, origins: []);
(Endpoint::class)::connect('https://app.example', insecure: false);

// === REJECTED (MUST be flagged!) ===
// D33 STOR-M2 & M8g: parenthesized and double-parenthesized static class expressions
new (Endpoint::class)(anonymous: true, origins: ['*']);
new ((Endpoint::class))(anonymous: true);
new (\Demo\Net\Endpoint::class)(anonymous: true);
new ('Demo\\Net\\Endpoint')(anonymous: true);
new ('\\Demo\\Net\\Endpoint')(origins: ['*']);
(Endpoint::class)::connect('http://app.example', insecure: true);
('Demo\\Net\\Endpoint')::connect('http://app.example', insecure: true);
('\\Demo\\Net\\Endpoint')::connect('http://app.example', insecure: true);

// D33 SC-3: parenthesized static call after control-structure `)` or statement block `}`
if (true) (Endpoint::class)::connect('http://if.example', insecure: true);
if (true) {} (Endpoint::class)::connect('http://block.example', insecure: true);
foreach ([1] as $_) ('Demo\\Net\\Endpoint')::connect('http://for.example', insecure: true);

class ParenSelfSub extends Endpoint
{
   public static function spawn (): self
   {
      return new (self::class)(anonymous: true);
   }
}
