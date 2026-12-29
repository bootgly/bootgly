<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Resources\Cache;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\MCP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Closing the connection cancels a sessionless call: a client that leaves
 * before its call is dispatched — here while the handler's deferral is still
 * parked ahead of the transport — never has its tool run; one that leaves
 * while its tool awaits has the tool abandoned at that await. Nothing is
 * written after the client left. The same call from a client that stays runs
 * once, to its end. Each client leaves only once its request is parked (or its
 * tool started), so a slow host cannot turn "cancelled" into "never received".
 */
$Holder = new class {
   public null|Response $Response = null;
};
$Runs = new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.21-runs:']);
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'count', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context) use ($Runs, $Holder): array {
      $tag = (string) ($arguments['tag'] ?? '');
      $Runs->increment("{$tag}:start", 1, 60);
      // @ A tool that awaits I/O, as a database query would
      $until = microtime(true) + (float) ($arguments['await'] ?? 0);
      while (microtime(true) < $until) {
         $Holder->Response?->wait();
      }
      $Runs->increment("{$tag}:end", 1, 60);

      return ['content' => [['type' => 'text', 'text' => 'ran']], 'isError' => false];
   },
   stateless: true
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.21:']));
$meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe, $meta, $Runs): string {
      try {
         $A = [];
         $run = bin2hex(random_bytes(4));
         $Message = static fn (string $tag, float $await): array => [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'count', 'arguments' => ['tag' => "{$run}-{$tag}", 'await' => $await], '_meta' => $meta]
         ];
         $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'count'];
         $Count = static fn (string $tag): array => [
            $Runs->fetch("{$run}-{$tag}:parked"), $Runs->fetch("{$run}-{$tag}:start"), $Runs->fetch("{$run}-{$tag}:end")
         ];
         $Leave = static function (array $message, array $headers, string $witness) use ($hostPort, $testIndex, $Runs): void {
            $Socket = @stream_socket_client("tcp://{$hostPort}", $code, $error, 5);
            if ($Socket === false) {
               throw new RuntimeException("connect failed: {$code} {$error}");
            }
            $body = (string) json_encode($message, JSON_UNESCAPED_SLASHES);
            $length = strlen($body);
            $request = "POST /mcp HTTP/1.1\r\nHost: localhost\r\nX-Bootgly-Test: {$testIndex}\r\nContent-Type: application/json\r\nAccept: application/json\r\n";
            foreach ($headers as $name => $value) {
               $request .= "{$name}: {$value}\r\n";
            }
            $request .= "Content-Length: {$length}\r\n\r\n{$body}";
            fwrite($Socket, $request);
            // @@ Leave once the witness shows the request arrived where it is meant to be cut
            $until = microtime(true) + 3;
            while ($Runs->fetch($witness) === null && microtime(true) < $until) {
               usleep(10_000);
            }
            fclose($Socket);
            // ! Past the delay and the await: a call that had not been cancelled has ended by now
            usleep(1_200_000);
         };

         // @ A client that stays: the call runs once, to its end
         $Kept = Client::call($hostPort, $testIndex, $Message('kept', 0.5), $headers + ['X-Delay' => '0.5', 'X-Tag' => "{$run}-kept"]);
         $A['kept'] = [$Kept['code'], $Kept['json']['result']['content'][0]['text'] ?? null, $Count('kept')];

         // @ A client that leaves while the call waits for its dispatch
         $Leave($Message('before', 0), $headers + ['X-Delay' => '0.5', 'X-Tag' => "{$run}-before"], "{$run}-before:parked");
         $A['before'] = $Count('before');

         // @ A client that leaves while its tool awaits
         $Leave($Message('during', 1), $headers + ['X-Delay' => '0', 'X-Tag' => "{$run}-during"], "{$run}-during:start");
         $A['during'] = $Count('during');

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport, $Holder, $Runs): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport, $Holder, $Runs): Response {
         return $Response->defer(static function (Response $Response, Request $Snapshot) use ($Transport, $Holder, $Runs): void {
            $Holder->Response = $Response;
            $tag = (string) $Snapshot->Header->get('X-Tag');
            $Runs->increment("{$tag}:parked", 1, 60);
            // @ Parked ahead of the transport, as a slow middleware would be
            $until = microtime(true) + (float) $Snapshot->Header->get('X-Delay');
            while (microtime(true) < $until) {
               $Response->wait();
            }

            $Transport($Snapshot, $Response);
         });
      }, [POST]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      yield new Assertion(
         description: 'a client that stays gets its call run once, to its end',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['kept'] ?? null)
         ->to->be([200, 'ran', [1, 1, 1]])
         ->assert();

      yield new Assertion(
         description: 'a client that leaves before the dispatch never has its call run',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['before'] ?? 'unset')
         ->to->be([1, null, null])
         ->assert();

      yield new Assertion(
         description: 'a client that leaves while its tool awaits has the tool abandoned at that await',
         fallback: "Failed — {$evidence}"
      )
         ->expect($A['during'] ?? 'unset')
         ->to->be([1, 1, null])
         ->assert();
   })
);
