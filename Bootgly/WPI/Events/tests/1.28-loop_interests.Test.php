<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Interests;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Io\Poll\Context;


/**
 * `Interests::find()` on each loop: what a socket was registered for, one flag
 * at a time, and nothing else.
 */
return new Test(
   description: 'A loop should tell what it watches a socket for',
   test: new Assertions(Case: function (): Generator {
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
      $Hosted = $Client->Connections;
      $Loops = ['Select' => new Select($Hosted)];
      if (class_exists(Context::class)) {
         $Loops['Poll'] = new Poll($Hosted);
      }

      foreach ($Loops as $loop => $Loop) {
         [$One, $Other] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         $flags = [$Loop::EVENT_CONNECT, $Loop::EVENT_READ, $Loop::EVENT_WRITE, $Loop::EVENT_EXCEPT];
         $find = static fn (): array => array_map(static fn (int $flag): bool => $Loop->find($One, $flag), $flags);
         $Payload = new stdClass;

         $results = [$Loop instanceof Interests, $find()];
         $Loop->add($Other, $Loop::EVENT_READ, $Payload);
         $Loop->add($Other, $Loop::EVENT_WRITE, $Payload);
         $results[] = $find();
         $Loop->add($One, $Loop::EVENT_READ, $Payload);
         $results[] = $find();
         $Loop->add($One, $Loop::EVENT_WRITE, $Payload);
         $results[] = $find();
         $Loop->del($One, $Loop::EVENT_READ);
         $results[] = $find();
         $Loop->del($One, $Loop::EVENT_WRITE);
         $Loop->add($One, $Loop::EVENT_CONNECT, $Payload);
         $results[] = $find();
         $Loop->del($One, $Loop::EVENT_CONNECT);
         $results[] = $find();
         $Loop->destroy();

         yield new Assertion(description: "{$loop} knows the flags of one socket")
            ->expect($results, Op::Identical, [
               true,
               [false, false, false, false],
               [false, false, false, false],
               [false, true, false, false],
               [false, true, true, false],
               [false, false, true, false],
               [true, false, false, false],
               [false, false, false, false],
            ])
            ->assert();
      }
   })
);
