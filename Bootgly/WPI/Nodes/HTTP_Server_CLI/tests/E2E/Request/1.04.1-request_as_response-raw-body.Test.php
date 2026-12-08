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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


return new Test(
   description: 'It should carry the body in Request->raw read before Request->input',

   request: function () {
      return "POST /raw HTTP/1.1\r\nHost: localhost\r\nContent-Type: text/plain\r\nContent-Length: 7\r\n\r\nTesting";
   },
   response: function (Request $Request, Response $Response): Response {
      // @ The body is never read through `input` before `raw`
      $raw = $Request->raw;
      return $Response(body: $raw);
   },

   test: function ($response) {
      $raw = "POST /raw HTTP/1.1\r\nHost: localhost\r\nContent-Type: text/plain\r\nContent-Length: 7\r\n\r\nTesting";
      $length = strlen($raw);
      $expected = "HTTP/1.1 200 OK\r\nServer: Bootgly\r\nContent-Type: text/html; charset=UTF-8\r\nContent-Length: {$length}\r\n\r\n{$raw}";

      // @ Assert
      if ($response !== $expected) {
         Vars::$labels = ['HTTP Response:', 'Expected:'];
         dump(json_encode($response), json_encode($expected));
         return 'Request->raw did not carry the body';
      }

      return true;
   }
);
