<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Message;
use Bootgly\WPI\Nodes\WS_Server_CLI\Session;
use Bootgly\WPI\Nodes\WS_Server_CLI\Upgrade;


// ! What the registry and the frame decoder held before this case built its
//   endpoint: the teardown puts both back. This file is loaded by the harness
//   master before the worker forks, so the endpoint below registers in the
//   master's `HTTP_Server_CLI::$Upgrades` (and the worker inherits it).
$Before = new stdClass;
$Before->Upgrades = HTTP_Server_CLI::$Upgrades;
$Before->Framing = Decoders::$Framing;

// ! The endpoint, built once at the top level and captured by the route
$Echo = new Upgrade(anonymous: true);
$Echo->on(Events::MessageReceived, static fn (Session $Session, Message $Message): string => $Message->payload);

// ! Master-side record: the request closure and the Case run in the master
$State = new stdClass;
$State->registered = isSet(HTTP_Server_CLI::$Upgrades[Upgrade::class])
   && $Before->Upgrades !== HTTP_Server_CLI::$Upgrades;
$State->head = '';
$State->echoed = '';
$State->closing = '';
$State->end = 'not run';
$State->restored = null;

/** A masked client frame (RFC 6455 §5.3). */
$Frame = static function (int $opcode, string $payload): string {
   $mask = "\x37\xfa\x21\x3d";
   $masked = '';
   $length = strlen($payload);
   for ($index = 0; $index < $length; $index++) {
      $masked .= $payload[$index] ^ $mask[$index % 4];
   }
   $head = chr(0x80 | $opcode) . chr(0x80 | $length);

   return "{$head}{$mask}{$masked}";
};
/**
 * Read until `$enough` bytes arrived, or to EOF, a reset or `$timeout` s.
 *
 * @return array{0: string, 1: string}
 */
$Read = static function ($Client, int $enough, float $timeout): array {
   $wire = '';
   $end = 'timeout';
   $deadline = microtime(true) + $timeout;
   while (strlen($wire) < $enough && microtime(true) < $deadline) {
      $Readable = [$Client];
      $Writable = null;
      $Except = null;
      if (@stream_select($Readable, $Writable, $Except, 0, 50_000) === 0) {
         continue;
      }
      $chunk = @fread($Client, 65536);
      if ($chunk === false) {
         $end = 'reset';
         break;
      }
      if ($chunk === '') {
         if (feof($Client)) {
            $end = 'eof';
            break;
         }
         continue;
      }
      $wire .= $chunk;
      $end = 'data';
   }

   return [$wire, $end];
};

$payload = 'upgrade-echo-in-test-mode';
$head = "HTTP/1.1 101 Switching Protocols\r\n"
   . "Upgrade: websocket\r\n"
   . "Connection: Upgrade\r\n"
   . "Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n"
   . "\r\n";

/**
 * A route of the test-mode server (`Encoder_Testing`) that upgrades to an
 * echo endpoint with `$Response->upgrade($Echo)`:
 *
 * - the handshake answers exactly the RFC 6455 101 head (accept key of the
 *   RFC sample nonce; no Server, Date or Content-Length), and the connection
 *   is a WebSocket session of the endpoint from the next byte on: a masked
 *   text frame comes back as one unmasked echo frame;
 * - a client Close (1000) is answered with one Close echoing 1000, then the
 *   server ends the connection (EOF, not a reset), with nothing after it;
 * - the same route asked by a plain GET (no `Upgrade`) refuses with a normal
 *   `400` on the runner's keep-alive connection, which stays HTTP; the worker
 *   that answers it installed the shared frame decoder (an HTTP process never
 *   builds it otherwise) and holds the endpoint's registry entry;
 * - the endpoint's constructor registered it in the harness master's
 *   `HTTP_Server_CLI::$Upgrades`; the case's teardown puts that registry and
 *   `WS_Server_CLI\Decoders::$Framing` back to what they were before the case,
 *   so nothing leaks into the suites that run next in the same master.
 */
return new Test(
   description: 'A route should upgrade to a WebSocket echo endpoint in test mode, and leave no endpoint registered',

   request: function (string $host, int $index) use ($State, $Before, $Frame, $Read, $payload, $head): string {
      try {
         // @ The upgrade, on a socket of its own, dispatched to this case's handler
         $Client = stream_socket_client("tcp://{$host}", $code, $message, 2.0);
         if ($Client === false) {
            throw new RuntimeException("Could not open the WebSocket socket: {$code} {$message}");
         }
         stream_set_blocking($Client, false);
         fwrite($Client, "GET /ws HTTP/1.1\r\n"
            . "X-Bootgly-Test: {$index}\r\n"
            . "Host: localhost\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "\r\n");
         [$wire] = $Read($Client, strlen($head), 2.0);
         $State->head = $wire;

         // @ One text frame, echoed by the endpoint
         if (str_starts_with($wire, 'HTTP/1.1 101')) {
            fwrite($Client, $Frame(0x1, $payload));
            [$State->echoed] = $Read($Client, 2 + strlen($payload), 2.0);

            // @ The client closes; the server answers its Close and ends the connection
            fwrite($Client, $Frame(0x8, pack('n', 1000)));
            [$State->closing, $State->end] = $Read($Client, PHP_INT_MAX, 2.0);
         }
         fclose($Client);
      }
      finally {
         // @ Teardown: the master's registry and frame decoder go back to
         //   what they were before the endpoint was built
         HTTP_Server_CLI::$Upgrades = $Before->Upgrades;
         Decoders::$Framing = $Before->Framing;
         $State->restored = HTTP_Server_CLI::$Upgrades === $Before->Upgrades
            && Decoders::$Framing === $Before->Framing;
      }

      // : The runner's own request: the same route, asked without an upgrade
      return "GET /ws HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: function (Request $Request, Response $Response) use ($Echo): Response {
      $Response->upgrade($Echo);

      // ? A refusal is a normal response: report what this worker holds
      if ($Response->code !== 101) {
         $Response->Header->set('X-Worker-Framing', Decoders::$Framing === null ? 'absent' : 'installed');
         $Response->Header->set('X-Worker-Registry', isSet(HTTP_Server_CLI::$Upgrades[Upgrade::class]) ? 'registered' : 'empty');
      }

      return $Response;
   },

   test: new Assertions(Case: function (string $response) use ($State, $Before, $payload, $head): Generator {
      $Observed = [
         'the endpoint registered in the master' => $State->registered,
         '101 head' => $State->head,
         'echoed frame' => bin2hex($State->echoed),
         'close answer' => bin2hex($State->closing),
         'connection end' => $State->end,
         'plain GET status' => strtok($response, "\r\n"),
         'plain GET carries no switch' => str_contains($response, 'Upgrade:') === false
            && str_contains($response, 'Sec-WebSocket-Accept') === false,
         'worker frame decoder' => preg_match('/\r\nX-Worker-Framing: (\w+)\r\n/', $response, $Matches) === 1
            ? $Matches[1]
            : null,
         'worker registry' => preg_match('/\r\nX-Worker-Registry: (\w+)\r\n/', $response, $Matches) === 1
            ? $Matches[1]
            : null,
         'teardown restored the statics' => $State->restored,
         'statics restored after the case' => HTTP_Server_CLI::$Upgrades === $Before->Upgrades
            && Decoders::$Framing === $Before->Framing,
         'no Upgrade endpoint left in the master registry' => isSet(HTTP_Server_CLI::$Upgrades[Upgrade::class]) === false,
      ];

      yield new Assertion(description: 'upgrade in test mode: 101, echo, Close answered then EOF; plain GET refused; statics restored')
         ->expect($Observed, Op::Identical, [
            'the endpoint registered in the master' => true,
            '101 head' => $head,
            'echoed frame' => bin2hex("\x81" . chr(strlen($payload)) . $payload),
            'close answer' => bin2hex("\x88\x02\x03\xe8"),
            'connection end' => 'eof',
            'plain GET status' => 'HTTP/1.1 400 Bad Request',
            'plain GET carries no switch' => true,
            'worker frame decoder' => 'installed',
            'worker registry' => 'registered',
            'teardown restored the statics' => true,
            'statics restored after the case' => true,
            'no Upgrade endpoint left in the master registry' => true,
         ])
         ->assert();
   })
);
