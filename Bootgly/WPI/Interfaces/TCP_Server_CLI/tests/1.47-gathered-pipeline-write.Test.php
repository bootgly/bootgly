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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — the responses one read carries for several pipelined
 * requests leave in one write.
 *
 * Three framed requests arrive in one read of a real connection over a
 * scripted socket:
 *
 * - each request is decoded and answered, in order;
 * - the three responses reach the wire in one write call;
 * - the transport counts one write batch of their bytes (`Connections`
 *   stats), and the connection at least one write per response — its
 *   activity signal and the mark of an answered connection;
 * - nothing is held once the read returns.
 */
return new Test(
   description: 'TCP_Server_CLI: the responses of a pipelined read leave in one write',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);
      $Gathered = new ReflectionProperty(Packages::class, 'gathered');
      $Gathering = new ReflectionProperty(Packages::class, 'gathering');

      try {
         $outcome = $Bench->settle(static function () use ($Bench, $Gathered, $Gathering): array {
            $Connection = $Bench->connect('REQ1REQ2REQ3');
            $Socket = $Connection->Socket;

            Connections::$stats = true;
            $batches = Connections::$writes;
            $bytes = Connections::$written;

            // @
            $Connection->reading($Socket);

            // :
            return [
               'decoded' => $Bench->Framer->decoded,
               'calls' => Wire::$calls,
               'batches' => Connections::$writes - $batches,
               'bytes' => Connections::$written - $bytes,
               'writes' => $Connection->writes,
               'held' => [$Gathered->getValue($Connection), $Gathering->getValue($Connection)],
            ];
         });

         yield assert(
            assertion: $outcome['decoded'] === ['REQ1REQ2REQ3', 'REQ2REQ3', 'REQ3'],
            description: "the three pipelined requests are decoded, in order (got: {$show($outcome['decoded'])})"
         );
         yield assert(
            assertion: $outcome['calls'] === ['R1R2R3'],
            description: "the three responses reach the wire in one write call, in order (got: {$show($outcome['calls'])})"
         );
         yield assert(
            assertion: $outcome['batches'] === 1 && $outcome['bytes'] === 6,
            description: "the transport counts one write batch of the 6 bytes (got: {$outcome['batches']} batches, {$outcome['bytes']} bytes)"
         );
         yield assert(
            assertion: $outcome['writes'] >= 3,
            description: "the connection counts at least one write per response (got: {$outcome['writes']})"
         );
         yield assert(
            assertion: $outcome['held'] === ['', false],
            description: "nothing is held once the read returns (got: {$show($outcome['held'])})"
         );
      }
      finally {
         $Bench->restore();
      }
   }
);
