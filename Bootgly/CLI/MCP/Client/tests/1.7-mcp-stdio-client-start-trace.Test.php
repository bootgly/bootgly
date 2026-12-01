<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const PHP_BINARY;
use function array_slice;
use function assert;
use function dirname;
use function ini_get;
use function ini_set;
use function is_array;
use function json_decode;
use function json_encode;
use function print_r;
use function proc_close;
use function proc_open;
use function str_contains;
use function stream_get_contents;
use function trim;
use Closure;
use InvalidArgumentException;
use stdClass;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * What `proc_open()` throws on (from a frame that holds the child's
 * environment) or cuts short at a NUL byte is refused at construction: an
 * empty program, a NUL byte in an argument, the directory or an environment
 * name or value, an environment value that is not a string — no value named,
 * the environment masked in the trace. Past those checks, whatever the start
 * still throws fails it as `Transport`, with PHP's reason only and no
 * previous: no frame of any trace holds the environment — mapped, and
 * through the launcher (where the descriptors cannot be listed: driven in a
 * PHP process of its own, as `open_basedir` cannot be lifted). Traces at
 * their fullest — every argument, no string cap.
 */
return new Test(
   description: 'CLI\MCP\Client: a start proc_open refuses never puts the environment in a trace',
   test: function () {
      // ! Traces at their fullest — every argument, no string cap
      $ignore = ini_get('zend.exception_ignore_args');
      $length = ini_get('zend.exception_string_param_max_len');
      $ignored = ini_set('zend.exception_ignore_args', '0');
      $capped = ini_set('zend.exception_string_param_max_len', '1000000');
      try {
         yield assert(
            assertion: $ignored !== false && $capped !== false,
            description: 'This spec raises traces to every argument, uncapped'
         );

         // !
         $child = __DIR__ . '/child.php';
         $secret = 'sk-bootgly-stdio-start-5d1e';
         // ! Where a throwable (and each previous one) shows the secret: its
         //   message, or the arguments of a frame up to the last call made
         //   from this file (the runner's frames below hold the suite state)
         $Inspect = static function (Throwable $Thrown) use ($secret): array {
            $leaks = [];
            for ($Current = $Thrown; $Current !== null; $Current = $Current->getPrevious()) {
               $Trace = $Current->getTrace();
               $last = 0;
               foreach ($Trace as $index => $frame) {
                  if (($frame['file'] ?? '') === __FILE__) {
                     $last = $index;
                  }
               }
               foreach (array_slice($Trace, 0, $last + 1) as $index => $frame) {
                  if (str_contains(print_r($frame['args'] ?? [], true), $secret)) {
                     $leaks[] = "#{$index} " . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
                  }
               }
               if (str_contains($Current->getMessage(), $secret)) {
                  $leaks[] = 'message';
               }
            }

            return $leaks;
         };

         // @@ Refused at construction
         foreach ([
            'an empty program' => static fn () => new Client([''], environment: ['API_TOKEN' => $secret]),
            'a NUL byte in the program' => static fn () => new Client(["php\0x", $child], environment: ['API_TOKEN' => $secret]),
            'a NUL byte in an argument' => static fn () => new Client([PHP_BINARY, "{$child}\0x"], environment: ['API_TOKEN' => $secret]),
            'a NUL byte in the directory' => static fn () => new Client([PHP_BINARY, $child], directory: "/\0x", environment: ['API_TOKEN' => $secret]),
            'a NUL byte in an environment value' => static fn () => new Client([PHP_BINARY, $child], environment: ['API_TOKEN' => "{$secret}\0x"]),
            'a NUL byte in an environment name' => static fn () => new Client([PHP_BINARY, $child], environment: ["API_TOKEN\0X" => $secret]),
            'an environment value that is not a string' => static fn () => new Client([PHP_BINARY, $child], environment: ['API_TOKEN' => $secret, 'HANDLER' => static fn (): int => 1])
         ] as $case => $Build) {
            $Thrown = null;
            try {
               $Build();
            }
            catch (Throwable $Throwable) {
               $Thrown = $Throwable;
            }
            $leaks = $Thrown === null ? [] : $Inspect($Thrown);
            yield assert(
               assertion: $Thrown instanceof InvalidArgumentException && $leaks === [],
               description: "{$case} is refused at construction, the environment in no frame (got "
                  . ($Thrown === null ? 'no refusal' : $Thrown::class . ': ' . $Thrown->getMessage()) . ', leaks ' . json_encode($leaks) . ')'
            );
         }

         // @@ Past the checks (a closure in the class's scope sets what they
         //    refuse): the start fails as `Transport`, PHP's reason alone
         foreach ([
            'an empty program' => ['command', [''], 'non-empty program name'],
            'a NUL byte in an argument' => ['command', [PHP_BINARY, "{$child}\0x"], 'null byte'],
            'an environment value that is not a string' => ['environment', ['API_TOKEN' => $secret, 'HANDLER' => new stdClass], 'could not be converted to string']
         ] as $case => [$property, $value, $reason]) {
            $Transport = new Client([PHP_BINARY, $child, 'legacy'], environment: ['API_TOKEN' => $secret], timeout: 10);
            Closure::bind(function () use ($property, $value): void {
               $this->{$property} = $value;
            }, $Transport, Client::class)();
            $Client = new MCP_Client($Transport, 'App', '1');
            $Thrown = null;
            try {
               $Client->call('echo');
            }
            catch (Throwable $Throwable) {
               $Thrown = $Throwable;
            }
            $leaks = $Thrown === null ? [] : $Inspect($Thrown);
            yield assert(
               assertion: $Thrown instanceof Failure
                  && $Thrown->kind === Kinds::Transport
                  && str_contains($Thrown->getMessage(), 'could not start: ')
                  && str_contains($Thrown->getMessage(), $reason)
                  && $Thrown->getPrevious() === null
                  && $leaks === []
                  && $Transport->pid === 0,
               description: "past the checks, {$case} fails the start as Transport with PHP's reason only (got "
                  . ($Thrown === null ? 'no failure' : $Thrown::class . ': ' . $Thrown->getMessage()) . ', leaks ' . json_encode($leaks) . ')'
            );
         }

         // @ Through the launcher: an `open_basedir` that hides `/proc` and
         //   `/dev` leaves the descriptors unlisted — the classes loaded alone,
         //   warnings turned into exceptions as Bootgly's error collector does
         $launched = <<<'PHP'
            [, $root, $child] = $_SERVER['argv'];
            spl_autoload_register(static function (string $class) use ($root): void {
               $file = $root . '/' . str_replace('\\', '/', $class) . '.php';
               if (is_file($file)) {
                  require $file;
               }
            });
            set_error_handler(static function (int $level, string $message, string $file, int $line): bool {
               if ((error_reporting() & $level) === 0) {
                  return false;
               }

               throw new ErrorException($message, 0, $level, $file, $line);
            });
            $secret = 'sk-bootgly-stdio-launcher-7c2a';
            $payload = [];
            foreach (['command' => [PHP_BINARY, "{$child}\0x"], 'environment' => ['API_TOKEN' => $secret, 'HANDLER' => new stdClass]] as $property => $value) {
               $Transport = new Bootgly\CLI\MCP\Client([PHP_BINARY, $child, 'legacy'], environment: ['API_TOKEN' => $secret], timeout: 10);
               Closure::bind(function () use ($property, $value): void {
                  $this->{$property} = $value;
               }, $Transport, Bootgly\CLI\MCP\Client::class)();
               $Thrown = null;
               $leaks = [];
               try {
                  (new Bootgly\API\RPC\MCP_Client($Transport, 'App', '1'))->call('echo');
               }
               catch (Throwable $Throwable) {
                  $Thrown = $Throwable;
                  for ($Current = $Thrown; $Current !== null; $Current = $Current->getPrevious()) {
                     foreach ($Current->getTrace() as $index => $frame) {
                        if (str_contains(print_r($frame['args'] ?? [], true), $secret)) {
                           $leaks[] = "#{$index} {$frame['function']}";
                        }
                     }
                     if (str_contains($Current->getMessage(), $secret)) {
                        $leaks[] = 'message';
                     }
                  }
               }
               $payload[$property] = [
                  'thrown' => $Thrown === null ? null : $Thrown::class . ': ' . $Thrown->getMessage(),
                  'kind' => $Thrown instanceof Bootgly\API\RPC\MCP_Client\Failure ? $Thrown->kind->name : null,
                  'previous' => $Thrown?->getPrevious() !== null,
                  'leaks' => $leaks,
                  'pid' => $Transport->pid
               ];
            }
            echo json_encode($payload), "\n";
            PHP;
         $root = dirname(__DIR__, 5);
         $Pipes = [];
         $process = proc_open(
            [
               PHP_BINARY,
               '-d', 'zend.exception_ignore_args=0',
               '-d', 'zend.exception_string_param_max_len=1000000',
               '-d', "open_basedir={$root}",
               '-r', $launched,
               $root, $child
            ],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $Pipes
         );
         $output = '';
         $errors = '';
         if ($process !== false) {
            $output = (string) stream_get_contents($Pipes[1]);
            $errors = (string) stream_get_contents($Pipes[2]);
            proc_close($process);
         }
         $Launched = json_decode(trim($output), associative: true);
         foreach ([
            'command' => ['a NUL byte in an argument', 'null byte'],
            'environment' => ['an environment value that is not a string', 'could not be converted to string']
         ] as $property => [$case, $reason]) {
            $Case = is_array($Launched) ? ($Launched[$property] ?? null) : null;
            $thrown = is_array($Case) ? (string) ($Case['thrown'] ?? '') : '';
            yield assert(
               assertion: str_contains($thrown, Failure::class . ': MCP stdio client: the server process could not start: ')
                  && str_contains($thrown, $reason)
                  && ($Case['kind'] ?? null) === 'Transport'
                  && ($Case['previous'] ?? true) === false
                  && ($Case['leaks'] ?? null) === []
                  && ($Case['pid'] ?? null) === 0,
               description: "through the launcher, {$case} fails the start as Transport with PHP's reason only (got "
                  . json_encode(is_array($Launched) ? $Case : [$output, $errors]) . ')'
            );
         }
      }
      finally {
         ini_set('zend.exception_ignore_args', (string) $ignore);
         ini_set('zend.exception_string_param_max_len', (string) $length);
      }
   }
);
