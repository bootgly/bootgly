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
use Closure;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a close the second response asks for waits for the
 * responses held before it.
 *
 * On a real connection over a socket pair, the first response of a
 * pipelined read is held when the second one asks to close the connection
 * — as `Connection: close` (`closeAfterWrite`), or through `finish()` while
 * it is encoded:
 *
 * - the peer reads both responses, in order, and then EOF;
 * - the third request is never decoded;
 * - the connection lingers (RFC 9112 §9.6) instead of closing at once.
 */
return new Test(
   description: 'TCP_Server_CLI: a close asked for while responses are held waits for them',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      /**
       * Read three pipelined requests, the second response running `$Close`
       * while it is encoded; then read what the peer got.
       *
       * @return array{wire:string,EOF:bool,decoded:array<int,string>,lingering:int}
       */
      $read = static function (Closure $Close) use ($Bench): array {
         [$Connection, $Peer] = $Bench->pair('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         Responder::$Hooks[2] = static function (Packages $Package, string $body) use ($Close): string {
            $Close($Package);

            return $body;
         };

         // @
         $Connection->reading($Socket);

         // :
         return [
            'wire' => (string) fread($Peer, 4096),
            'EOF' => fread($Peer, 4096) === '' && feof($Peer),
            'decoded' => $Bench->Framer->decoded,
            'lingering' => $Connection->lingering,
         ];
      };

      try {
         // # `Connection: close`
         $intent = $read(static function (Packages $Package): void {
            $Package->closeAfterWrite = true;
         });

         yield assert(
            assertion: $intent['wire'] === 'R1R2' && $intent['EOF'],
            description: "closeAfterWrite: the peer reads both responses, in order, then EOF (got: {$show($intent['wire'])})"
         );
         yield assert(
            assertion: $intent['decoded'] === ['REQ1REQ2REQ3', 'REQ2REQ3'] && $intent['lingering'] > 0,
            description: "closeAfterWrite: the third request is never decoded, and the connection lingers (got: {$show($intent['decoded'])})"
         );

         // # `finish()` while the second response is encoded
         $finish = $read(static function (Packages $Package): void {
            $Package->finish();
         });

         yield assert(
            assertion: $finish['wire'] === 'R1R2' && $finish['EOF'],
            description: "finish(): the held response counts as owed output — the peer reads both responses, in order, then EOF (got: {$show($finish['wire'])})"
         );
         yield assert(
            assertion: $finish['decoded'] === ['REQ1REQ2REQ3', 'REQ2REQ3'] && $finish['lingering'] > 0,
            description: "finish(): the third request is never decoded, and the connection lingers (got: {$show($finish['decoded'])})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
