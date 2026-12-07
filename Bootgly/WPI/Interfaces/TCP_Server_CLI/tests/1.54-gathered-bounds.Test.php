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


use function array_map;
use function assert;
use function json_encode;
use function str_repeat;
use function strlen;
use function usleep;
use Closure;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — what is held is bounded in bytes (64 KiB) and in age
 * (1 ms since its first byte was held). A response past either bound is
 * written at once, behind what is held, in the same write; the next one
 * starts a new gather. A response larger than the byte bound is not copied
 * to join what is held: that leaves in a write of its own, in front of it.
 *
 * - bytes: three 40 KiB responses leave as the first two in one write (the
 *   second would take the gather past 64 KiB) and the third alone;
 * - age: a second response encoded 2 ms after the first was held leaves
 *   with it at once, and the third alone;
 * - the byte bound is inclusive: two 32 KiB responses fill the gather
 *   exactly, and the third leaves behind them, in the same write;
 * - a 72 KiB response: the held first response leaves alone, the 72 KiB
 *   one in a write of its own, and the third starts a new gather.
 */
return new Test(
   description: 'TCP_Server_CLI: the gathered responses are bounded in bytes and in age',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      /**
       * Read three pipelined requests, the responses produced by `$Hooks`.
       *
       * @param array<int,Closure> $Hooks
       *
       * @return array{calls:array<int,int>,written:string}
       */
      $read = static function (array $Hooks) use ($Bench): array {
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         Responder::$Hooks = $Hooks;

         // @
         $Connection->reading($Socket);

         // :
         return [
            'calls' => array_map(strlen(...), Wire::$calls),
            'written' => Wire::$written,
         ];
      };

      $first = str_repeat('a', 40_960);
      $second = str_repeat('b', 40_960);
      $third = str_repeat('c', 40_960);
      $half = str_repeat('h', 32_768);
      $large = str_repeat('l', 73_728);

      try {
         // # Bytes
         $bytes = $Bench->settle(static fn (): array => $read([
            1 => static fn (): string => $first,
            2 => static fn (): string => $second,
            3 => static fn (): string => $third,
         ]));

         yield assert(
            assertion: $bytes['calls'] === [81_920, 40_960] && $bytes['written'] === "{$first}{$second}{$third}",
            description: "bytes: a response that would take the gather past 64 KiB leaves at once, behind it, in the same write; the next starts a new gather (got: {$show($bytes['calls'])})"
         );

         // # Age
         $age = $read([
            2 => static function (Packages $Package, string $body): string {
               // ! Encoded 2 ms after the first response was held
               usleep(2_000);

               return $body;
            },
         ]);

         yield assert(
            assertion: $age['calls'] === [4, 2] && $age['written'] === 'R1R2R3',
            description: "age: a response encoded 2 ms after the gather began leaves at once behind it (got: {$show($age['calls'])})"
         );

         // # The byte bound is inclusive
         $full = $Bench->settle(static fn (): array => $read([
            1 => static fn (): string => $half,
            2 => static fn (): string => $half,
         ]));

         yield assert(
            assertion: $full['calls'] === [65_538],
            description: "inclusive: two 32 KiB responses fill the gather exactly, and the third leaves behind them in the same write (got: {$show($full['calls'])})"
         );

         // # A response larger than the byte bound
         $past = $Bench->settle(static fn (): array => $read([
            2 => static fn (): string => $large,
         ]));

         yield assert(
            assertion: $past['calls'] === [2, 73_728, 2] && $past['written'] === "R1{$large}R3",
            description: "larger than the bound: the held response leaves alone, then the large one uncopied, then the next (got: {$show($past['calls'])})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
