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
use function json_encode;
use ReflectionProperty;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a short write of the gathered responses defers only the
 * unsent suffix, once.
 *
 * The socket takes 3 bytes of the first write and refuses the rest:
 *
 * - at the end of the read: the unsent suffix of the gathered responses is
 *   the ordered writer's (the write watcher and its deadline armed, the
 *   suffix alone charged), nothing stays held, and the write-ready resume
 *   completes the wire with no byte written twice;
 * - ahead of an interim write: the held response leaves in front of it,
 *   the suffix of that write is owed, and the next response drains behind
 *   it — again with no byte written twice.
 */
return new Test(
   description: 'TCP_Server_CLI: a short write of gathered responses defers only the unsent suffix, once',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);
      $Gathered = new ReflectionProperty(Packages::class, 'gathered');
      $Deadline = new ReflectionProperty(Packages::class, 'writeDeadlineNS');

      try {
         // # At the end of the read
         $flushed = $Bench->settle(static function () use ($Bench, $Gathered, $Deadline): array {
            $Connection = $Bench->connect('REQ1REQ2REQ3', [3, 0]);
            $Socket = $Connection->Socket;

            // @
            $Connection->reading($Socket);

            $stalled = [
               'written' => Wire::$written,
               'pending' => $Connection->pendingBuffer,
               'watched' => $Connection->writeRegistered && $Deadline->getValue($Connection) > 0,
               'retained' => $Connection->Buffers->retained,
               'held' => $Gathered->getValue($Connection),
            ];

            // @ The event loop signals the socket writable
            $Connection->writing($Socket);

            // :
            return [
               'stalled' => $stalled,
               'written' => Wire::$written,
               'pending' => $Connection->pendingBuffer,
               'watched' => $Connection->writeRegistered,
            ];
         });

         yield assert(
            assertion: $flushed['stalled']['written'] === 'R1R'
               && $flushed['stalled']['pending'] === '2R3'
               && $flushed['stalled']['held'] === '',
            description: "end of the read: the ordered writer owes the unsent suffix alone, nothing stays held (got: {$show($flushed['stalled'])})"
         );
         yield assert(
            assertion: $flushed['stalled']['watched']
               && $flushed['stalled']['retained'] === Buffers::weigh(3),
            description: "end of the read: the write watcher and its deadline are armed, and only the suffix is charged (got: {$show($flushed['stalled'])})"
         );
         yield assert(
            assertion: $flushed['written'] === 'R1R2R3'
               && $flushed['pending'] === ''
               && $flushed['watched'] === false,
            description: "end of the read: the resume completes the wire with no byte written twice (got: {$show($flushed['written'])})"
         );

         // # Ahead of an interim write
         $Connection = $Bench->connect('REQ1REQ2REQ3', [3, 0]);
         $Socket = $Connection->Socket;
         Responder::$Hooks[2] = static function (Packages $Package, string $body): string {
            $Socket = $Package->Connection->Socket;
            $Package->writing($Socket, 3, '103');

            return $body;
         };

         // @
         $Connection->reading($Socket);

         yield assert(
            assertion: Wire::$calls === ['R11', '', '03R2', 'R3']
               && Wire::$written === 'R1103R2R3'
               && $Connection->pendingBuffer === '',
            description: "interim write: the held response leaves in front of it, its suffix drains behind, no byte written twice (got: {$show(Wire::$calls)})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
