<?php

namespace Demo\R3Cases;


use Bootgly\ABI\Syntax\Relaxation;
use Demo\Edge\BaseRelaxedTrait;
use Demo\Net\Endpoint;


// @ R3S-02: semi-reserved method names `as` and `insteadof` in trait adaptation blocks
trait KeywordRelaxedTrait
{
   public static function as (
      #[Relaxation('bypasses as guard')]
      bool $insecure = false
   ): void
   {}

   public static function insteadof (
      #[Relaxation('bypasses insteadof guard')]
      bool $insecure = false
   ): void
   {}
}

trait KeywordSafeTrait
{
   public static function as (bool $insecure = false): void
   {}

   public static function insteadof (bool $insecure = false): void
   {}
}

class KeywordAliasConsumer
{
   use KeywordRelaxedTrait {
      as as public rawAs;
      KeywordRelaxedTrait::insteadof as public rawIo;
      as as public public;
      KeywordRelaxedTrait::insteadof as public final;
   }
}

class KeywordSafeWinsConsumer
{
   use KeywordSafeTrait, KeywordRelaxedTrait {
      KeywordSafeTrait::as insteadof KeywordRelaxedTrait;
      KeywordSafeTrait::insteadof insteadof KeywordRelaxedTrait;
   }
}

// === ACCEPTED (ZERO issues) ===
// R3S-02: KeywordSafeTrait wins `insteadof` on both `as` and `insteadof`
KeywordSafeWinsConsumer::as(insecure: true);
KeywordSafeWinsConsumer::insteadof(insecure: true);

// === REJECTED (MUST be flagged!) ===
// R3S-02 & R4S-02: aliased `as`, `insteadof`, `public` and `final` methods catch relaxation
KeywordAliasConsumer::rawAs(insecure: true);
KeywordAliasConsumer::rawIo(insecure: true);
KeywordAliasConsumer::public(insecure: true);
KeywordAliasConsumer::final(insecure: true);

// R3S-04: anonymous subclass extending marked Endpoint AND using marked BaseRelaxedTrait reports BaseRelaxedTrait without misattributing Endpoint
new class (anonymous: true) extends Endpoint {
   use BaseRelaxedTrait;
};
