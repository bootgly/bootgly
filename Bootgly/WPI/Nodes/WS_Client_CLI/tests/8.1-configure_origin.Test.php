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
use Bootgly\WPI\Nodes\WS_Client_CLI;
use Bootgly\WPI\Nodes\WS_Client_CLI\Configs;


/**
 * A dial ends when another origin is configured while it waits. The peer name the client adds to
 * the TLS options is not a difference: the same origin configured again keeps the dial.
 */
return new Test(
   description: 'It should tell the same origin configured again from another one',
   test: function () {
      $Client = new WS_Client_CLI(WS_Client_CLI::MODE_TEST);
      $Client->configure(new Configs(host: '127.0.0.1', port: 8083, secure: []));
      $origin = $Client->origin;

      $Client->configure(new Configs(host: '127.0.0.1', port: 8083, secure: [], closeTimeout: 1));
      yield assert(
         assertion: $Client->origin === $origin && $Client->secure === ['peer_name' => '127.0.0.1'],
         description: 'The same origin, with its peer name resolved, is not another one'
      );

      foreach ([
         'host' => new Configs(host: '127.0.0.2', port: 8083, secure: []),
         'port' => new Configs(host: '127.0.0.2', port: 8084, secure: []),
         'TLS options' => new Configs(host: '127.0.0.2', port: 8084, secure: ['verify_peer' => false]),
         'no TLS' => new Configs(host: '127.0.0.2', port: 8084)
      ] as $what => $Configs) {
         $Client->configure($Configs);
         $origin++;
         yield assert(
            assertion: $Client->origin === $origin,
            description: "Another origin: {$what}"
         );
      }
   }
);
