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


use function array_fill;
use function assert;
use function count;
use function json_encode;
use function max;
use function str_pad;
use function str_repeat;
use Closure;
use ReflectionClassConstant;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a response that a stalled peer could not leave pending
 * is never held: it is written at once, and its refusal stops the read
 * before the requests after it are decoded, as without the gather.
 *
 * Three pipelined requests; the second response is 32 bytes:
 *
 * - a pending cap that only the first response passes, on a socket that
 *   takes nothing: the first is held, the second is written at once behind
 *   it, the refusal closes the connection, and the third request is never
 *   decoded;
 * - a pending cap that each of a 40-byte first response and a 10-byte
 *   second one passes alone, but not the two together, on the same socket:
 *   the held bytes count, so the second is written at once and the read
 *   stops the same way;
 * - a worker budget of 0 on the same socket: not even the first response is
 *   held, and the read stops at it;
 * - a worker budget that another owner has nearly spent, room for the first
 *   response only, on the same socket: the room is under what a whole
 *   gather weighs, so each response is weighed, and the read stops at the
 *   second as with the pending cap;
 * - control, the first pending cap on a socket that takes everything: the
 *   first two responses leave in one write, the third is held and leaves
 *   when the read ends, and the connection keeps no reservation.
 *
 * And the bound below which a response is weighed (`GATHER_WEIGHT`): what
 * a whole gather weighs, the most any held bytes can weigh.
 */
return new Test(
   description: 'TCP_Server_CLI: a response the pending caps would refuse is not held, and its refusal stops the read',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);
      $pendingCap = TCPServer::$maxPendingBytes;
      $workerCap = TCPServer::$maxWorkerPendingBytes;
      $dots = str_repeat('.', 30);
      // ! A socket that takes nothing: every write call refused
      $stalled = array_fill(0, 8, 0);

      $padded = static fn (int $bytes): Closure => static fn (Packages $Package, string $body): string => str_pad($body, $bytes, '.');

      /**
       * Read three pipelined requests over a socket that accepts the
       * writes as `$script` says, each response shaped by its hook — the
       * second one 32 bytes long by default.
       *
       * @param array<int,null|int> $script
       * @param array<int,Closure> $hooks
       *
       * @return array{decoded:int,written:string,calls:int,closed:bool,retained:int,ledger:int}
       */
      $read = static function (array $script, array $hooks = []) use ($Bench, $padded): array {
         $Connection = $Bench->connect('REQ1REQ2REQ3', $script);
         Responder::$Hooks = $hooks + [2 => $padded(32)];
         $ledger = TCPServer::$pendingBytes;

         // @
         $Connection->reading($Connection->Socket);

         // :
         return [
            'decoded' => count($Bench->Framer->decoded),
            'written' => Wire::$written,
            'calls' => count(Wire::$calls),
            'closed' => $Connection->status === Connections::STATUS_CLOSED,
            'retained' => $Connection->Buffers->retained,
            'ledger' => TCPServer::$pendingBytes - $ledger,
         ];
      };

      try {
         // # A pending cap only the first response passes, a socket that takes nothing
         TCPServer::$maxPendingBytes = Buffers::weigh(2);
         $refused = $read($stalled);

         yield assert(
            assertion: $refused['decoded'] === 2 && $refused['written'] === '' && $refused['closed'] === true,
            description: "pending cap: the second response is written at once, its refusal closes the connection, and the third request is never decoded (got: {$show($refused)})"
         );

         // # A pending cap each response passes alone, but not the held bytes
         //   with the next, a socket that takes nothing
         TCPServer::$maxPendingBytes = Buffers::weigh(40);
         $summed = $read($stalled, [1 => $padded(40), 2 => $padded(10)]);

         yield assert(
            assertion: $summed['decoded'] === 2 && $summed['written'] === '' && $summed['closed'] === true,
            description: "held bytes count: the second response is written at once, and the third request is never decoded (got: {$show($summed)})"
         );

         // # A worker budget of 0, a socket that takes nothing
         TCPServer::$maxPendingBytes = $pendingCap;
         TCPServer::$maxWorkerPendingBytes = 0;
         $exhausted = $read($stalled);

         yield assert(
            assertion: $exhausted['decoded'] === 1 && $exhausted['written'] === '' && $exhausted['closed'] === true,
            description: "worker budget: the first response is not held, and its refusal stops the read at it (got: {$show($exhausted)})"
         );

         // # A worker budget another owner has nearly spent, a socket that takes nothing
         TCPServer::$maxWorkerPendingBytes = $workerCap;
         $Owner = new Buffers;
         $Owner->reserve($workerCap - TCPServer::$pendingBytes - Buffers::weigh(2));
         try {
            $spent = $read($stalled);
         }
         finally {
            $Owner->release();
         }

         yield assert(
            assertion: $spent['decoded'] === 2 && $spent['written'] === '' && $spent['closed'] === true,
            description: "spent worker budget: the first response is held, the second is written at once, and the third request is never decoded (got: {$show($spent)})"
         );

         // # Control: the same pending cap, a socket that takes everything
         TCPServer::$maxWorkerPendingBytes = $workerCap;
         TCPServer::$maxPendingBytes = Buffers::weigh(2);
         $healthy = $read([]);

         yield assert(
            assertion: $healthy === ['decoded' => 3, 'written' => "R1R2{$dots}R3", 'calls' => 2, 'closed' => false, 'retained' => 0, 'ledger' => 0],
            description: "control: the first two responses leave in one write, the third is held until the read ends, and nothing stays reserved (got: {$show($healthy)})"
         );

         // # The bound below which a response is weighed
         $bound = (int) new ReflectionClassConstant(Packages::class, 'GATHER')->getValue();
         $weight = (int) new ReflectionClassConstant(Packages::class, 'GATHER_WEIGHT')->getValue();
         $heaviest = 0;
         // @@
         for ($bytes = 1; $bytes <= $bound; $bytes++) {
            $heaviest = max($heaviest, Buffers::weigh($bytes));
         }

         yield assert(
            assertion: $weight === Buffers::weigh($bound) && $heaviest === $weight,
            description: "GATHER_WEIGHT is what a whole gather weighs, and no shorter one weighs more (got: {$show(['weight' => $weight, 'weigh' => Buffers::weigh($bound), 'heaviest' => $heaviest])})"
         );
      }
      finally {
         TCPServer::$maxPendingBytes = $pendingCap;
         TCPServer::$maxWorkerPendingBytes = $workerCap;
         $Bench->restore();
      }
   }
);
