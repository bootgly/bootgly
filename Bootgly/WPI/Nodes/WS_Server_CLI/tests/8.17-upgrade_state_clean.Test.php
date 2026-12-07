<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Relay;


/**
 * The suite leaves no protocol-upgrade state behind for the suites after it,
 * which share this process: no protocol registered with the HTTP node, no
 * worker fact, no Relay joined, no drain flag. Keep this case last in the
 * suite.
 */
return new Test(
   description: 'The WebSocket suite leaves no upgrade registry, relay or drain state to the suites after it',
   test: function () {
      $State = [
         'upgrades' => array_keys(HTTP_Server_CLI::$Upgrades),
         'siblings' => HTTP_Server_CLI::$siblings,
         'relay' => Relay::$Instance === null,
         'draining' => TCP_Server_CLI::$draining,
      ];

      yield assert(
         assertion: $State === ['upgrades' => [], 'siblings' => 0, 'relay' => true, 'draining' => false],
         description: 'no upgrade state outlives the suite: ' . json_encode($State)
      );
   }
);
