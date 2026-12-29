<?php

namespace Demo\D33Traits;


// @ D33 STOR-M1 & SC-4: separate trait file with ZERO mentions of the marked parent class
trait ParentFactoryTrait
{
   public function __construct ()
   {
      parent::__construct(anonymous: true, origins: ['*']);
   }
}

trait SelfStaticFactoryTrait
{
   public static function makeSelf (): self
   {
      return new self(anonymous: true);
   }

   public static function makeStatic (): static
   {
      return new static(origins: ['*']);
   }
}

trait AnonFactoryTrait
{
   public static function makeAnon (): self
   {
      return new self(anonymous: true);
   }

   public static function callAnon (): void
   {
      self::connect('http://anon.example', insecure: true);
      static::connect('http://anon2.example', insecure: true);
   }

   public static function parenAnon (): self
   {
      return new (self::class)(origins: ['*']);
   }
}
