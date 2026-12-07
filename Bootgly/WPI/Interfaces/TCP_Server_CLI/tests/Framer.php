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


use function count;
use Closure;

use Bootgly\WPI\Endpoints\Servers\Decoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Packages;


/**
 * Shared decoder fixture of the gathered-write specs: fixed 4-byte framing
 * (`REQ1`, `REQ2`, …), each request complete on its own, a shorter tail
 * incomplete. A hook per request may act on the Package — reject, close —
 * and answer another state.
 */
final class Framer implements Decoder
{
   /**
    * The buffer each decode() call got, in order.
    *
    * @var array<int,string>
    */
   public array $decoded = [];
   /**
    * By request ordinal (1-based): `fn (Packages $Package): null|States`,
    * run once the request is consumed; `null` keeps it complete.
    *
    * @var array<int,Closure>
    */
   public array $Hooks = [];


   public function decode (Packages $Package, string $buffer, int $size): States
   {
      $this->decoded[] = $buffer;

      // ? An incomplete tail: nothing consumed
      if ($size < 4) {
         $Package->consumed = 0;

         return States::Incomplete;
      }

      $Package->consumed = 4;

      // @
      $Hook = $this->Hooks[count($this->decoded)] ?? null;
      $State = $Hook === null ? null : $Hook($Package);

      // :
      return $State ?? States::Complete;
   }
}
