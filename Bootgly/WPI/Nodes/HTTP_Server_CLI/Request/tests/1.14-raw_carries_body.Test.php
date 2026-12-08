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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * `Request->raw` carries the body whether or not `Request->input` was read.
 *
 * The hook appended `Body->input`, which stays `null` until the `input` hook
 * or `receive()` materializes it: a handler that logged or forwarded
 * `$Request->raw` before reading the body got the request line and the head
 * with no body, and the same read after `$Request->input` ended with it. The
 * hook runs for both protocols, so both decode shapes are pinned:
 *
 * - HTTP/1.1 — the head as `decode()` leaves it (`Header->define()` + the
 *   body bytes in `Body->raw`).
 * - HTTP/2 — the head as `Decoder_HTTP2` leaves it (`Request->adopt()`).
 */
return new Test(
   description: 'Request->raw carries the body before Request->input is read',
   test: function () {
      // # HTTP/1.1 shape
      // !
      $Request = new Request;
      $Reflection = new ReflectionClass($Request);
      foreach (['method' => 'POST', 'URI' => '/raw', 'protocol' => 'HTTP/1.1'] as $name => $value) {
         $Reflection->getProperty($name)->setRawValue($Request, $value);
      }
      $Request->Header->define("host: a\r\ncontent-type: text/plain\r\ncontent-length: 3\r\n");
      $Request->Body->raw = 'abc';
      $Request->Body->length = 3;
      $Request->Body->downloaded = 3;
      $expected = "POST /raw HTTP/1.1\r\nhost: a\r\ncontent-type: text/plain\r\ncontent-length: 3\r\n\r\nabc";

      // @
      $before = $Request->raw;
      $untouched = $Request->Body->input === null;
      $input = $Request->input;
      $after = $Request->raw;
      $beforeJSON = json_encode($before);

      yield assert(
         assertion: $before === $expected,
         description: "HTTP/1.1: raw read before input ends with the body: {$beforeJSON}",
      );
      yield assert(
         assertion: $untouched,
         description: 'HTTP/1.1: reading raw does not materialize the input',
      );
      yield assert(
         assertion: $input === 'abc' && $after === $before,
         description: 'HTTP/1.1: reading input does not change raw',
      );

      // # HTTP/2 shape
      // ! The peer the decoder hands to `adopt()`
      $ConnectionReflection = new ReflectionClass(Connection::class);
      $Connection = $ConnectionReflection->newInstanceWithoutConstructor();
      $Connection->ip = '127.0.0.1';
      $Connection->port = 51234;
      $Connection->encrypted = false;
      $ConnectionReflection->getProperty('timers')->setValue($Connection, []);
      $Package = new class extends Packages {
         public function __construct () {}
      };
      $Package->Connection = $Connection;
      // !
      $Stream = new Request;
      $Stream->adopt($Package, 'POST', '/raw', ['host' => 'a', 'content-type' => 'text/plain'], 'abc', 3);
      $expected = "POST /raw HTTP/2\r\nhost: a\r\ncontent-type: text/plain\r\n\r\nabc";

      // @
      $before = $Stream->raw;
      $untouched = $Stream->Body->input === null;
      $input = $Stream->input;
      $after = $Stream->raw;
      $beforeJSON = json_encode($before);

      yield assert(
         assertion: $before === $expected,
         description: "HTTP/2: raw read before input ends with the body: {$beforeJSON}",
      );
      yield assert(
         assertion: $untouched,
         description: 'HTTP/2: reading raw does not materialize the input',
      );
      yield assert(
         assertion: $input === 'abc' && $after === $before,
         description: 'HTTP/2: reading input does not change raw',
      );
   }
);
