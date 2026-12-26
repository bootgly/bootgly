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


use const NAN;
use const PHP_BINARY;
use function array_slice;
use function count;
use function dirname;
use function fclose;
use function hrtime;
use function ini_get;
use function ini_set;
use function intdiv;
use function json_decode;
use function json_encode;
use function print_r;
use function proc_close;
use function proc_open;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use Generator;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionParameter;
use RuntimeException;
use SensitiveParameter;
use SensitiveParameterValue;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Dumper;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\WPI\Nodes\HTTP_Client_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request as ClientRequest;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as ClientResponse;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * Pre-rewrite regression pins for `MCP_Client_CLI` (API `I-30` HTTP set + WPI `TEST-49`):
 * - `h5`: an SSE event carrying `method`, `id` and `result` is not taken as the response.
 * - `h6`: an Exchange deadline is halved between dial and answer (`timeout` <= half remaining).
 * - `h8`: calling `close()` a second time sends no second `DELETE`.
 * - `TEST-49`: `#[SensitiveParameter]` on `__construct` (`$URL`, `$Token`, `$secure`),
 *   `end()` (`$session`), and `request()` (`$headers`) keeps every secret out of `getTrace()`
 *   arguments across `print_r`, `getTraceAsString` and `Dumper` under `zend.exception_ignore_args=0`.
 */
[$Routes] = require __DIR__ . '/routes.php';
$Probe = new class {
   /** @var array<string,mixed> */
   public array $answers = [];
   public string $error = '';
};

return new Test(
   Separator: new Separator(line: ''),

   request: static function (string $hostPort, int $testIndex) use ($Probe): string {
      $A = [];
      $Fakes = [];
      try {
         Fake::prime($hostPort, $testIndex);
         $discovery = Fake::answer('{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}');

         // @ h5: matched-response rule rejects an SSE event carrying method + same id + result
         $Fake = $Fakes[] = Fake::start([
            $discovery,
            [
               'status' => 200,
               'headers' => ['Content-Type' => 'text/event-stream'],
               'body' => 'data: {"jsonrpc":"2.0","id":{id},"method":"ping","result":{"content":[{"type":"text","text":"bogus"}]}}' . "\n\n"
                  . 'data: {"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","content":[{"type":"text","text":"real"}]}}' . "\n\n"
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Fake->URL, timeout: 3), 'App', '1');
         $result = $Client->call('echo');
         $A['h5'] = $result['content'][0]['text'] ?? null;
         $Fake->stop();

         // @ h6: an Exchange deadline is halved between dial and answer (1200 ms deadline => ~600 ms response timeout)
         $Fake = $Fakes[] = Fake::start([
            ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '', 'hold' => 3]
         ]);
         $Transport = new MCP_Client_CLI($Fake->URL, timeout: 5, connectTimeout: 5);
         $started = (int) hrtime(true);
         $h6Kind = null;
         try {
            $Transport->send(new Exchange(
               message: '{"jsonrpc":"2.0","id":1,"method":"ping"}',
               id: 1,
               revision: '2025-11-25',
               deadline: $started + 1_200_000_000
            ));
         }
         catch (Failure $Failure) {
            $h6Kind = $Failure->kind->name;
         }
         $h6Ms = intdiv((int) hrtime(true) - $started, 1_000_000);
         $A['h6'] = [$h6Kind, $h6Ms >= 450 && $h6Ms < 950, $h6Ms];
         $Fake->stop();

         // @ NAN timeout & connectTimeout are refused by constructor
         $nanRejected = [];
         foreach ([['timeout', NAN, 1], ['connectTimeout', 1, NAN]] as [$label, $t, $ct]) {
            try {
               new MCP_Client_CLI('http://127.0.0.1:1/mcp', timeout: $t, connectTimeout: $ct);
               $nanRejected[$label] = false;
            }
            catch (InvalidArgumentException) {
               $nanRejected[$label] = true;
            }
         }
         $A['nan_timeouts'] = $nanRejected;

         // @ HTTP_Client_CLI::delay() retains its 300 s MAX_RETRY_AFTER clamp even though RetryAfter::parse() is raw
         $RawClient = new HTTP_Client_CLI(HTTP_Client_CLI::MODE_EMBEDDED);
         $RawClient->maxRetries = 1;
         $RawClient->retryJitter = 0.0;
         $RawClient->retryTimeout = 0;
         $DelayMethod = new ReflectionMethod(HTTP_Client_CLI::class, 'delay');
         $FakeReq = new ClientRequest;
         $FakeResp600 = new ClientResponse;
         $FakeResp600->Header->define("Retry-After: 600\r\n");
         $FakeResp600->Header->build();
         $FakeRespHuge = new ClientResponse;
         $FakeRespHuge->Header->define('Retry-After: ' . str_repeat('9', 40) . "\r\n");
         $FakeRespHuge->Header->build();
         $A['http_retry_clamp'] = [
            $DelayMethod->invoke($RawClient, $FakeReq, $FakeResp600),
            $DelayMethod->invoke($RawClient, $FakeReq, $FakeRespHuge)
         ];

         // @ h8: a second close() sends no second DELETE
         $Fake = $Fakes[] = Fake::start([
            Fake::refuse(404, -32601, 'Method not found'),
            Fake::answer('{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}', headers: ['Mcp-Session-Id' => 's-once']),
            ['status' => 202, 'headers' => [], 'body' => ''],
            Fake::answer('{"content":[]}'),
            ['status' => 200, 'headers' => [], 'body' => ''],
            ['status' => 200, 'headers' => [], 'body' => '']
         ]);
         $Transport = new MCP_Client_CLI($Fake->URL, timeout: 3);
         $Client = new MCP_Client($Transport, 'App', '1');
         $Client->call('echo');
         $Client->close();
         $Client->close();
         $Transport->close();
         $A['h8'] = Fake::trace($Fake->stop());

         // @ TEST-49: Reflection check on every #[SensitiveParameter] of MCP_Client_CLI & Resources\HTTP
         $Marks = [
            [MCP_Client_CLI::class, '__construct', 'URL'],
            [MCP_Client_CLI::class, '__construct', 'Token'],
            [MCP_Client_CLI::class, '__construct', 'secure'],
            [MCP_Client_CLI::class, 'end', 'session'],
            [MCP_Client_CLI::class, 'stream', 'headers'],
            [MCP_Client_CLI::class, 'request', 'headers'],
            [HTTP::class, '__construct', 'secure'],
         ];
         $unmarked = [];
         foreach ($Marks as [$class, $method, $parameter]) {
            $Param = new ReflectionParameter([$class, $method], $parameter);
            if ($Param->getAttributes(SensitiveParameter::class) === []) {
               $unmarked[] = "{$class}::{$method}(\${$parameter})";
            }
         }
         $A['marks'] = $unmarked;

         // @ TEST-49: Real stack-trace capture under zend.exception_ignore_args=0
         $password = 'SYNTH-MCP-HTTP-URL-PASS-49';
         $tokenSecret = 'SYNTH-MCP-HTTP-BEARER-49';
         $passphrase = 'SYNTH-MCP-HTTP-PASSPHRASE-49';
         $sessionSecret = 'SYNTH-MCP-HTTP-SESSION-49';
         $secrets = [$password, $tokenSecret, $passphrase, $sessionSecret];

         $Dumper = new Dumper('plain');
         $Dumper->strings = 1_000_000;
         $Dumper->items = 10_000;
         $Frames = static function (Throwable $Throwable): array {
            $Trace = $Throwable->getTrace();
            $last = 0;
            foreach ($Trace as $index => $Frame) {
               if (($Frame['file'] ?? '') === __FILE__) {
                  $last = $index;
               }
            }

            return array_slice($Trace, 0, $last + 1);
         };
         $Channels = [
            'print_r' => static fn (Throwable $Throwable): string => print_r($Frames($Throwable), true),
            'getTraceAsString' => static fn (Throwable $Throwable): string => $Throwable->getTraceAsString(),
            'Dumper' => static fn (Throwable $Throwable): string => $Dumper->dump($Frames($Throwable))
         ];
         $Find = static function (null|Throwable $Throwable) use ($Channels, $secrets): array {
            $found = [];
            foreach ($Channels as $channel => $Channel) {
               $output = $Throwable === null ? '' : $Channel($Throwable);
               foreach ($secrets as $secret) {
                  if (str_contains($output, $secret)) {
                     $found[] = "{$secret}@{$channel}";
                  }
               }
            }

            return $found;
         };
         $Arg = static function (null|Throwable $Throwable, string $class, string $function, string $parameter): mixed {
            $pos = new ReflectionParameter([$class, $function], $parameter)->getPosition();
            foreach ($Throwable?->getTrace() ?? [] as $Frame) {
               if (($Frame['class'] ?? '') === $class && $Frame['function'] === $function) {
                  return $Frame['args'][$pos] ?? null;
               }
            }

            return null;
         };

         $ignore = ini_get('zend.exception_ignore_args');
         $length = ini_get('zend.exception_string_param_max_len');
         $ignoring = ini_set('zend.exception_ignore_args', '0');
         $lengthening = ini_set('zend.exception_string_param_max_len', '1000000');
         try {
            $A['trace_ini'] = $ignoring !== false && $lengthening !== false;

            // Positive control
            $Unmarked = static function (mixed ...$values): never {
               throw new RuntimeException('unmarked');
            };
            $Control = null;
            try {
               $Unmarked(...$secrets);
            }
            catch (RuntimeException $Exception) {
               $Control = $Exception;
            }
            $A['control'] = count($Find($Control)) === count($secrets) * count($Channels);

            // 1. __construct($URL, $Token, ..., $secure) — InvalidArgumentException on timeout: 0
            $CtorThrown = null;
            try {
               new MCP_Client_CLI(
                  "https://user:{$password}@127.0.0.1:1/mcp",
                  Token: static fn (): string => $tokenSecret,
                  timeout: 0,
                  secure: ['passphrase' => $passphrase]
               );
            }
            catch (InvalidArgumentException $Exception) {
               $CtorThrown = $Exception;
            }
            $A['trace_ctor'] = [
               $Arg($CtorThrown, MCP_Client_CLI::class, '__construct', 'URL') instanceof SensitiveParameterValue,
               $Arg($CtorThrown, MCP_Client_CLI::class, '__construct', 'Token') instanceof SensitiveParameterValue,
               $Arg($CtorThrown, MCP_Client_CLI::class, '__construct', 'secure') instanceof SensitiveParameterValue,
               $Find($CtorThrown)
            ];

            // 2. end($session) -> request($headers) — Token closure captures throwable with both frames on stack
            $EndCaptured = null;
            $EndTransport = new MCP_Client_CLI(
               'http://127.0.0.1:1/mcp',
               Token: static function () use (&$EndCaptured): null|string {
                  $EndCaptured = new RuntimeException('end-trace');
                  throw $EndCaptured;
               },
               timeout: 1,
               connectTimeout: 1
            );
            $EndTransport->end($sessionSecret, '2025-11-25');
            $A['trace_end'] = [
               $EndCaptured !== null,
               $Arg($EndCaptured, MCP_Client_CLI::class, 'end', 'session') instanceof SensitiveParameterValue,
               $Arg($EndCaptured, MCP_Client_CLI::class, 'request', 'headers') instanceof SensitiveParameterValue,
               $Find($EndCaptured)
            ];

            // 3. send() -> request($headers) with Bearer token and Mcp-Session-Id on Resolution/connection error
            $ReqThrown = null;
            $ReqTransport = new MCP_Client_CLI(
               'http://mcp-trace.example.test:1/mcp',
               Token: static fn (): string => $tokenSecret,
               timeout: 1,
               connectTimeout: 1,
               Resolution: static function (): array {
                  throw new RuntimeException('dial-trace');
               }
            );
            try {
               $ReqTransport->send(new Exchange(
                  message: '{"jsonrpc":"2.0","id":1,"method":"ping"}',
                  id: 1,
                  revision: '2025-11-25',
                  session: $sessionSecret
               ));
            }
            catch (Throwable $Throwable) {
               $ReqThrown = $Throwable;
            }
            $A['trace_req'] = [
               $ReqThrown !== null,
               $Arg($ReqThrown, MCP_Client_CLI::class, 'stream', 'headers') instanceof SensitiveParameterValue,
               $Arg($ReqThrown, MCP_Client_CLI::class, 'request', 'headers') instanceof SensitiveParameterValue,
               $Find($ReqThrown)
            ];

            // 4. Direct refused connection inside request(): Failure thrown from MCP_Client_CLI::request() itself
            $RefusedThrown = null;
            $RefusedTransport = new MCP_Client_CLI(
               "http://user:{$password}@127.0.0.1:1/mcp",
               Token: static fn (): string => $tokenSecret,
               timeout: 1,
               connectTimeout: 1
            );
            try {
               $RefusedTransport->send(new Exchange(
                  message: '{"jsonrpc":"2.0","id":1,"method":"ping"}',
                  id: 1,
                  revision: '2025-11-25',
                  session: $sessionSecret
               ));
            }
            catch (Failure $Caught) {
               $RefusedThrown = $Caught;
            }
            $A['trace_refused'] = [
               $RefusedThrown !== null,
               $Arg($RefusedThrown, MCP_Client_CLI::class, 'stream', 'headers') instanceof SensitiveParameterValue,
               $Arg($RefusedThrown, MCP_Client_CLI::class, 'request', 'headers') instanceof SensitiveParameterValue,
               $Find($RefusedThrown)
            ];

            // 5. Resources\HTTP::__construct($secure) masks TLS passphrase when throwing outside reactor
            $root = dirname(__DIR__, 5);
            $probeResource = <<<'PHP'
               [, $root, $passphrase] = $_SERVER['argv'];
               spl_autoload_register(static function (string $class) use ($root): void {
                  $file = $root . '/' . str_replace('\\', '/', $class) . '.php';
                  if (is_file($file)) {
                     require $file;
                  }
               });
               ini_set('zend.exception_ignore_args', '0');
               ini_set('zend.exception_string_param_max_len', '1000000');
               $Thrown = null;
               try {
                  new Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP(
                     host: '127.0.0.1',
                     port: 443,
                     secure: ['passphrase' => $passphrase]
                  );
               }
               catch (RuntimeException $Exception) {
                  $Thrown = $Exception;
               }
               $pos = (new ReflectionParameter([Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP::class, '__construct'], 'secure'))->getPosition();
               $arg = null;
               foreach ($Thrown?->getTrace() ?? [] as $Frame) {
                  if (($Frame['class'] ?? '') === Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP::class && $Frame['function'] === '__construct') {
                     $arg = $Frame['args'][$pos] ?? null;
                     break;
                  }
               }
               $Dumper = new Bootgly\ABI\Debugging\Data\Vars\Dumper('plain');
               $Dumper->strings = 1_000_000;
               $Dumper->items = 10_000;
               $leaked = [];
               foreach ([
                  'print_r' => $Thrown === null ? '' : print_r($Thrown->getTrace(), true),
                  'getTraceAsString' => $Thrown === null ? '' : $Thrown->getTraceAsString(),
                  'Dumper' => $Thrown === null ? '' : $Dumper->dump($Thrown->getTrace()),
               ] as $ch => $out) {
                  if (str_contains($out, $passphrase)) {
                     $leaked[] = $ch;
                  }
               }
               echo json_encode([$Thrown !== null, $arg instanceof SensitiveParameterValue, $leaked]);
               PHP;
            $ResPipes = [];
            $resProc = proc_open([PHP_BINARY, '-r', $probeResource, '--', $root, $passphrase], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $ResPipes);
            $resOut = '';
            if ($resProc !== false) {
               $resOut = (string) stream_get_contents($ResPipes[1]);
               fclose($ResPipes[0]);
               fclose($ResPipes[1]);
               fclose($ResPipes[2]);
               proc_close($resProc);
            }
            $A['trace_resource'] = json_decode($resOut, associative: true);
         }
         finally {
            ini_set('zend.exception_ignore_args', (string) $ignore);
            ini_set('zend.exception_string_param_max_len', (string) $length);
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

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      $Expected = [
         'h5: an SSE event with method + id + result is skipped for the real response' => [$A['h5'] ?? null, 'real'],
         'h6: Exchange deadline is halved between dial and answer' => [
            [$A['h6'][0] ?? null, $A['h6'][1] ?? null],
            ['Timeout', true]
         ],
         'NAN timeout and connectTimeout are rejected by constructor' => [
            $A['nan_timeouts'] ?? null,
            ['timeout' => true, 'connectTimeout' => true]
         ],
         'HTTP_Client_CLI::delay() keeps its 300 s MAX_RETRY_AFTER clamp' => [
            $A['http_retry_clamp'] ?? null,
            [300.0, 300.0]
         ],
         'h8: a second close() sends no second DELETE' => [
            $A['h8'] ?? null,
            ['server/discover', 'initialize', 'notifications/initialized', 'tools/call', 'DELETE']
         ],
         'TEST-49: all MCP_Client_CLI and Resources\HTTP secret parameters carry #[SensitiveParameter]' => [$A['marks'] ?? null, []],
         'TEST-49: trace args enabled at full length' => [$A['trace_ini'] ?? null, true],
         'TEST-49: positive control leaks all secrets in all channels' => [$A['control'] ?? null, true],
         'TEST-49: __construct() trace masks URL, Token and secure with zero leaks' => [$A['trace_ctor'] ?? null, [true, true, true, []]],
         'TEST-49: end() and request() frames mask session and headers with zero leaks' => [$A['trace_end'] ?? null, [true, true, true, []]],
         'TEST-49: send() -> request() trace masks headers (session + Bearer) with zero leaks' => [$A['trace_req'] ?? null, [true, true, true, []]],
         'TEST-49: refused-connection Failure from request() masks headers with zero leaks' => [$A['trace_refused'] ?? null, [true, true, true, []]],
         'TEST-49: Resources\HTTP::__construct() trace masks secure passphrase with zero leaks' => [$A['trace_resource'] ?? null, [true, true, []]],
      ];
      foreach ($Expected as $description => [$actual, $value]) {
         yield new Assertion(
            description: $description,
            fallback: "Failed — {$evidence}"
         )
            ->expect($actual)
            ->to->be($value)
            ->assert();
      }
   })
);
