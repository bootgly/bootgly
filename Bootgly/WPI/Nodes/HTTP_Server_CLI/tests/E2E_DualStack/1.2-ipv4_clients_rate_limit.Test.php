<?php


use Bootgly\ABI\Resources\Cache;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\RateLimit\Algorithms;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\Middlewares\TrustedProxy;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;


/**
 * Two IPv4 clients of a dual-stack `host: '[::]'` listener have a limit each.
 *
 * The harness leg arrives over `[::1]`; the test closure then opens IPv4
 * connections of its own. The peer of a connection is canonical since 1.5.x, so
 * the two loopback clients pin what was already right. The address a trusted
 * proxy forwards is not: a proxy with a dual-stack listener writes the mapped
 * form, and all its IPv4 clients shared one limit before 1.6.0.
 */

$state = [
   'index' => 0,
];

return new Test(
   description: 'IPv4 clients of a dual-stack listener are rate limited one by one',

   request: function (string $hostPort, int $testIndex) use (&$state): string {
      $state['index'] = $testIndex;

      return "GET /dual/limit HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   // ? Linux answers on all of 127.0.0.0/8; other systems need an alias
   skip: @stream_socket_server('tcp://127.0.0.2:0') === false,
   middlewares: [
      new TrustedProxy,
      new RateLimit(
         limit: 2,
         window: 600,
         algorithm: Algorithms::Fixed,
         Cache: new Cache(['driver' => 'memory', 'prefix' => 'dual:']),
         trustForwarded: true,
         scope: 'dual-stack',
      )
   ],
   response: function (Request $Request, Response $Response): Response {
      return $Response(body: "peer={$Request->peer}");
   },

   test: function (string $response) use (&$state): bool|string {
      $send = static function (string $source, string $forwarded = '') use (&$state): string {
         $Context = stream_context_create(['socket' => ['bindto' => "{$source}:0"]]);
         $Socket = @stream_socket_client('tcp://127.0.0.1:8101', $code, $message, 5, context: $Context);
         if (is_resource($Socket) === false) {
            return "no connection: {$code} {$message}";
         }
         stream_set_timeout($Socket, 5);
         $header = $forwarded === '' ? '' : "X-Forwarded-For: {$forwarded}\r\n";
         fwrite(
            $Socket,
            "GET /dual/limit HTTP/1.1\r\nHost: localhost\r\n{$header}"
               . "X-Bootgly-Test: {$state['index']}\r\n\r\n"
         );
         // @@ Up to the announced length: the connection may stay open
         $wire = '';
         while (true) {
            $chunk = (string) fread($Socket, 65_536);
            $wire .= $chunk;
            [$head, $body] = explode("\r\n\r\n", $wire, 2) + [1 => null];
            preg_match('/^Content-Length: (\d+)/mi', $head, $matches);
            if (
               $chunk === ''
               || ($body !== null && strlen($body) >= (int) ($matches[1] ?? PHP_INT_MAX))
            ) {
               break;
            }
         }
         fclose($Socket);

         return substr($wire, 9, 3) . (str_contains($wire, "peer={$source}") ? ' as itself' : '');
      };

      $answers = [
         $send('127.0.0.1'),
         $send('127.0.0.1'),
         $send('127.0.0.1'),
         $send('127.0.0.2'),
         $send('127.0.0.1', '::ffff:198.51.100.1'),
         $send('127.0.0.1', '::ffff:198.51.100.1'),
         $send('127.0.0.1', '::ffff:198.51.100.1'),
         $send('127.0.0.1', '::ffff:198.51.100.2'),
      ];

      return str_contains($response, 'peer=::1')
         && $answers === [
            '200 as itself', '200 as itself', '429', '200 as itself',
            '200 as itself', '200 as itself', '429', '200 as itself',
         ]
         ? true
         : 'Two IPv4 clients shared one limit: ' . json_encode([$response, $answers]);
   }
);
