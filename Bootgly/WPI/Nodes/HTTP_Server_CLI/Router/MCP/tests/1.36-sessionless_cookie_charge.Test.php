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
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authenticating\Guard;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\Authentication;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Segments;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * The sessionless path drops a client's `Mcp-Session-Id` without dropping
 * the cookies a guard already parsed on the deferred snapshot: a tool that
 * reads them again is not charged for them a second time, and still sees
 * them. Without a session id to drop, nothing changes either.
 */
$Ledger = new class {
   public int $guard = -1;
};
$Server = new RPC\MCP(
   name: 'Spec',
   version: '1.0.0',
   Lister: static fn (mixed $context): array => [['name' => 'cookies', 'inputSchema' => ['type' => 'object']]],
   Caller: static function (string $name, array $arguments, mixed $context) use ($Ledger): array {
      $answer = [];
      if ($context instanceof Request) {
         $Cookies = $context->Header->Cookies;
         $before = $Cookies->Bodies?->head;
         $count = count($Cookies->cookies[0] ?? []);
         $answer = [
            'guard' => $Ledger->guard,
            'before' => $before,
            'after' => $Cookies->Bodies?->head,
            'cookies' => $count,
            'session' => $context->Header->get('Mcp-Session-Id')
         ];
      }

      return ['content' => [['type' => 'text', 'text' => (string) json_encode($answer)]], 'isError' => false];
   },
   stateless: true
);
$Transport = new MCP($Server, Cache: new Cache(['driver' => 'shared', 'segment' => Segments::derive(), 'prefix' => 'mcp-spec-1.36:']));
// ! A cookie guard: it parses the cookies on the deferral's snapshot
$Guard = new class ($Ledger) extends Guard {
   // * Data
   private object $Ledger;

   public function __construct (object $Ledger)
   {
      parent::__construct();
      $this->Ledger = $Ledger;
   }

   public function authenticate (object $Request): bool
   {
      // ?
      if ($Request instanceof Request === false) {
         return false;
      }

      // @
      $Cookies = $Request->Header->Cookies;
      $found = $Cookies->get('user') !== '';
      $this->Ledger->guard = (int) $Cookies->Bodies?->head;

      // :
      return $found;
   }

   public function challenge (object $Response): object
   {
      // :
      return $this->reject($Response);
   }
};
$Authentication = new Authentication(new Authenticating($Guard), deferred: true);
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      try {
         $A = [];
         $meta = ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new stdClass];
         $call = ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => ['name' => 'cookies', 'arguments' => [], '_meta' => $meta]];
         $pairs = implode('; ', array_map(static fn (int $i): string => "k{$i}=v", range(1, 200)));
         $cookies = "user=alice; {$pairs}";
         $headers = ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/call', 'Mcp-Name' => 'cookies', 'Cookie' => $cookies];

         foreach (['dropped' => ['Mcp-Session-Id' => str_repeat('f', 32)], 'none' => []] as $case => $extra) {
            $Call = Client::call($hostPort, $testIndex, $call, $extra + $headers);
            $text = $Call['json']['result']['content'][0]['text'] ?? '';
            $A[$case] = [$Call['code'], json_decode(is_string($text) ? $text : '', true)];
         }

         $Probe->answers = $A;
      }
      catch (Throwable $Throwable) {
         $Probe->error = "{$Throwable->getMessage()}";
      }

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: static function (Request $Request, Response $Response, Router $Router) use ($Transport, $Authentication): Generator {
      yield $Router->route('/mcp', static function (Request $Request, Response $Response) use ($Transport): Response {
         return $Transport($Request, $Response);
      }, [GET, POST, DELETE], middlewares: [$Authentication]);
   },

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      foreach (['dropped' => 'a session id dropped', 'none' => 'no session id'] as $case => $label) {
         [$code, $seen] = $A[$case] ?? [0, null];
         $seen = is_array($seen) ? $seen : [];

         yield new Assertion(
            description: "{$label}: the guard's parse is charged once — the tool reads the same cookies for free",
            fallback: "Failed — {$evidence}"
         )
            ->expect([
               $code,
               ($seen['guard'] ?? 0) > 0,
               ($seen['before'] ?? null) === ($seen['guard'] ?? -1),
               ($seen['after'] ?? null) === ($seen['before'] ?? -2),
               $seen['cookies'] ?? null,
               array_key_exists('session', $seen) ? $seen['session'] : 'missing'
            ])
            ->to->be([200, true, true, true, 201, null])
            ->assert();
      }
   })
);
