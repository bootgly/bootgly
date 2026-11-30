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
use function bin2hex;
use function explode;
use function fclose;
use function fgets;
use function file_get_contents;
use function file_put_contents;
use function fwrite;
use function is_array;
use function is_file;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function proc_close;
use function proc_open;
use function proc_terminate;
use function random_bytes;
use function str_starts_with;
use function stream_get_contents;
use function stream_select;
use function stream_set_blocking;
use function stream_set_timeout;
use function stream_socket_client;
use function stripos;
use function strlen;
use function strtolower;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use RuntimeException;

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP\Client;


/**
 * Shared controller of the fake MCP server of the HTTP client suite.
 *
 * Required (not autoloaded) by each test file so the class is declared once
 * across the whole suite run. `start()` runs `server.php` as a child (port
 * `0`, the port read back) with a script of answers; `stop()` ends it,
 * returns the requests it captured and removes its files.
 */
final class Fake
{
   // * Config
   public int $port = 0;
   /** A path of its own: a port the kernel hands out again never meets an era cached for an earlier fake. */
   public string $path = '';
   /** The endpoint: `http://127.0.0.1:{port}{path}`. */
   public string $URL = '';

   // * Data
   /** @var null|resource */
   private $process = null;
   /** @var array<int,resource> */
   private array $pipes = [];
   private string $script = '';
   private string $capture = '';


   /**
    * @param array<int,array<string,mixed>> $answers The scripted answers, in order (the last repeats).
    */
   public static function start (array $answers): self
   {
      // !
      $Fake = new self;
      $Fake->script = (string) tempnam(sys_get_temp_dir(), 'bootgly-mcp-script-');
      $Fake->capture = (string) tempnam(sys_get_temp_dir(), 'bootgly-mcp-capture-');
      file_put_contents($Fake->script, json_encode($answers));
      file_put_contents($Fake->capture, '');

      // @
      $process = proc_open(
         [PHP_BINARY, __DIR__ . '/server.php', $Fake->script, $Fake->capture],
         [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
         $pipes
      );
      if (is_resource($process) === false) {
         throw new RuntimeException('Fake MCP server: cannot start.');
      }
      $Fake->process = $process;
      $Fake->pipes = $pipes;

      // ! The port
      $Readable = [$pipes[1]];
      $Writable = null;
      $Except = null;
      if (stream_select($Readable, $Writable, $Except, 5) !== 1) {
         $Fake->stop();

         throw new RuntimeException('Fake MCP server: no port.');
      }
      $Fake->port = (int) trim((string) fgets($pipes[1]));
      $Fake->path = '/mcp/' . bin2hex(random_bytes(6));
      $Fake->URL = "http://127.0.0.1:{$Fake->port}{$Fake->path}";
      stream_set_blocking($pipes[1], false);

      // :
      return $Fake;
   }

   /**
    * A scripted JSON-RPC result answer (`{id}`: the request's id).
    *
    * @param array<string,string> $headers
    *
    * @return array<string,mixed>
    */
   public static function answer (string $result, int $status = 200, array $headers = [], float $hold = 0): array
   {
      return [
         'status' => $status,
         'headers' => ['Content-Type' => 'application/json'] + $headers,
         'body' => "{\"jsonrpc\":\"2.0\",\"id\":{id},\"result\":{$result}}",
         'hold' => $hold
      ];
   }

   /**
    * A scripted JSON-RPC error answer.
    *
    * @param array<string,string> $headers
    *
    * @return array<string,mixed>
    */
   public static function refuse (int $status, int $code, string $message = 'Refused', null|string $data = null, array $headers = []): array
   {
      $data = $data === null ? '' : ",\"data\":{$data}";

      return [
         'status' => $status,
         'headers' => ['Content-Type' => 'application/json'] + $headers,
         'body' => "{\"jsonrpc\":\"2.0\",\"id\":{id},\"error\":{\"code\":{$code},\"message\":\"{$message}\"{$data}}}"
      ];
   }

   /**
    * The JSON-RPC method of each captured request (`DELETE` for a delete).
    *
    * @param array<int,array{method:string,target:string,headers:array<string,string>,body:string}> $Requests
    *
    * @return array<int,null|string>
    */
   public static function trace (array $Requests): array
   {
      $methods = [];
      foreach ($Requests as $Request) {
         $message = json_decode($Request['body'], associative: true);
         $methods[] = $Request['method'] === 'POST'
            ? (is_array($message) && is_string($message['method'] ?? null) ? $message['method'] : null)
            : $Request['method'];
      }

      return $methods;
   }

   /**
    * Install the suite's routes on the server's worker: one request carrying
    * `X-Bootgly-Test` — the requests without it (the client's) reuse the
    * handler of the last one that carried it.
    */
   public static function prime (string $hostPort, int $test): void
   {
      Client::exchange($hostPort, $test, 'GET');
   }

   /**
    * Open a `GET` to the suite's server (the answer is read by `receive()`).
    *
    * @return resource
    */
   public static function send (string $hostPort, string $path)
   {
      // !
      $Socket = stream_socket_client("tcp://{$hostPort}", $code, $message, 5);
      if ($Socket === false) {
         throw new RuntimeException("Fake MCP server: cannot reach {$hostPort} ({$message}).");
      }

      // @
      fwrite($Socket, "GET {$path} HTTP/1.1\r\nHost: {$hostPort}\r\nConnection: close\r\n\r\n");

      // :
      return $Socket;
   }

   /**
    * Read a whole answer opened by `send()`: its status and its JSON body.
    *
    * @param resource $Socket
    *
    * @return array{code:int,json:mixed}
    */
   public static function receive ($Socket, float $timeout = 15.0): array
   {
      // !
      stream_set_timeout($Socket, (int) $timeout);
      $wire = (string) stream_get_contents($Socket);
      fclose($Socket);
      [$head, $body] = explode("\r\n\r\n", $wire, 2) + ['', ''];
      if (stripos($head, 'transfer-encoding: chunked') !== false) {
         $body = Client::decode($body);
      }

      // :
      return ['code' => (int) substr($head, 9, 3), 'json' => json_decode($body, associative: true)];
   }

   /**
    * Stop the server; the requests it captured (method, target, headers by
    * lowercase name, body), in order.
    *
    * @return array<int,array{method:string,target:string,headers:array<string,string>,body:string}>
    */
   public function stop (): array
   {
      // @
      if ($this->process !== null) {
         foreach ($this->pipes as $Pipe) {
            @fclose($Pipe);
         }
         @proc_terminate($this->process, 9);
         @proc_close($this->process);
         $this->process = null;
      }

      // !
      $Requests = [];
      $lines = is_file($this->capture) ? explode("\n", (string) file_get_contents($this->capture)) : [];
      foreach ($lines as $line) {
         $request = json_decode($line, associative: true);
         if (is_array($request) === false) {
            continue;
         }
         $headers = [];
         foreach ($request['headers'] as [$name, $value]) {
            $headers[strtolower($name)] = $value;
         }
         $target = (string) $request['target'];
         // ! The path of its own reads as `/mcp`
         if ($this->path !== '' && str_starts_with($target, $this->path)) {
            $target = '/mcp' . substr($target, strlen($this->path));
         }
         $Requests[] = ['method' => $request['method'], 'target' => $target, 'headers' => $headers, 'body' => $request['body']];
      }
      foreach ([$this->script, $this->capture] as $file) {
         if ($file !== '' && is_file($file)) {
            @unlink($file);
         }
      }

      // :
      return $Requests;
   }
}
