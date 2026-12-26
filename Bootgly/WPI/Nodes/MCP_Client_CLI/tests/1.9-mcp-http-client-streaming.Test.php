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


use const PHP_BINARY;
use function array_fill;
use function array_filter;
use function array_map;
use function bin2hex;
use function count;
use function explode;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function glob;
use function gmdate;
use function hrtime;
use function implode;
use function intdiv;
use function is_array;
use function is_dir;
use function is_file;
use function is_resource;
use function json_decode;
use function json_encode;
use function preg_match;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function rmdir;
use function str_contains;
use function str_repeat;
use function stream_select;
use function stream_set_blocking;
use function stream_set_timeout;
use function strlen;
use function strpos;
use function substr;
use function time;
use function trim;
use function unlink;
use function urlencode;
use function usleep;
use Generator;
use RuntimeException;
use Throwable;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test\Separator;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Exchange;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Rejection;
use Bootgly\API\RPC\MCP_Client\Transport;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Suite\Test;
use Bootgly\WPI\Nodes\MCP_Client_CLI;


require_once __DIR__ . '/Fake.php';


/**
 * Phase 4 streaming MCP HTTP client contract:
 * 1. Open SSE streams return right after the matched response (and `Connection: close`
 *    skips the keep-alive grace); trailing chunks past `GRACE_BYTES` cancel immediately
 *    while small trailing chunks + EOF still reuse the pooled connection.
 * 2. Consecutive SSE calls (immediate EOF or within keep-alive grace) reuse ONE TCP connection.
 * 3. A reused connection dropped after reading `POST tools/call` receives it ONCE (never re-POSTed).
 * 4. Wire-byte bounds (`maxWireBytes = $bytes`) reject chunked floods, chunk-extension
 *    amplification, head-only `Content-Length` stalls (0 body bytes), and long status lines.
 * 5. Legacy `Last-Event-ID` `GET` resume: mid-stream abort, no-new-`id:` abort across hops,
 *    multi-hop priming + `retry:` delays, `retry:` > deadline, non-halved `GET` timeout,
 *    `RESUMES` cap, 5th-`GET` abort, `id:` reset, C0-control `id:` rejection, `401`/`404`/`503`/
 *    `200 JSON` handling without re-POSTing, `Timeout` non-resume, `initialize`-over-SSE session
 *    forwarding/rejection, and stateless non-resume (EOF & TCP abort).
 * 6. `429`/`503` with `Retry-After` (delta-seconds > 300 and HTTP-date) surfaces raw seconds
 *    on `Failure::$retryAfter` without auto-retrying.
 * 7. Non-blocking `defer()` proof (concurrent `/health` answered during `retry:` sleep) and
 *    pre-`defer()` construction using live `WPI->Response->sleep()`.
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
      $Servers = [];
      $scratchDir = Temporaries::reserve('mcp-http-streaming');
      $seq = 0;

      // ! Dedicated keep-alive/streaming scripted TCP server (tracks exact accept() count)
      $serverCode = <<<'PHP'
         [, $scriptFile, $logFile] = $argv;
         $steps = json_decode((string) file_get_contents($scriptFile), true);
         $Server = stream_socket_server('tcp://127.0.0.1:0');
         $name = (string) stream_socket_get_name($Server, false);
         fwrite(STDOUT, substr($name, strrpos($name, ':') + 1) . "\n");
         fflush(STDOUT);
         stream_set_blocking(STDIN, false);

         $connections = 0;
         $stepIndex = 0;
         $Held = [];
         $lastId = 0;

         $encodeChunk = static fn (string $data): string => dechex(strlen($data)) . "\r\n{$data}\r\n";

         while (true) {
            foreach ($Held as $k => [$H, $until]) {
               if (microtime(true) >= $until) {
                  @fclose($H);
                  unset($Held[$k]);
               }
            }
            $R = [$Server, STDIN];
            $W = null;
            $E = null;
            if (@stream_select($R, $W, $E, 0, 20_000) === false) {
               continue;
            }
            if (in_array(STDIN, $R, true)) {
               $c = fread(STDIN, 1024);
               if ($c === '' && feof(STDIN)) {
                  break;
               }
            }
            if (in_array($Server, $R, true) === false) {
               continue;
            }
            $Conn = @stream_socket_accept($Server, 1);
            if ($Conn === false) {
               continue;
            }
            if (function_exists('socket_import_stream')) {
               $rawSock = @socket_import_stream($Conn);
               if ($rawSock !== false) {
                  @socket_set_option($rawSock, SOL_TCP, TCP_NODELAY, 1);
               }
            }
            $connections++;
            $connNum = $connections;
            $buf = '';

            // Keep-alive loop on one TCP connection
            while (true) {
               while (($end = strpos($buf, "\r\n\r\n")) === false) {
                  $chunk = @fread($Conn, 65536);
                  if ($chunk === '' || $chunk === false) {
                     break 2;
                  }
                  $buf .= $chunk;
               }
               $head = substr($buf, 0, $end);
               $buf = substr($buf, $end + 4);
               $lines = explode("\r\n", $head);
               [$method, $target] = explode(' ', (string) array_shift($lines)) + ['', ''];
               $headers = [];
               $cl = 0;
               foreach ($lines as $line) {
                  $colon = strpos($line, ':');
                  if ($colon !== false) {
                     $k = strtolower(substr($line, 0, $colon));
                     $v = ltrim(substr($line, $colon + 1));
                     $headers[$k] = $v;
                     if ($k === 'content-length') {
                        $cl = (int) $v;
                     }
                  }
               }
               while (strlen($buf) < $cl) {
                  $chunk = @fread($Conn, 65536);
                  if ($chunk === '' || $chunk === false) {
                     break 2;
                  }
                  $buf .= $chunk;
               }
               $body = substr($buf, 0, $cl);
               $buf = substr($buf, $cl);
               $decoded = json_decode($body, true);
               if (is_array($decoded) && isset($decoded['id'])) {
                  $lastId = $decoded['id'];
               }
               $idForSub = is_array($decoded) && array_key_exists('id', $decoded) ? $decoded['id'] : $lastId;
               file_put_contents($logFile, json_encode([
                  'conn' => $connNum,
                  'connections' => $connections,
                  'method' => $method,
                  'rpc' => is_array($decoded) ? ($decoded['method'] ?? null) : null,
                  'headers' => $headers,
                  'at' => (int) hrtime(true)
               ]) . "\n", FILE_APPEND);

               $step = $steps[min($stepIndex, count($steps) - 1)];
               $stepIndex++;

               if (! empty($step['beforeHeadersMs'])) {
                  usleep((int) $step['beforeHeadersMs'] * 1000);
               }

               if (! empty($step['drop'])) {
                  @fclose($Conn);
                  continue 2;
               }

               $sub = static fn (string $s) => str_replace('{id}', (string) $idForSub, $s);

               if (isset($step['rawWire'])) {
                  @fwrite($Conn, $sub((string) $step['rawWire']));
                  if (! empty($step['hold'])) {
                     $Held[] = [$Conn, microtime(true) + (float) $step['hold']];
                     continue 2;
                  }
                  @fclose($Conn);
                  continue 2;
               }

               $status = (int) ($step['status'] ?? 200);
               $respHeaders = $step['headers'] ?? [];
               $keepAlive = (bool) ($step['keepAlive'] ?? true);
               $mode = (string) ($step['mode'] ?? 'fixed');

               if ($mode === 'chunked') {
                  $wire = "HTTP/1.1 {$status} OK\r\nTransfer-Encoding: chunked\r\n"
                     . ($keepAlive ? "Connection: keep-alive\r\n" : "Connection: close\r\n");
                  foreach ($respHeaders as $k => $v) {
                     $wire .= "{$k}: {$v}\r\n";
                  }
                  $wire .= "\r\n";
                  $chunks = $step['chunks'] ?? [];
                  $first = $chunks[0] ?? null;
                  if ($first !== null && (is_array($first) === false || empty($first['delayMs']))) {
                     $firstData = $sub(is_array($first) ? (string) ($first['data'] ?? '') : (string) $first);
                     if ($firstData !== '') {
                        $wire .= $encodeChunk($firstData);
                     }
                     array_shift($chunks);
                  }
                  @fwrite($Conn, $wire);
                  @fflush($Conn);
                  foreach ($chunks as $item) {
                     if (is_array($item)) {
                        if (! empty($item['delayMs'])) {
                           usleep((int) $item['delayMs'] * 1000);
                        }
                        $data = $sub((string) ($item['data'] ?? ''));
                        if ($data !== '') {
                           @fwrite($Conn, $encodeChunk($data));
                           @fflush($Conn);
                        }
                     }
                     else {
                        $data = $sub((string) $item);
                        if ($data !== '') {
                           @fwrite($Conn, $encodeChunk($data));
                           @fflush($Conn);
                        }
                     }
                  }
                  if (! empty($step['endDelayMs'])) {
                     usleep((int) $step['endDelayMs'] * 1000);
                  }
                  if (! empty($step['finish'])) {
                     @fwrite($Conn, "0\r\n\r\n");
                     @fflush($Conn);
                  }
                  if (! empty($step['hold'])) {
                     $Held[] = [$Conn, microtime(true) + (float) $step['hold']];
                     continue 2;
                  }
                  if (! empty($step['abort'])) {
                     @fclose($Conn);
                     continue 2;
                  }
                  if ($keepAlive === false) {
                     @fclose($Conn);
                     continue 2;
                  }
               }
               else {
                  $content = $sub((string) ($step['body'] ?? ''));
                  $wire = "HTTP/1.1 {$status} Status\r\nContent-Length: " . strlen($content) . "\r\n"
                     . ($keepAlive ? "Connection: keep-alive\r\n" : "Connection: close\r\n");
                  foreach ($respHeaders as $k => $v) {
                     $wire .= "{$k}: {$v}\r\n";
                  }
                  $wire .= "\r\n{$content}";
                  @fwrite($Conn, $wire);
                  if ($keepAlive === false) {
                     @fclose($Conn);
                     continue 2;
                  }
               }
            }
            @fclose($Conn);
         }
         PHP;

      $Start = static function (array $steps) use (&$Servers, &$seq, $scratchDir, $serverCode): object {
         $id = ++$seq;
         $scriptFile = "{$scratchDir}/s-{$id}.json";
         $logFile = "{$scratchDir}/l-{$id}.jsonl";
         file_put_contents($scriptFile, json_encode($steps));
         file_put_contents($logFile, '');
         $pipes = [];
         $proc = proc_open(
            [PHP_BINARY, '-r', $serverCode, '--', $scriptFile, $logFile],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
         );
         if (is_resource($proc) === false) {
            @unlink($scriptFile);
            @unlink($logFile);
            throw new RuntimeException('Streaming server failed to start');
         }
         $R = [$pipes[1]];
         $W = null;
         $E = null;
         if (stream_select($R, $W, $E, 5) !== 1) {
            foreach ($pipes as $P) {
               @fclose($P);
            }
            @proc_terminate($proc, 9);
            @proc_close($proc);
            @unlink($scriptFile);
            @unlink($logFile);
            throw new RuntimeException('Streaming server gave no port');
         }
         $port = (int) trim((string) fgets($pipes[1]));
         stream_set_blocking($pipes[1], false);
         $path = '/stream/' . $id . '-' . bin2hex(random_bytes(6));
         $Handle = new class ($proc, $pipes, $scriptFile, $logFile, $port, $path) {
            /** @var null|resource */
            public $proc;
            /** @var array<int,resource> */
            public array $pipes;
            public string $scriptFile;
            public string $logFile;
            public int $port;
            public string $path;
            public string $URL;

            /**
             * @param resource $proc
             * @param array<int,resource> $pipes
             */
            public function __construct ($proc, array $pipes, string $scriptFile, string $logFile, int $port, string $path)
            {
               $this->proc = $proc;
               $this->pipes = $pipes;
               $this->scriptFile = $scriptFile;
               $this->logFile = $logFile;
               $this->port = $port;
               $this->path = $path;
               $this->URL = "http://127.0.0.1:{$port}{$path}";
            }

            /** @return array<int,array<string,mixed>> */
            public function stop (): array
            {
               if ($this->proc !== null) {
                  foreach ($this->pipes as $P) {
                     @fclose($P);
                  }
                  @proc_terminate($this->proc, 9);
                  @proc_close($this->proc);
                  $this->proc = null;
               }
               $rows = [];
               if (is_file($this->logFile)) {
                  foreach (explode("\n", trim((string) file_get_contents($this->logFile))) as $line) {
                     $d = json_decode($line, true);
                     if (is_array($d)) {
                        $rows[] = $d;
                     }
                  }
               }
               foreach ([$this->scriptFile, $this->logFile] as $f) {
                  if (is_file($f)) {
                     @unlink($f);
                  }
               }

               return $rows;
            }
         };
         $Servers[] = $Handle;

         return $Handle;
      };

      try {
         Fake::prime($hostPort, $testIndex);

         $statelessDiscover = [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","supportedVersions":["2026-07-28"],"capabilities":{"tools":{}}}}'
         ];
         $legacyDiscover404 = [
            'status' => 404,
            'headers' => ['Content-Type' => 'application/json'],
            'body' => '{"jsonrpc":"2.0","id":{id},"error":{"code":-32601,"message":"Method not found"}}'
         ];
         $legacyInit = static fn (string $sid): array => [
            'status' => 200,
            'headers' => ['Content-Type' => 'application/json', 'Mcp-Session-Id' => $sid],
            'body' => '{"jsonrpc":"2.0","id":{id},"result":{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}}'
         ];
         $accepted = ['status' => 202, 'headers' => [], 'body' => ''];
         $sseMatch = static fn (string $text): string => 'data: {"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","content":[{"type":"text","text":"' . $text . '"}]}}' . "\n\n";
         $sseLegacyMatch = static fn (string $text): string => 'data: {"jsonrpc":"2.0","id":{id},"result":{"content":[{"type":"text","text":"' . $text . '"}]}}' . "\n\n";
         $sseProgress = 'data: {"jsonrpc":"2.0","method":"notifications/progress","params":{"progressToken":1,"progress":1}}' . "\n\n";

         // 1a. Warmed SSE stream kept open after matched response returns in < 200 ms (NOT 5 s timeout!)
         $Srv = $Start([
            $statelessDiscover,
            [
               'status' => 200,
               'headers' => ['Content-Type' => 'application/json'],
               'body' => '{"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","tools":[]}}'
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseProgress, $sseMatch('fast-open')],
               'finish' => false,
               'hold' => 5
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $Client->list(); // warm discovery & TCP pool
         $started = (int) hrtime(true);
         $res = $Client->call('open');
         $elapsedMs = intdiv((int) hrtime(true) - $started, 1_000_000);
         $Client->close();
         $Srv->stop();
         $A['open_stream'] = [$res['content'][0]['text'] ?? null, $elapsedMs < 200, $elapsedMs];

         // 1b. Connection: close skips the 50 ms keep-alive grace and returns immediately (< 35 ms)
         $Srv = $Start([
            $statelessDiscover,
            [
               'status' => 200,
               'headers' => ['Content-Type' => 'application/json'],
               'body' => '{"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","tools":[]}}'
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('close-fast'), ['delayMs' => 25, 'data' => ": late\n"]],
               'keepAlive' => false,
               'finish' => false,
               'hold' => 5
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $Client->list(); // warm discovery before timing the Connection: close leg
         $started = (int) hrtime(true);
         $res = $Client->call('close_now');
         $closeMs = intdiv((int) hrtime(true) - $started, 1_000_000);
         $Client->close();
         $Srv->stop();
         $A['close_conn_fast'] = [$res['content'][0]['text'] ?? null, $closeMs < 35, $closeMs];

         // 1c. Trailing bytes > GRACE_BYTES cancel immediately (does NOT reuse connection even with finish: true)
         //     and preserve original matched answer
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [
                  $sseMatch('keep-original'),
                  ['delayMs' => 10, 'data' => str_repeat(": pad\n", 1024)],
                  ['delayMs' => 5, 'data' => $sseMatch('overwrite-attempt')]
               ],
               'endDelayMs' => 25,
               'finish' => true,
               'keepAlive' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('fresh-conn')],
               'finish' => true,
               'keepAlive' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5, bytes: 32_768), 'App', '1');
         $rOver1 = $Client->call('trailing_over')['content'][0]['text'] ?? null;
         $rOver2 = $Client->call('after_over')['content'][0]['text'] ?? null;
         $Client->close();
         $log = $Srv->stop();
         $A['trailing_over_grace'] = [$rOver1, $rOver2, $log[count($log) - 1]['connections'] ?? 0];

         // 1d. Small trailing comment (< GRACE_BYTES) + EOF preserves pooled TCP connection & original answer
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('small-1'), ['delayMs' => 5, 'data' => ": done\n"]],
               'finish' => true,
               'keepAlive' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('small-2')],
               'finish' => true,
               'keepAlive' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $r1 = $Client->call('s1')['content'][0]['text'] ?? null;
         $r2 = $Client->call('s2')['content'][0]['text'] ?? null;
         $Client->close();
         $log = $Srv->stop();
         $A['trailing_under_grace'] = [$r1, $r2, $log[count($log) - 1]['connections'] ?? 0];

         // 2a. Two consecutive SSE calls where server closes each stream immediately reuse ONE TCP connection
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseProgress, $sseMatch('call-1')],
               'finish' => true,
               'keepAlive' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('call-2')],
               'finish' => true,
               'keepAlive' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $r1 = $Client->call('one')['content'][0]['text'] ?? null;
         $r2 = $Client->call('two')['content'][0]['text'] ?? null;
         $Client->close();
         $log = $Srv->stop();
         $A['reuse_immediate'] = [$r1, $r2, $log[count($log) - 1]['connections'] ?? 0, count($log)];

         // 2b. Two consecutive SSE calls where terminal chunk arrives 10 ms later (within grace) reuse ONE TCP connection
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('grace-1')],
               'endDelayMs' => 10,
               'finish' => true,
               'keepAlive' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('grace-2')],
               'endDelayMs' => 10,
               'finish' => true,
               'keepAlive' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $r1 = $Client->call('g1')['content'][0]['text'] ?? null;
         $r2 = $Client->call('g2')['content'][0]['text'] ?? null;
         $Client->close();
         $log = $Srv->stop();
         $A['reuse_grace'] = [$r1, $r2, $log[count($log) - 1]['connections'] ?? 0, count($log)];

         // 3. Reused connection dropped after server reads POST tools/call -> received ONCE (never re-POSTed!)
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseMatch('warmup')],
               'finish' => true,
               'keepAlive' => true
            ],
            ['drop' => true]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $Client->call('warm');
         $dropKind = null;
         try {
            $Client->call('side_effect');
         }
         catch (Failure $Failure) {
            $dropKind = $Failure->kind->name;
         }
         $Client->close();
         $log = $Srv->stop();
         $RPCs = array_map(static fn (array $r): null|string => $r['rpc'], $log);
         $A['no_repost'] = [$dropKind, $RPCs, $log[count($log) - 1]['connections'] ?? 0];

         // 3b. Wire-byte bounds (maxWireBytes = $bytes): chunked flood, chunk-extension amplification,
         //     head-only Content-Length stall (0 body bytes), and long status-line head inclusion
         $Srv = $Start([
            $statelessDiscover,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [str_repeat(": keepalive\n", 400), $sseMatch('never')],
               'finish' => true
            ]
         ]);
         $chunkErr = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 3, bytes: 2048), 'App', '1'))->call('chunk_big');
         }
         catch (Failure $Failure) {
            $chunkErr = [$Failure->kind->name, str_contains($Failure->getMessage(), 'Response Too Large')];
         }
         $Srv->stop();
         $A['wire_cap_chunked'] = $chunkErr;

         $extChunk = '1;' . str_repeat('a;', 1500) . "a\r\n:\r\n";
         $Srv = $Start([
            $statelessDiscover,
            [
               'rawWire' => "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n" . $extChunk . $extChunk,
               'hold' => 2
            ]
         ]);
         $extErr = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 3, bytes: 4096), 'App', '1'))->call('ext_big');
         }
         catch (Failure $Failure) {
            $extErr = [$Failure->kind->name, str_contains($Failure->getMessage(), 'Response Too Large')];
         }
         $Srv->stop();
         $A['wire_cap_chunk_ext'] = $extErr;

         $Srv = $Start([
            $statelessDiscover,
            [
               'rawWire' => "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 100000000\r\n\r\n",
               'hold' => 3
            ]
         ]);
         $started = (int) hrtime(true);
         $stallErr = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 3, bytes: 4096), 'App', '1'))->call('head_stall');
         }
         catch (Failure $Failure) {
            $stallErr = [$Failure->kind->name, str_contains($Failure->getMessage(), 'Response Too Large'), intdiv((int) hrtime(true) - $started, 1_000_000) < 1000];
         }
         $Srv->stop();
         $A['wire_cap_head_stall'] = $stallErr;

         $longReason = str_repeat('X', 500);
         $smallBody = '{"jsonrpc":"2.0","id":{id},"result":{"resultType":"complete","content":[]}}';
         $Srv = $Start([
            $statelessDiscover,
            [
               'rawWire' => "HTTP/1.1 200 {$longReason}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($smallBody) . "\r\n\r\n{$smallBody}"
            ]
         ]);
         $statusErr = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 3, bytes: 600), 'App', '1'))->call('long_status');
         }
         catch (Failure $Failure) {
            $statusErr = [$Failure->kind->name, str_contains($Failure->getMessage(), 'Response Too Large')];
         }
         $Srv->stop();
         $A['wire_cap_status_line'] = $statusErr;

         // R1-L1: chunked huge declared chunk-size stall (`100000\r\n`, 0 body bytes) fails fast (< 200 ms)
         $Srv = $Start([
            $statelessDiscover,
            [
               'rawWire' => "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nTransfer-Encoding: chunked\r\n\r\n100000\r\n",
               'hold' => 3
            ]
         ]);
         $started = (int) hrtime(true);
         $chunkStallErr = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 3, bytes: 1024), 'App', '1'))->call('chunk_stall');
         }
         catch (Failure $Failure) {
            $chunkStallErr = [
               $Failure->kind->name,
               str_contains($Failure->getMessage(), 'Response Too Large'),
               intdiv((int) hrtime(true) - $started, 1_000_000) < 200
            ];
         }
         $Srv->stop();
         $A['wire_cap_chunk_stall'] = $chunkStallErr;

         // 4a. Broken legacy SSE stream (TCP abort mid-stream after id: evt-1) resumes via GET with Last-Event-ID
         $tokens = 0;
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-resume-1'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: evt-1\n{$sseProgress}"],
               'finish' => false,
               'abort' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["\xEF\xBB\xBF{$sseLegacyMatch('resumed-midstream')}"],
               'finish' => true
            ],
            ['status' => 200, 'headers' => [], 'body' => '']
         ]);
         $Client = new MCP_Client(
            new MCP_Client_CLI($Srv->URL, Token: static function () use (&$tokens): string {
               return 'tok-' . ++$tokens;
            }, timeout: 5),
            'App',
            '1'
         );
         $res = $Client->call('long_job');
         $Client->close();
         $log = $Srv->stop();
         $getReq = $log[4] ?? [];
         $A['resume_abort'] = [
            $res['content'][0]['text'] ?? null,
            array_map(static fn (array $r): string => $r['method'] . ':' . ($r['rpc'] ?? ''), $log),
            $getReq['headers']['last-event-id'] ?? null,
            $getReq['headers']['mcp-session-id'] ?? null,
            $getReq['headers']['mcp-protocol-version'] ?? null,
            $getReq['headers']['authorization'] ?? null
         ];

         // 4a2. Resumed GET attempt 1 aborts after `: ping\n\n` (no new id:) -> attempt 2 still resumes with evt-1 (CORR-2)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-no-new-id'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: evt-1\nretry: 20\n\n"],
               'abort' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [": ping\n\n"],
               'abort' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseLegacyMatch('attempt-2-ok')],
               'finish' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $res = $Client->call('flaky_get');
         $log = $Srv->stop();
         $A['resume_no_new_id'] = [
            $res['content'][0]['text'] ?? null,
            [$log[4]['headers']['last-event-id'] ?? null, $log[5]['headers']['last-event-id'] ?? null]
         ];

         // 4a3. GET resume does NOT halve timeout (timeout: 1.2s, answer at 800ms succeeds — CORR-1),
         //      AND enforces combined monotonicDeadline across POST (500ms) + GET (900ms) under timeout: 1.0s
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-full-window'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: w-1\n\n"],
               'finish' => true
            ],
            [
               'beforeHeadersMs' => 800,
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseLegacyMatch('full-window-ok')],
               'finish' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 1.2), 'App', '1');
         $res = $Client->call('slow_get');
         $Srv->stop();
         $A['resume_no_halve_timeout'] = $res['content'][0]['text'] ?? null;

         $Srv = $Start([
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: cd-1\n\n"],
               'endDelayMs' => 500,
               'finish' => true
            ],
            [
               'beforeHeadersMs' => 900,
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => [$sseLegacyMatch('too-late')],
               'finish' => true
            ]
         ]);
         $CombTransport = new MCP_Client_CLI($Srv->URL, timeout: 1.0);
         $started = (int) hrtime(true);
         $combKind = null;
         try {
            $CombTransport->send(new Exchange(
               message: '{"jsonrpc":"2.0","id":1,"method":"tools/call"}',
               id: 1,
               revision: '2025-11-25'
            ));
         }
         catch (Failure $Failure) {
            $combKind = $Failure->kind->name;
         }
         $combMs = intdiv((int) hrtime(true) - $started, 1_000_000);
         $CombTransport->close();
         $Srv->stop();
         $A['resume_combined_deadline'] = [$combKind, $combMs >= 900 && $combMs < 1300, $combMs];

         // R1-F1: delayed chunk 1 or delayed response headers on POST (800 ms) + retry: 800 under timeout: 1.0
         //        must anchor to post-connect dispatch (NOT first chunk) -> Timeout in < 1.15 s with 0 GETs
         foreach ([
            'resume_chunk_delay_deadline' => ['chunks' => [['delayMs' => 800, 'data' => "id: lag-1\nretry: 800\n\n"]]],
            'resume_head_delay_deadline' => ['beforeHeadersMs' => 800, 'chunks' => ["id: lag-2\nretry: 800\n\n"]]
         ] as $delayLabel => $postStep) {
            $Srv = $Start([
               $postStep + [
                  'mode' => 'chunked',
                  'headers' => ['Content-Type' => 'text/event-stream'],
                  'finish' => true
               ],
               [
                  'mode' => 'chunked',
                  'headers' => ['Content-Type' => 'text/event-stream'],
                  'chunks' => [$sseLegacyMatch('never-overrun')],
                  'finish' => true
               ]
            ]);
            $DelayTransport = new MCP_Client_CLI($Srv->URL, timeout: 1.0);
            $started = (int) hrtime(true);
            $delayKind = null;
            try {
               $DelayTransport->send(new Exchange(
                  message: '{"jsonrpc":"2.0","id":1,"method":"tools/call"}',
                  id: 1,
                  revision: '2025-11-25'
               ));
            }
            catch (Failure $Failure) {
               $delayKind = $Failure->kind->name;
            }
            $delayMs = intdiv((int) hrtime(true) - $started, 1_000_000);
            $DelayTransport->close();
            $log = $Srv->stop();
            $A[$delayLabel] = [
               $delayKind,
               $delayMs < 1150,
               count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET')),
               $delayMs
            ];
         }

         // 4b. Multi-hop priming events (id + retry:, no data:) respect retry: delay and advance Last-Event-ID
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-prime'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: p-1\nretry: 100\n\n"],
               'finish' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: p-2\nretry: 80\n\n"],
               'finish' => true
            ],
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: p-3\n{$sseLegacyMatch('multi-hop-ok')}"],
               'finish' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $res = $Client->call('polled');
         $log = $Srv->stop();
         $gap1Ms = isset($log[3], $log[4]) ? intdiv((int) $log[4]['at'] - (int) $log[3]['at'], 1_000_000) : 0;
         $gap2Ms = isset($log[4], $log[5]) ? intdiv((int) $log[5]['at'] - (int) $log[4]['at'], 1_000_000) : 0;
         $A['resume_retry'] = [
            $res['content'][0]['text'] ?? null,
            [$log[4]['headers']['last-event-id'] ?? null, $log[5]['headers']['last-event-id'] ?? null],
            $gap1Ms >= 85 && $gap2Ms >= 65
         ];

         // 4c. Server retry: exceeding remaining call deadline fails Timeout without exceeding deadline or issuing GET
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-retry-cap'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: slow-1\nretry: 5000\n\n"],
               'finish' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 2.0), 'App', '1');
         $started = (int) hrtime(true);
         $retryTimeoutKind = null;
         try {
            $Client->call('slow_retry');
         }
         catch (Failure $Failure) {
            $retryTimeoutKind = $Failure->kind->name;
         }
         $elapsedMs = intdiv((int) hrtime(true) - $started, 1_000_000);
         $log = $Srv->stop();
         $methods = array_map(static fn (array $r): string => $r['method'] . ':' . ($r['rpc'] ?? ''), $log);
         $A['resume_retry_deadline'] = [$retryTimeoutKind, $elapsedMs < 1500, $methods];

         // 4d. Resume attempt cap (MCP_Client_CLI::RESUMES = 5): stops after 5 GETs (clean close -> Protocol; abort -> Transport)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-cap'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: loop\nretry: 0\n\n"],
               'finish' => true
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $capFailure = null;
         try {
            $Client->call('endless_resume');
         }
         catch (Failure $Failure) {
            $capFailure = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $getCount = count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'));
         $callCount = count(array_filter($log, static fn (array $r): bool => $r['rpc'] === 'tools/call'));
         $A['resume_cap'] = [$capFailure, $getCount, $callCount];

         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-cap-abort'),
            $accepted,
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: loop-a\nretry: 0\n\n"],
               'abort' => true
            ]
         ]);
         $capAbort = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('endless_abort');
         }
         catch (Failure $Failure) {
            $capAbort = [$Failure->kind->name, $Failure->status];
         }
         $Srv->stop();
         $A['resume_cap_abort'] = $capAbort;

         // 4e. Non-200 & non-SSE GET resume responses: 404 (Protocol, no re-POST), 401 (Auth + challenge + retryAfter),
         //     503 (Transport + retryAfter), 200 application/json (Protocol)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-404'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: gone-1\n\n"], 'finish' => true],
            ['status' => 404, 'headers' => [], 'body' => '']
         ]);
         $f404 = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('once_only');
         }
         catch (Failure $Failure) {
            $f404 = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['resume_404_no_repost'] = [$f404, count(array_filter($log, static fn (array $r): bool => $r['rpc'] === 'tools/call'))];

         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-401'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: a-1\n\n"], 'finish' => true],
            ['status' => 401, 'headers' => ['WWW-Authenticate' => 'Bearer realm="resume"', 'Retry-After' => '400'], 'body' => '']
         ]);
         $f401 = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('auth_get');
         }
         catch (Failure $Failure) {
            $f401 = [$Failure->kind->name, $Failure->status, $Failure->challenge, $Failure->retryAfter];
         }
         $Srv->stop();
         $A['resume_401'] = $f401;

         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-503'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: b-1\n\n"], 'finish' => true],
            ['status' => 503, 'headers' => ['Retry-After' => '500'], 'body' => '']
         ]);
         $f503 = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('busy_get');
         }
         catch (Failure $Failure) {
            $f503 = [$Failure->kind->name, $Failure->status, $Failure->retryAfter];
         }
         $Srv->stop();
         $A['resume_503'] = $f503;

         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-json'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: j-1\n\n"], 'finish' => true],
            ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"jsonrpc":"2.0","id":1,"result":{}}']
         ]);
         $fJson = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('json_get');
         }
         catch (Failure $Failure) {
            $fJson = [$Failure->kind->name, $Failure->status];
         }
         $Srv->stop();
         $A['resume_200_json'] = $fJson;

         // 4e2. Explicit `id:\n\n` reset stops further GET resumes (CORR-5) & C0-control `id:` fails Protocol cleanly (SEC-2)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-reset'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: r-1\n\n"], 'finish' => true],
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id:\n\n"], 'finish' => true]
         ]);
         $fReset = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('reset_id');
         }
         catch (Failure $Failure) {
            $fReset = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['resume_id_reset'] = [$fReset, count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'))];

         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-ctrl'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: bad\x07ctrl\n\n"], 'finish' => true]
         ]);
         $fCtrl = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('ctrl_id');
         }
         catch (Throwable $Throwable) {
            $fCtrl = $Throwable instanceof Failure ? [$Throwable->kind->name, $Throwable->status] : [$Throwable::class, 0];
         }
         $log = $Srv->stop();
         $A['resume_invalid_ctrl_id'] = [$fCtrl, count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'))];

         // Oversized (> 4096 B) valid ASCII id: rejected cleanly with Protocol 200 (0 GETs)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-big-id'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ['id: ' . str_repeat('a', 5000) . "\n\n"], 'finish' => true]
         ]);
         $fBigId = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('big_id');
         }
         catch (Failure $Failure) {
            $fBigId = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['resume_oversized_id'] = [$fBigId, count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'))];

         // Mid-stream TCP abort after invalid id: fails Transport 0 (NOT Protocol 200) with 0 GETs
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-ctrl-abort'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: bad\x07ctrl\n\n"], 'abort' => true]
         ]);
         $fCtrlAbort = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('ctrl_abort');
         }
         catch (Failure $Failure) {
            $fCtrlAbort = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['resume_invalid_id_abort'] = [$fCtrlAbort, count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'))];

         // Depth > 512 events: small depth-513 event is fast-rejected without error; depth > 512 + > CONTAINERS still throws Protocol
         $smallDeep = 'data: {"a":' . str_repeat('[', 512) . str_repeat(']', 512) . "}\n\n";
         $Srv = $Start([
            $statelessDiscover,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => [$smallDeep, $sseMatch('after-deep')], 'finish' => true]
         ]);
         $res = (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('deep_small');
         $Srv->stop();
         $A['depth_small_skipped'] = $res['content'][0]['text'] ?? null;

         $hugeDeep = 'data: {"a":' . str_repeat('[', 520) . implode(',', array_fill(0, Transport::CONTAINERS, '[]')) . str_repeat(']', 520) . "}\n\n";
         $Srv = $Start([
            $statelessDiscover,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => [$hugeDeep], 'finish' => true]
         ]);
         $fDeepHuge = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('deep_huge');
         }
         catch (Failure $Failure) {
            $fDeepHuge = [$Failure->kind->name, $Failure->status];
         }
         $Srv->stop();
         $A['depth_over_containers'] = $fDeepHuge;

         // 4e3. Legacy POST hitting Timeout after emitting id: does NOT GET-resume; initialize-over-SSE session validation
         $Srv = $Start([
            [
               'mode' => 'chunked',
               'headers' => ['Content-Type' => 'text/event-stream'],
               'chunks' => ["id: t-1\n\n"],
               'finish' => false,
               'hold' => 3
            ]
         ]);
         $tFail = null;
         try {
            (new MCP_Client_CLI($Srv->URL, timeout: 5))->send(new Exchange(
               message: '{"jsonrpc":"2.0","id":1,"method":"tools/call"}',
               id: 1,
               revision: '2025-11-25',
               deadline: (int) hrtime(true) + 500_000_000
            ));
         }
         catch (Failure $Failure) {
            $tFail = $Failure->kind->name;
         }
         $log = $Srv->stop();
         $A['resume_timeout_no_get'] = [$tFail, count(array_filter($log, static fn (array $r): bool => $r['method'] === 'GET'))];

         foreach ([['valid', 'sid-init-ok', 'sid-init-ok'], ['invalid', 'bad session', null]] as [$label, $hdrSid, $expectedSid]) {
            $Srv = $Start([
               $legacyDiscover404,
               [
                  'mode' => 'chunked',
                  'headers' => ['Content-Type' => 'text/event-stream', 'Mcp-Session-Id' => $hdrSid],
                  'chunks' => ["id: init-1\n\n"],
                  'finish' => true
               ],
               [
                  'mode' => 'chunked',
                  'headers' => ['Content-Type' => 'text/event-stream', 'Mcp-Session-Id' => 'sid-final'],
                  'chunks' => ['data: {"jsonrpc":"2.0","id":{id},"result":{"protocolVersion":"2025-11-25","capabilities":{"tools":{}}}}' . "\n\n"],
                  'finish' => true
               ],
               $accepted,
               ['status' => 200, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"jsonrpc":"2.0","id":{id},"result":{"content":[{"type":"text","text":"ok"}]}}']
            ]);
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('x');
            $log = $Srv->stop();
            $A["resume_init_{$label}_sid"] = ($log[2]['headers']['mcp-session-id'] ?? null) === $expectedSid;
         }

         // 4f. Stateless SSE stream with id: does NOT resume via GET (both clean EOF and TCP abort)
         $Srv = $Start([
            $statelessDiscover,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: st-1\n{$sseProgress}"], 'finish' => true]
         ]);
         $stFail = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('stateless_cut');
         }
         catch (Failure $Failure) {
            $stFail = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['stateless_no_resume'] = [$stFail, array_map(static fn (array $r): string => $r['method'], $log)];

         $Srv = $Start([
            $statelessDiscover,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: st-2\n{$sseProgress}"], 'abort' => true]
         ]);
         $stAbort = null;
         try {
            (new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1'))->call('stateless_abort');
         }
         catch (Failure $Failure) {
            $stAbort = [$Failure->kind->name, $Failure->status];
         }
         $log = $Srv->stop();
         $A['stateless_abort_no_resume'] = [$stAbort, array_map(static fn (array $r): string => $r['method'], $log)];

         // 5. Retry-After surfacing (429 delta-seconds 600, 503 HTTP-date +600s, past date 0, invalid null) — no auto-retry
         $futureDate = gmdate('D, d M Y H:i:s', time() + 600) . ' GMT';
         $pastDate = gmdate('D, d M Y H:i:s', time() - 60) . ' GMT';
         $RetryCases = [
            '429_delta_600' => [429, '600'],
            '503_date_600' => [503, $futureDate],
            '429_past_date' => [429, $pastDate],
            '503_invalid' => [503, 'not-a-retry-after']
         ];
         foreach ($RetryCases as $label => [$code, $headerVal]) {
            $Srv = $Start([
               $statelessDiscover,
               ['status' => $code, 'headers' => ['Retry-After' => $headerVal], 'body' => '']
            ]);
            $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
            $caught = null;
            try {
               $Client->call('limited');
            }
            catch (Failure $Failure) {
               $caught = [$Failure->kind->name, $Failure->status, $Failure->retryAfter];
            }
            $log = $Srv->stop();
            $A[$label] = [$caught, count($log)];
         }

         // R1-L2: 503 with non-empty JSON-RPC error body + Retry-After: 600 exercises $Sink header capture
         //        and preserves both Failure::$retryAfter and Rejection previous exception
         $Srv = $Start([
            $statelessDiscover,
            [
               'status' => 503,
               'headers' => ['Content-Type' => 'application/json', 'Retry-After' => '600'],
               'body' => '{"jsonrpc":"2.0","id":{id},"error":{"code":-32000,"message":"Busy"}}'
            ]
         ]);
         $Client = new MCP_Client(new MCP_Client_CLI($Srv->URL, timeout: 5), 'App', '1');
         $caughtBody = null;
         try {
            $Client->call('busy');
         }
         catch (Failure $Failure) {
            $Previous = $Failure->getPrevious();
            $caughtBody = [
               $Failure->kind->name,
               $Failure->status,
               $Failure->retryAfter,
               $Previous instanceof Rejection ? [$Previous->getCode(), $Previous->getMessage()] : null
            ];
         }
         $log = $Srv->stop();
         $A['503_json_error_body'] = [$caughtBody, count($log)];

         // 6a. Inside defer(): concurrent GET /ping completes in < 200 ms WHILE /stream-proxy is inside a 400 ms retry: sleep (TP-3)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-defer'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: d-1\nretry: 400\n\n"], 'finish' => true],
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: d-2\n{$sseLegacyMatch('deferred-stream-ok')}"], 'finish' => false, 'hold' => 5],
            ['status' => 200, 'headers' => [], 'body' => '']
         ]);
         $ProxySocket = Fake::send($hostPort, "/stream-proxy?port={$Srv->port}&path=" . urlencode($Srv->path));
         usleep(80_000); // let worker enter the 400 ms retry: pause
         $pingStart = (int) hrtime(true);
         $PingSocket = Fake::send($hostPort, '/ping');
         stream_set_timeout($PingSocket, 5);
         $pingWire = '';
         $pingCode = 0;
         while (($sep = strpos($pingWire, "\r\n\r\n")) === false) {
            $chunk = fread($PingSocket, 4096);
            if ($chunk === '' || $chunk === false) {
               break;
            }
            $pingWire .= $chunk;
         }
         if ($sep !== false) {
            $pingHead = substr($pingWire, 0, $sep);
            $pingCode = (int) substr($pingHead, 9, 3);
            $cl = preg_match('/^content-length:\s*(\d+)/im', $pingHead, $m) === 1 ? (int) $m[1] : 0;
            while (strlen($pingWire) < $sep + 4 + $cl) {
               $chunk = fread($PingSocket, 4096);
               if ($chunk === '' || $chunk === false) {
                  break;
               }
               $pingWire .= $chunk;
            }
         }
         fclose($PingSocket);
         $pingMs = intdiv((int) hrtime(true) - $pingStart, 1_000_000);
         $ProxyResp = Fake::receive($ProxySocket);
         $Srv->stop();
         $A['deferred_stream'] = [$ProxyResp['code'], $ProxyResp['json'], $pingCode, $pingMs < 200, $pingMs];

         // 6b. MCP_Client_CLI constructed BEFORE defer() still honors retry: pause via WPI->Response->sleep() (CORR-3)
         $Srv = $Start([
            $legacyDiscover404,
            $legacyInit('s-defer-pre'),
            $accepted,
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: pre-1\nretry: 120\n\n"], 'finish' => true],
            ['mode' => 'chunked', 'headers' => ['Content-Type' => 'text/event-stream'], 'chunks' => ["id: pre-2\n{$sseLegacyMatch('deferred-pre-ok')}"], 'finish' => true],
            ['status' => 200, 'headers' => [], 'body' => '']
         ]);
         $PreSocket = Fake::send($hostPort, "/stream-proxy-pre?port={$Srv->port}&path=" . urlencode($Srv->path));
         $PreResp = Fake::receive($PreSocket);
         $log = $Srv->stop();
         $preGapMs = isset($log[3], $log[4]) ? intdiv((int) $log[4]['at'] - (int) $log[3]['at'], 1_000_000) : 0;
         $A['deferred_pre_construct'] = [$PreResp['code'], $PreResp['json'], $preGapMs >= 95, $preGapMs];
      }
      catch (Throwable $Throwable) {
         $Probe->error = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         foreach ($Servers as $Srv) {
            $Srv->stop();
         }
         foreach (glob("{$scratchDir}/*") ?: [] as $file) {
            @unlink($file);
         }
         if (is_dir($scratchDir)) {
            @rmdir($scratchDir);
         }
      }
      $Probe->answers = $A;

      return "GET /health HTTP/1.1\r\nHost: localhost\r\n\r\n";
   },
   response: $Routes,

   test: new Assertions(Case: function (string $response) use ($Probe): Generator {
      $A = $Probe->answers;
      $evidence = json_encode(['error' => $Probe->error, 'answers' => $A]);

      $dateRetry = $A['503_date_600'][0][2] ?? -1;
      $Expected = [
         'open SSE stream after matched response returns in < 200 ms' => [
            [$A['open_stream'][0] ?? null, $A['open_stream'][1] ?? null],
            ['fast-open', true]
         ],
         'Connection: close skips keep-alive grace and returns immediately' => [
            [$A['close_conn_fast'][0] ?? null, $A['close_conn_fast'][1] ?? null],
            ['close-fast', true]
         ],
         'trailing bytes > GRACE_BYTES cancel immediately (new conn) without overwriting matched answer' => [
            $A['trailing_over_grace'] ?? null,
            ['keep-original', 'fresh-conn', 2]
         ],
         'small trailing comment (< GRACE_BYTES) + EOF preserves pooled TCP connection' => [
            $A['trailing_under_grace'] ?? null,
            ['small-1', 'small-2', 1]
         ],
         'two SSE calls ending immediately reuse ONE TCP connection' => [
            $A['reuse_immediate'] ?? null,
            ['call-1', 'call-2', 1, 3]
         ],
         'two SSE calls ending within keep-alive grace reuse ONE TCP connection' => [
            $A['reuse_grace'] ?? null,
            ['grace-1', 'grace-2', 1, 3]
         ],
         'tools/call read on reused connection then dropped is received ONCE (never re-POSTed)' => [
            $A['no_repost'] ?? null,
            ['Transport', ['server/discover', 'tools/call', 'tools/call'], 1]
         ],
         'chunked SSE stream exceeding bytes fails Transport (Response Too Large)' => [
            $A['wire_cap_chunked'] ?? null,
            ['Transport', true]
         ],
         'chunk-extension wire amplification exceeding bytes fails Transport (Response Too Large)' => [
            $A['wire_cap_chunk_ext'] ?? null,
            ['Transport', true]
         ],
         'head-only Content-Length past bytes with 0 body bytes fails fast (< 1 s)' => [
            $A['wire_cap_head_stall'] ?? null,
            ['Transport', true, true]
         ],
         'status-line length counts toward bytes ("head included")' => [
            $A['wire_cap_status_line'] ?? null,
            ['Transport', true]
         ],
         'chunked declared chunk-size exceeding bytes stalls nothing and fails fast (< 200 ms)' => [
            $A['wire_cap_chunk_stall'] ?? null,
            ['Transport', true, true]
         ],
         'broken legacy SSE stream resumes via GET with Last-Event-ID, session, revision and fresh token' => [
            $A['resume_abort'] ?? null,
            [
               'resumed-midstream',
               ['POST:server/discover', 'POST:initialize', 'POST:notifications/initialized', 'POST:tools/call', 'GET:', 'DELETE:'],
               'evt-1',
               's-resume-1',
               '2025-11-25',
               'Bearer tok-5'
            ]
         ],
         'GET resume aborting before a new id: still continues to attempt 2 with preserved Last-Event-ID' => [
            $A['resume_no_new_id'] ?? null,
            ['attempt-2-ok', ['evt-1', 'evt-1']]
         ],
         'GET resume does not halve remaining timeout (800 ms answer succeeds under 1.2 s timeout)' => [
            $A['resume_no_halve_timeout'] ?? null,
            'full-window-ok'
         ],
         'GET resume enforces combined monotonicDeadline across POST (500 ms) + GET (900 ms) under timeout: 1.0 s' => [
            [$A['resume_combined_deadline'][0] ?? null, $A['resume_combined_deadline'][1] ?? null],
            ['Timeout', true]
         ],
         'delayed POST chunk 1 (800 ms) + retry: 800 under 1.0 s timeout fails Timeout in < 1.15 s with 0 GETs' => [
            [$A['resume_chunk_delay_deadline'][0] ?? null, $A['resume_chunk_delay_deadline'][1] ?? null, $A['resume_chunk_delay_deadline'][2] ?? null],
            ['Timeout', true, 0]
         ],
         'delayed POST response headers (800 ms) + retry: 800 under 1.0 s timeout fails Timeout in < 1.15 s with 0 GETs' => [
            [$A['resume_head_delay_deadline'][0] ?? null, $A['resume_head_delay_deadline'][1] ?? null, $A['resume_head_delay_deadline'][2] ?? null],
            ['Timeout', true, 0]
         ],
         'multi-hop priming events respect retry: delays and advance Last-Event-ID' => [
            $A['resume_retry'] ?? null,
            ['multi-hop-ok', ['p-1', 'p-2'], true]
         ],
         'retry: exceeding call deadline fails Timeout without exceeding deadline or sending premature GET' => [
            $A['resume_retry_deadline'] ?? null,
            ['Timeout', true, ['POST:server/discover', 'POST:initialize', 'POST:notifications/initialized', 'POST:tools/call', 'POST:notifications/cancelled']]
         ],
         'GET resume stops at MCP_Client_CLI::RESUMES (5) attempts and never re-POSTs' => [
            $A['resume_cap'] ?? null,
            [['Protocol', 200], MCP_Client_CLI::RESUMES, 1]
         ],
         'GET resume cap ending with TCP abort fails Transport' => [
            $A['resume_cap_abort'] ?? null,
            ['Transport', 0]
         ],
         'GET resume answered 404 never triggers re-initialize or re-POST of tools/call' => [
            $A['resume_404_no_repost'] ?? null,
            [['Protocol', 404], 1]
         ],
         'GET resume answered 401 surfaces Authentication challenge and Retry-After' => [
            $A['resume_401'] ?? null,
            ['Authentication', 401, 'Bearer realm="resume"', 400]
         ],
         'GET resume answered 503 surfaces Transport and raw Retry-After' => [
            $A['resume_503'] ?? null,
            ['Transport', 503, 500]
         ],
         'GET resume answered 200 application/json fails Protocol' => [
            $A['resume_200_json'] ?? null,
            ['Protocol', 200]
         ],
         'GET resume emitting empty id: resets cursor and stops further GETs' => [
            $A['resume_id_reset'] ?? null,
            [['Protocol', 200], 1]
         ],
         'C0 control byte in SSE id: fails cleanly with Protocol (no InvalidArgumentException)' => [
            $A['resume_invalid_ctrl_id'] ?? null,
            [['Protocol', 200], 0]
         ],
         'oversized (> 4096 B) SSE id: fails cleanly with Protocol 200 and 0 GETs' => [
            $A['resume_oversized_id'] ?? null,
            [['Protocol', 200], 0]
         ],
         'mid-stream TCP abort after invalid SSE id: fails Transport 0 (not Protocol 200) with 0 GETs' => [
            $A['resume_invalid_id_abort'] ?? null,
            [['Transport', 0], 0]
         ],
         'small depth-513 SSE event is skipped without error before real response' => [
            $A['depth_small_skipped'] ?? null,
            'after-deep'
         ],
         'depth > 512 event exceeding Transport::CONTAINERS still fails Protocol' => [
            $A['depth_over_containers'] ?? null,
            ['Protocol', 0]
         ],
         'legacy POST timing out after emitting id: fails Timeout with 0 GET resumes' => [
            $A['resume_timeout_no_get'] ?? null,
            ['Timeout', 0]
         ],
         'initialize-over-SSE forwards valid Mcp-Session-Id on GET resume' => [
            $A['resume_init_valid_sid'] ?? null,
            true
         ],
         'initialize-over-SSE omits invalid Mcp-Session-Id on GET resume' => [
            $A['resume_init_invalid_sid'] ?? null,
            true
         ],
         'stateless SSE stream with id: does NOT resume via GET on EOF' => [
            $A['stateless_no_resume'] ?? null,
            [['Protocol', 200], ['POST', 'POST']]
         ],
         'stateless SSE stream with id: does NOT resume via GET on TCP abort' => [
            $A['stateless_abort_no_resume'] ?? null,
            [['Transport', 0], ['POST', 'POST']]
         ],
         '429 with Retry-After: 600 surfaces raw 600 (unclamped) without auto-retrying' => [
            $A['429_delta_600'] ?? null,
            [['Transport', 429, 600], 2]
         ],
         '503 with HTTP-date Retry-After (+600s) surfaces raw ~600 (unclamped) without auto-retrying' => [
            [$A['503_date_600'][0][0] ?? null, $A['503_date_600'][0][1] ?? null, $dateRetry >= 590 && $dateRetry <= 610, $A['503_date_600'][1] ?? null],
            ['Transport', 503, true, 2]
         ],
         '429 with past HTTP-date Retry-After surfaces 0 without auto-retrying' => [
            $A['429_past_date'] ?? null,
            [['Transport', 429, 0], 2]
         ],
         '503 with invalid Retry-After surfaces null without auto-retrying' => [
            $A['503_invalid'] ?? null,
            [['Transport', 503, null], 2]
         ],
         '503 with non-empty JSON-RPC error body preserves both Retry-After: 600 and Rejection previous' => [
            $A['503_json_error_body'] ?? null,
            [['Transport', 503, 600, [-32000, 'Busy']], 2]
         ],
         'streamed SSE + Last-Event-ID retry: parks non-blockingly inside defer() (concurrent /ping < 200 ms)' => [
            [$A['deferred_stream'][0] ?? null, $A['deferred_stream'][1] ?? null, $A['deferred_stream'][2] ?? null, $A['deferred_stream'][3] ?? null],
            [200, ['text' => 'deferred-stream-ok'], 200, true]
         ],
         'MCP_Client_CLI constructed before defer() still honors retry: pause via live WPI->Response->sleep()' => [
            [$A['deferred_pre_construct'][0] ?? null, $A['deferred_pre_construct'][1] ?? null, $A['deferred_pre_construct'][2] ?? null],
            [200, ['text' => 'deferred-pre-ok'], true]
         ]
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
