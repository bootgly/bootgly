<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\tests;


use function strlen;
use Closure;

use Bootgly\WPI\Endpoints\Servers\Encoder;
use Bootgly\WPI\Endpoints\Servers\Packages;


/**
 * Shared encoder fixture of the gathered-write specs: the n-th response is
 * `R<n>`, unless a hook for it — which may also act on the Package — turns
 * it into another one.
 */
final class Responder implements Encoder
{
   /** How many responses were encoded. */
   public static int $responses = 0;
   /**
    * By response ordinal (1-based): `fn (Packages $Package, string $body): string`.
    *
    * @var array<int,Closure>
    */
   public static array $Hooks = [];


   /**
    * Start over: no response encoded, no hook.
    */
   public static function reset (): void
   {
      self::$responses = 0;
      self::$Hooks = [];
   }

   public static function encode (Packages $Package, null|int &$length): string
   {
      $ordinal = ++self::$responses;
      $body = "R{$ordinal}";

      // @
      $Hook = self::$Hooks[$ordinal] ?? null;
      if ($Hook !== null) {
         $body = $Hook($Package, $body);
      }
      $length = strlen($body);

      // :
      return $body;
   }
}
