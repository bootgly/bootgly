<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;


return new Test(
   description: 'The client E2E harness listens before it forks its mock server: a port it cannot listen on fails the run with its cause',
   test: function () {
      // ! A loopback port another listener holds
      $Listener = stream_socket_server('tcp://127.0.0.1:0');
      if ($Listener === false) {
         yield assert(assertion: false, description: 'No free loopback port');
         return;
      }
      $address = (string) stream_socket_get_name($Listener, false);
      $port = (int) substr($address, (int) strrpos($address, ':') + 1);

      // @ Refused before any fork: no mock server to serve, no client to dial nothing
      $segments = Display::$segments;
      $message = '';
      try {
         HTTP_Client_CLI::test($port);
      }
      catch (RuntimeException $Exception) {
         $message = $Exception->getMessage();
      }
      finally {
         Display::show($segments);
         fclose($Listener);
      }

      yield assert(
         assertion: str_contains($message, "cannot listen on 127.0.0.1:{$port}"),
         description: "A held port fails the run, naming it: '{$message}'"
      );
   }
);
