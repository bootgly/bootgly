<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Tests\Suite\Test;


// ? HCLI-32 — a chunked body cut off by the timeout keeps its decoded bytes —
//   the complete chunks and the received part of the current one — never the
//   chunk framing, like a Content-Length body cut off the same way (10.4).
return new Test(
   description: 'It should keep the decoded bytes when a chunked response times out mid-body',

   response: function (): Generator {
      yield "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nhello\r\n";
      // ! Far enough apart to land in separate reads, even on a loaded host
      usleep(200_000);
      yield "6\r\n wo";
      sleep(4);
      yield "rld\r\n0\r\n\r\n";
   },

   request: function (HTTP_Client_CLI $Client): Response {
      // ! 2.5 s: the test server is still holding 10.4's response for up to
      //   ~1.2 s when this request is sent — the chunks must arrive first
      $Client->timeout = 2.5;
      $Response = $Client->request(method: 'GET', URI: '/timeout/mid-chunked-body');
      $Client->timeout = 30; // @ Restore default

      return $Response;
   },

   test: function (Response $Response) {
      yield assert(
         assertion: $Response->code === 0 && $Response->status === 'Timeout',
         description: "the response times out: {$Response->code} {$Response->status}"
      );
      yield assert(
         assertion: $Response->Body->raw === 'hello wo'
            && $Response->Body->downloaded === 8
            && $Response->Body->waiting,
         description: 'the decoded bytes received before the timeout are kept, without the framing: ' . json_encode($Response->Body->raw) . " ({$Response->Body->downloaded})"
      );
   }
);
