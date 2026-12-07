<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function assert;
use function feof;
use function fread;
use function json_encode;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a rejection leaves behind the responses held before it.
 *
 * On a real connection over a socket pair, the decoder rejects the third
 * request of a pipelined read while the first two responses are held:
 *
 * - the peer reads both responses, then the rejection, then EOF;
 * - the connection lingers (RFC 9112 §9.6) instead of closing at once.
 */
return new Test(
   description: 'TCP_Server_CLI: a rejection leaves behind the responses held before it',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      try {
         [$Connection, $Peer] = $Bench->pair('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         // ! The third request is refused
         $Bench->Framer->Hooks[3] = static function (Packages $Package): States {
            $Package->reject('ERR');

            return States::Rejected;
         };

         // @
         $Connection->reading($Socket);

         $wire = (string) fread($Peer, 4096);
         $EOF = fread($Peer, 4096) === '' && feof($Peer);

         yield assert(
            assertion: $wire === 'R1R2ERR' && $EOF,
            description: "the peer reads both responses, then the rejection, then EOF (got: {$show($wire)})"
         );
         yield assert(
            assertion: $Connection->rejected && $Connection->lingering > 0,
            description: 'the rejected connection lingers instead of closing at once'
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
