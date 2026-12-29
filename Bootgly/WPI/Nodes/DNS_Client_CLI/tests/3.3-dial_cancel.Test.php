<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\DNS_Client_CLI\Tests\Cancel;


use function assert;
use function class_exists;
use function count;
use function getenv;
use function json_encode;
use Fiber;
use Throwable;

use Bootgly\ABI\Data\DNS;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Nodes\DNS_Client_CLI;
use Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures\Harness;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Timeout;
use Io\Poll\Context;


return new Test(
   description: 'DNS_Client_CLI under a dial, on Select and on Poll: a deferral timeout thrown into the parked lookup unwinds the dial',
   test: function () {
      // ! The loops this spec runs on: `Select` always, `Poll` where PHP ships `Io\Poll` (8.6+);
      //   `BOOTGLY_REQUIRE_IO_POLL=1` turns a missing `Io\Poll` into a failure
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      yield assert(
         assertion: class_exists(Context::class) || getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
         description: 'Io\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it'
      );

      // @@ The same dial on each loop: its own nameserver, its own loop
      foreach ($Loops as $Loop) {
         $name = $Loop === Poll::class ? 'Poll' : 'Select';
         $Harness = Harness::start('dns-dial-cancel');
         $NS = $Harness->Nameserver;

         try {
            // ! The nameserver holds its answers 2 seconds
            $NS->script('held.test', DNS::TYPE_A, ['answers' => [['held.test', DNS::TYPE_A, 60, '127.0.0.1']], 'delay' => 2.0]);
            $NS->script('held.test', DNS::TYPE_AAAA, ['answers' => [], 'delay' => 2.0]);
            $DNS = new DNS_Client_CLI()->configure($Harness->configure(['timeout' => 3, 'hostname' => 'cancel.example']));

            $Upstream = null;
            $Caught = null;
            $Parked = null;
            $resumed = false;
            $unwound = false;
            Harness::run([
               static function () use (&$Upstream, &$Caught, &$Parked, &$resumed): void {
                  $Parked = Fiber::getCurrent();
                  // ! A live deferred context, as defer() opens one
                  $Token = Cancellation::open($Parked);
                  try {
                     $Upstream->request('GET', '/');
                     $resumed = true;
                  }
                  catch (Throwable $Throwable) {
                     $Caught = $Throwable;
                  }
                  $Token->finish();
               },
            ], 4.0, static function (Select|Poll $Event) use (&$Upstream, $DNS, $NS, &$Parked, &$Caught, &$unwound): void {
               // ! The resource on this loop, resolving through the node, parking on the loop
               $Upstream = new HTTP(host: 'held.test', port: 9, connectTimeout: 3, timeout: 3);
               $Upstream->Client->Resolution = $DNS->resolve(...);
               $Upstream->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));

               // ! The deferral's budget ends while the lookup is parked: once the nameserver holds both of its
               //   questions, not at a time the machine may miss
               $thrown = false;
               $Event->repeat(0.01, static function () use ($NS, &$Parked, &$Caught, &$unwound, &$thrown): void {
                  if (
                     $thrown
                     || $Parked instanceof Fiber === false
                     || $Parked->isSuspended() === false
                     || count($NS->log()) < 2
                  ) {
                     return;
                  }
                  $thrown = true;
                  $Parked->throw(new Timeout(0.3));
                  // ! `throw()` is back when the Fiber ends or parks again: a dial that unwinds at once is done
                  $unwound = $Caught instanceof Timeout;
               });
            }, $Loop);

            $asked = count($NS->log());
            yield assert(
               assertion: $unwound && $resumed === false && $asked === 2,
               description: "[{$name}] the Timeout reaches the deferral from inside the lookup: "
                  . json_encode([$Caught === null ? null : [$Caught::class, $Caught->getMessage()], $resumed, $unwound, $asked])
            );
         }
         finally {
            $Harness->stop();
         }
      }
   }
);
