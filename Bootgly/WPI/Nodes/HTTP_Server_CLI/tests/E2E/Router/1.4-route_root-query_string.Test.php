<?php

use Bootgly\ABI\Debugging\Data\Vars;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


return new Test(
   description: 'GET /?utm_source=x reaches the root route (a query string on the site root)',

   request: function () {
      return "GET /?utm_source=newsletter HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response, Router $Router)
   {
      // ! No catch-all: before the fix the request left as an empty 200
      yield $Router->route('/posts/:id<int>', function ($Request, $Response) {
         return $Response(body: 'post');
      }, GET);

      yield $Router->route('/', function ($Request, $Response) {
         return $Response(body: "Home {$Request->queries['utm_source']}");
      }, GET);
   },

   test: function ($response) {
      $expected = <<<HTML_RAW
      HTTP/1.1 200 OK\r
      Server: Bootgly\r
      Content-Type: text/html; charset=UTF-8\r
      Content-Length: 15\r
      \r
      Home newsletter
      HTML_RAW;

      // @ Assert
      if ($response !== $expected) {
         Vars::$labels = ['HTTP Response:', 'Expected:'];
         dump(json_encode($response), json_encode($expected));
         return 'Root request with a query string did not reach the root route';
      }

      return true;
   }
);
