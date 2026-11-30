<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


namespace Bootgly\CLI\MCP;


use const PHP_BINARY;
use function array_merge;
use function assert;
use function fclose;
use function fwrite;
use function json_encode;
use function proc_close;
use function proc_open;
use function rewind;
use function str_contains;
use function str_repeat;
use function stream_get_contents;
use function strlen;
use function tmpfile;

use Bootgly\ACI\Tests\Suite\Test;


/**
 * On the process's own stdout the output capture cannot be bypassed: a tool
 * that flushes, ends or cleans the output buffers — or ends the process
 * mid-call, or dies of memory exhaustion with `display_errors` on — still
 * prints to stderr only, and stdout keeps nothing but protocol lines. Errors
 * the process hides (`display_errors=0`, or any value PHP reads as off) stay
 * hidden — a value PHP reads as on displays on stderr — and a process where
 * `ini_set` is disabled still serves. A `\r\n` line of exactly `line` bytes (line ending
 * excluded) is served.
 */
return new Test(
   description: 'CLI\MCP: printed output cannot escape to stdout; CRLF at the bound',
   test: function () {
      // !
      $call = '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"echo","arguments":{}}}';
      $fixture = __DIR__ . '/stdio.php';
      $run = static function (array $environment, string $input, array $settings = ['display_errors=1']) use ($fixture): array {
         $command = [PHP_BINARY];
         foreach ($settings as $setting) {
            $command = array_merge($command, ['-d', $setting]);
         }
         $command[] = $fixture;
         // ! stderr to a file, never a pipe: a server that logs past the pipe buffer
         //   before it answers would block on it while stdout is read to its end
         $Error = tmpfile();
         $Process = proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $Error],
            $pipes,
            null,
            $environment
         );
         fwrite($pipes[0], $input);
         fclose($pipes[0]);
         $stdout = (string) stream_get_contents($pipes[1]);
         fclose($pipes[1]);
         $status = proc_close($Process);
         rewind($Error);
         $stderr = (string) stream_get_contents($Error);
         fclose($Error);

         return [$status, $stdout, $stderr];
      };

      // @ Flushed, ended and cleaned buffers
      [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'flush'], "{$call}\n");
      $shown = json_encode([$stdout, $stderr]);
      yield assert(
         assertion: $status === 0
            && $stdout === '{"jsonrpc":"2.0","id":3,"result":{"content":[{"type":"text","text":"{\"arguments\":[],\"context\":null}"}],"isError":false}}' . "\n",
         description: "stdout keeps only the answer line when a tool flushes or ends the buffers: {$shown}"
      );
      yield assert(
         assertion: str_contains($stderr, 'a stray echo from the tool')
            && str_contains($stderr, 'after ob_flush')
            && str_contains($stderr, 'after ob_end_flush')
            && str_contains($stderr, 'after ob_end_clean')
            && str_contains($stderr, 'after ob_get_clean'),
         description: "everything the tool printed lands on stderr: {$shown}"
      );

      // @ The process ends mid-call: the shutdown flush goes through the capture
      [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'exit'], "{$call}\n");
      $shown = json_encode([$stdout, $stderr]);
      yield assert(
         assertion: $status === 3 && $stdout === '' && str_contains($stderr, 'before exit'),
         description: "output printed before the process ends lands on stderr (status {$status}): {$shown}"
      );

      // @ The process dies of memory exhaustion: the fatal error is displayed on stderr
      [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'memory'], "{$call}\n");
      $shown = json_encode([$stdout, $stderr]);
      yield assert(
         assertion: $status === 255 && $stdout === '' && str_contains($stderr, 'Allowed memory size'),
         description: "a memory-exhaustion fatal error never reaches stdout (status {$status}): {$shown}"
      );

      // @ Hidden errors stay hidden
      [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'memory'], "{$call}\n", ['display_errors=0', 'log_errors=0']);
      $shown = json_encode([$stdout, $stderr]);
      yield assert(
         assertion: $status === 255 && $stdout === '' && str_contains($stderr, 'Allowed memory size') === false,
         description: "with display_errors=0 the fatal error is displayed nowhere (status {$status}): {$shown}"
      );

      // @ A value PHP reads as off (neither a keyword nor a non-zero number)
      [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'memory'], "{$call}\n", ['display_errors=foo', 'log_errors=0']);
      $shown = json_encode([$stdout, $stderr]);
      yield assert(
         assertion: $status === 255 && $stdout === '' && str_contains($stderr, 'Allowed memory size') === false,
         description: "display_errors=foo is off for PHP and stays off (status {$status}): {$shown}"
      );

      // @@ Values read the way PHP reads them: the low byte of the leading
      //   number, keywords as written — shown on stderr, or hidden
      foreach ([
         '1e-5' => true,
         '-1' => true,
         '9223372036854775808' => true,
         '256' => false,
         ' on' => false,
         '-9223372036854775808' => false,
         '0x1' => false
      ] as $value => $shown) {
         [$status, $stdout, $stderr] = $run(['MCP_STDIO_LEAK' => 'memory', 'MCP_STDIO_DISPLAY' => (string) $value], "{$call}\n", ['log_errors=0']);
         $output = json_encode([$value, $stdout, $stderr]);
         $reading = $shown ? 'is on for PHP and displays on stderr' : 'is off for PHP and stays off';
         yield assert(
            assertion: $status === 255 && $stdout === '' && str_contains($stderr, 'Allowed memory size') === $shown,
            description: "display_errors=\"{$value}\" {$reading} (status {$status}): {$output}"
         );
      }

      // @ ini_set disabled
      $ping = '{"jsonrpc":"2.0","id":1,"method":"ping"}';
      [$status, $stdout] = $run([], "{$ping}\n", ['display_errors=1', 'disable_functions=ini_set']);
      $shown = json_encode($stdout);
      yield assert(
         assertion: $status === 0 && $stdout === '{"jsonrpc":"2.0","id":1,"result":{}}' . "\n",
         description: "a process with ini_set disabled still serves (status {$status}): {$shown}"
      );

      // @ CRLF at the bound
      [$status, $stdout] = $run(['MCP_STDIO_LINE' => (string) strlen($ping)], "{$ping}\r\n{$ping}\r\n");
      $shown = json_encode($stdout);
      yield assert(
         assertion: $status === 0 && $stdout === str_repeat('{"jsonrpc":"2.0","id":1,"result":{}}' . "\n", 2),
         description: "a CRLF line of exactly the bound is served: {$shown}"
      );
   }
);
