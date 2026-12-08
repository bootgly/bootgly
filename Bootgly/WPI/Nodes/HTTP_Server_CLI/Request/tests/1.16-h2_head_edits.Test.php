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
 * An HTTP/2 head keeps no raw block: `Request->raw` builds its field lines
 * from the current field map. What reaches that map, and what tells an
 * HTTP/2 head apart, must therefore hold on every path:
 *
 * - a clone zeroes `stream` and still reads the field lines (the head is
 *   told apart by its protocol, not its stream id);
 * - `Header->build()` keeps the adopted field map — there is no raw block
 *   to rebuild it from;
 * - `Header->append()` refuses a field neither decoder would accept (a
 *   non-token name, a value with a control character other than HTAB), so
 *   no appended value adds a line of its own to `Request->raw`; an accepted
 *   field shows in the HTTP/2 `raw` and not in the HTTP/1 block.
 */
return new Test(
   description: 'An HTTP/2 head keeps its field lines through clone, build and append',
   test: function () {
      // ! An HTTP/2 head, as `Decoder_HTTP2` leaves it (`Request::adopt()`)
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
      $adopt = static function () use ($Package): Request {
         $Stream = new Request;
         $Stream->adopt($Package, 'GET', '/h2', [
            'accept' => 'text/html',
            'cookie' => ['a=1', 'b=2'],
            'host' => 'localhost',
         ], '', 1);

         return $Stream;
      };
      $lines = "accept: text/html\r\ncookie: a=1\r\ncookie: b=2\r\nhost: localhost\r\n";
      $expected = "GET /h2 HTTP/2\r\n{$lines}\r\n";

      // @ A clone zeroes `stream` and keeps the HTTP/2 head
      $Stream = $adopt();
      $Clone = clone $Stream;
      $cloneJSON = json_encode($Clone->raw);

      yield assert(
         assertion: $Clone->stream === 0 && $Clone->raw === $expected,
         description: "A clone reads the field lines: {$cloneJSON}",
      );

      // @ build() keeps the adopted field map
      $Stream = $adopt();
      $built = $Stream->Header->build();
      $buildJSON = json_encode([$Stream->Header->get('accept'), $Stream->headers, $Stream->raw]);

      yield assert(
         assertion: $built === true
            && $Stream->Header->get('accept') === 'text/html'
            && $Stream->headers === ['accept' => 'text/html', 'cookie' => ['a=1', 'b=2'], 'host' => 'localhost']
            && $Stream->raw === $expected,
         description: "build() keeps the HTTP/2 field map: {$buildJSON}",
      );

      // @ append() refuses a field neither decoder would accept — each case
      //   on a head of its own, so no refusal is a duplicate-name refusal
      $refused = [
         'CRLF value' => ['X-Note', "v\r\nInjected: 1"],
         'LF value' => ['X-Note', "v\nInjected: 1"],
         'CR value' => ['X-Note', "v\rInjected: 1"],
         'NUL value' => ['X-Note', "v\0"],
         'DEL value' => ['X-Note', "v\x7F"],
         'space in name' => ['X Note', 'v'],
         'colon in name' => ['X-Note:', 'v'],
         'CRLF in name' => ["X-Note\r\nInjected", 'v'],
         'empty name' => ['', 'v'],
      ];
      $accepted = [];
      // @@
      foreach ($refused as $case => [$name, $value]) {
         $Stream = $adopt();
         if ($Stream->Header->append($name, $value) || $Stream->raw !== $expected) {
            $accepted[] = $case;
         }
      }
      $acceptedJSON = json_encode($accepted);

      yield assert(
         assertion: $accepted === [],
         description: "append() refuses invalid fields (accepted: {$acceptedJSON})",
      );

      // @ An accepted field shows in the HTTP/2 raw, HTAB included
      $Stream = $adopt();
      $appended = $Stream->Header->append('X-Note', "a\tb");
      $appendJSON = json_encode($Stream->raw);

      yield assert(
         assertion: $appended === true
            && $Stream->Header->get('x-note') === "a\tb"
            && $Stream->raw === "GET /h2 HTTP/2\r\n{$lines}x-note: a\tb\r\n\r\n",
         description: "An appended field shows in the HTTP/2 raw: {$appendJSON}",
      );

      // @ HTTP/1: the block stays as received; the same refusal holds
      $Request = new Request;
      $block = "Host: localhost\r\nAccept: text/html\r\n";
      $Request->Header->define($block);
      $refusedH1 = $Request->Header->append('X-Note', "v\r\nInjected: 1");
      $appendedH1 = $Request->Header->append('X-Note', 'v');
      $h1JSON = json_encode([$refusedH1, $appendedH1, $Request->Header->get('x-note'), $Request->raw]);

      yield assert(
         assertion: $refusedH1 === false
            && $appendedH1 === true
            && $Request->Header->get('x-note') === 'v'
            && $Request->Header->raw === $block
            && str_contains($Request->raw, 'x-note') === false
            && str_contains($Request->raw, 'X-Note') === false,
         description: "HTTP/1 keeps its block as received: {$h1JSON}",
      );
   }
);
