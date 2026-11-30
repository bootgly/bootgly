<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\MCP_Client_CLI\tests;


use const PHP_INT_MAX;
use function array_fill;
use function implode;
use function json_encode;
use function memory_get_peak_usage;
use function memory_get_usage;
use function memory_reset_peak_usage;
use function str_repeat;
use Generator;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Transport;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * A call answered with a buffered event stream: the answer is the event
 * whose data is the JSON-RPC response with the request's id — whatever the
 * line ends (LF, CRLF, CR), after a BOM, with or without the space after
 * `data:`, past comments, other fields, a notification, a server request
 * and an answer to another id; multi-line data is joined. An event cut off
 * at the end of the body is not dispatched, and a stream with no answer to
 * the request (a bare JSON answer is not an event), one kept open past the
 * deadline and a media type that is neither JSON nor an event stream all
 * fail. A body of line breaks is walked in place (no array per line); an
 * answer past the transport's `bytes` and one past `Transport::CONTAINERS`
 * fail.
 */
[$Routes] = require __DIR__ . '/routes.php';
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   /** @var array<string,int> */
   public array $peaks = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $A = [];
      $Fakes = [];
      $Peaks = [];
      try {
         Fake::prime($hostPort, $testIndex);
         $discovery = Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}');
         $answer = static fn (string $text): string => "{\"jsonrpc\":\"2.0\",\"id\":{id},\"result\":{\"resultType\":\"complete\",\"content\":[{\"type\":\"text\",\"text\":\"{$text}\"}]}}";
         $notification = '{"jsonrpc":"2.0","method":"notifications/progress","params":{"progressToken":1,"progress":1}}';
         $stream = static fn (string $body, string $type = 'text/event-stream', float $hold = 0): array => [
            'status' => 200, 'headers' => ['Content-Type' => $type], 'body' => $body, 'hold' => $hold
         ];

         $Cases = [
            'LF' => $stream("data: {$answer('lf')}\n\n"),
            'CRLF' => $stream("data: {$answer('crlf')}\r\n\r\n"),
            'CR' => $stream("data: {$answer('cr')}\r\r"),
            'BOM' => $stream("\xEF\xBB\xBFdata: {$answer('bom')}\n\n"),
            'no space after the colon' => $stream("data:{$answer('tight')}\n\n"),
            'comments and other fields' => $stream(": keep-alive\nevent: message\nid: 7\nretry: 10\ndata: {$answer('fields')}\n\n"),
            'a notification first' => $stream("data: {$notification}\n\ndata: {$answer('second')}\n\n"),
            'a server request with the same id first' => $stream("data: {\"jsonrpc\":\"2.0\",\"id\":{id},\"method\":\"ping\"}\n\ndata: {$answer('request')}\n\n"),
            'an answer to another id first' => $stream("data: {\"jsonrpc\":\"2.0\",\"id\":999,\"result\":{}}\n\ndata: {$answer('other')}\n\n"),
            'multi-line data' => $stream("data: {\"jsonrpc\":\"2.0\",\"id\":{id},\ndata: \"result\":{\"resultType\":\"complete\",\"content\":[{\"type\":\"text\",\"text\":\"joined\"}]}}\n\n"),
            'a media type with parameters' => $stream("data: {$answer('charset')}\n\n", 'Text/Event-Stream; charset=utf-8'),
            'the event cut off at the end' => $stream("data: {$answer('cut')}"),
            'the event cut off after one line break' => $stream("data: {$answer('cut')}\n"),
            'no answer to the request' => $stream("data: {$notification}\n\ndata: {\"jsonrpc\":\"2.0\",\"id\":999,\"result\":{}}\n\n"),
            'an empty stream' => $stream(''),
            'a bare JSON answer labeled as an event stream' => $stream($answer('bare')),
            'a stream kept open' => $stream("data: {$notification}\n\n", hold: 3),
            'an unexpected media type' => $stream($answer('plain'), 'text/plain'),
            // ! The bounds: walked in place, never an array per line; the answer's size; its containers
            'a body of line breaks' => $stream(str_repeat("\n", 3_000_000)),
            'a body past the answer bound' => $stream(str_repeat("\n", 4_200_000)),
            'an event past the container bound' => $stream('data: {"jsonrpc":"2.0","id":{id},"result":{"content":[' . implode(',', array_fill(0, Transport::CONTAINERS, '[1]')) . "]}}\n\n"),
            'a JSON answer past the container bound' => $stream('{"jsonrpc":"2.0","id":{id},"result":{"content":[' . implode(',', array_fill(0, Transport::CONTAINERS, '[1]')) . ']}}', 'application/json')
         ];
         // @@
         foreach ($Cases as $case => $script) {
            $Fake = $Fakes[] = Fake::start([$discovery, $script]);
            $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, timeout: 1), 'App', '1');
            memory_reset_peak_usage();
            $base = memory_get_usage();
            try {
               $result = $Client->call('echo');
               $A[$case] = $result['content'][0]['text'] ?? null;
            }
            catch (Failure $Failure) {
               $A[$case] = [$Failure->kind->name, $Failure->status];
            }
            $Peaks[$case] = memory_get_peak_usage() - $base;
            $Fake->stop();
         }
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($Fakes as $Fake) {
            $Fake->stop();
         }
      }
      $Probe->answers = $A;
      $Probe->peaks = $Peaks;

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      $Expected = [
         'LF' => 'lf',
         'CRLF' => 'crlf',
         'CR' => 'cr',
         'BOM' => 'bom',
         'no space after the colon' => 'tight',
         'comments and other fields' => 'fields',
         'a notification first' => 'second',
         'a server request with the same id first' => 'request',
         'an answer to another id first' => 'other',
         'multi-line data' => 'joined',
         'a media type with parameters' => 'charset',
         'the event cut off at the end' => ['Protocol', 200],
         'the event cut off after one line break' => ['Protocol', 200],
         'no answer to the request' => ['Protocol', 200],
         'an empty stream' => ['Protocol', 200],
         'a bare JSON answer labeled as an event stream' => ['Protocol', 200],
         'a stream kept open' => ['Timeout', 0],
         'an unexpected media type' => ['Protocol', 200],
         'a body of line breaks' => ['Protocol', 200],
         'a body past the answer bound' => ['Transport', 0],
         'an event past the container bound' => ['Protocol', 0],
         'a JSON answer past the container bound' => ['Protocol', 0]
      ];
      foreach ($Expected as $case => $value) {
         yield new Assertion(
            description: "event stream: {$case}",
            fallback: "Failed — {$evidence}"
         )
            ->expect($A[$case] ?? null)
            ->to->be($value)
            ->assert();
      }
      // ! 3 MB of line breaks: the body and its copies, never an array per line
      $peak = $Probe->peaks['a body of line breaks'] ?? PHP_INT_MAX;
      yield new Assertion(
         description: 'event stream: a body of line breaks costs no array per line',
         fallback: 'Failed — peak +' . (int) ($peak / 1_048_576) . " MiB — {$evidence}"
      )
         ->expect($peak < 33_554_432)
         ->to->be(true)
         ->assert();
   })
);
