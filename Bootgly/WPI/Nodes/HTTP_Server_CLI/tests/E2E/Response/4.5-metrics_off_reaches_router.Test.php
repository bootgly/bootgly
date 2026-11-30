<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


// With the metrics endpoint off (the default), `/metrics` is an ordinary
// path: the application's own route answers it, and no policy, census or
// built-in responder exists.

return new Test(
   description: 'It should route /metrics to the application while the metrics endpoint is off',

   request: function () {
      return "GET /metrics HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response, Router $Router) {
      yield $Router->route('/metrics', function ($Request, $Response) {
         $off = Server::$metrics === null && Server::$Access === null && Server::$Census === null;

         return $Response(body: $off ? 'app-metrics' : 'endpoint-state-leaked');
      }, GET);
   },

   test: function ($response) {
      // @ Assert — the application route answered, with no built-in state
      if (
         str_contains($response, 'HTTP/1.1 200 OK') === false
         || str_contains($response, 'app-metrics') === false
      ) {
         Vars::$labels = ['HTTP Response:'];
         dump(json_encode($response));
         return 'The metrics path did not reach the application route while off';
      }

      return true;
   }
);
