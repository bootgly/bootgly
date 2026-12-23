<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use function Bootgly\ABI\remove_recursively;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


// ! A child PHP with OPcache's tracing JIT on
$PHP = [
   PHP_BINARY,
   '-d', 'opcache.enable_cli=1',
   '-d', 'opcache.jit=tracing',
   '-d', 'opcache.jit_buffer_size=64M',
   '-d', 'opcache.file_update_protection=0',
   '-d', 'zend.assertions=-1',
   '-r',
];
$jit = false;
if (function_exists('proc_open')) {
   $Probe = proc_open(
      [...$PHP, 'echo json_encode(function_exists("opcache_get_status") && (opcache_get_status(false)["jit"]["on"] ?? false));'],
      [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
      $Pipes
   );
   if (is_resource($Probe)) {
      $jit = stream_get_contents($Pipes[1]) === 'true';
      fclose($Pipes[1]);
      proc_close($Probe);
   }
}


/**
 * The two answers in which the encoder itself reads a hooked property of the
 * request, under OPcache's tracing JIT: a page of an application with two
 * languages (`Request->languages`, negotiated on every request) and the
 * metrics page (`Request->token`). One worker gives 300 of each on one
 * connection and is never replaced.
 *
 * Passed straight to a call, the read killed the worker on PHP 8.5 after
 * about sixty pages or four scrapes (php/php-src#26048), and each worker that
 * replaced it too: they share the compiled code. The encoder reads each hook
 * into a local first.
 *
 * Every page tells the JIT, the locale and the worker that made it, so the
 * case cannot pass without the JIT; it is skipped where OPcache cannot turn
 * it on.
 */
return new Test(
   description: 'One worker gives 300 negotiated pages and 300 metrics pages under the tracing JIT without a crash',
   skip: $jit === false
      || function_exists('posix_kill') === false
      || function_exists('posix_setsid') === false,
   test: new Assertions(Case: function () use ($PHP): Generator {
      $script = <<<'PHP'
      posix_setsid();
      require "{$argv[1]}/autoboot.php";

      use Bootgly\ABI\Data\Language;
      use Bootgly\API\Endpoints\Server\Modes;
      use Bootgly\WPI\Nodes\HTTP_Server_CLI;
      use Bootgly\WPI\Nodes\HTTP_Server_CLI\Configs;
      use Bootgly\WPI\Nodes\HTTP_Server_CLI\Events;

      Language::load("{$argv[1]}/Bootgly/WPI/Nodes/HTTP_Server_CLI/tests/E2E/Response/catalogs");
      $Server = new HTTP_Server_CLI(Modes::Foreground);
      $Server->configure(new Configs(host: '127.0.0.1', port: (int) $argv[2], workers: 1, metrics: '/metrics'));
      $Server->on(Events::RequestReceived, static fn ($Request, $Response) => $Response(
         body: json_encode(['jit' => opcache_get_status(false)['jit']['on'], 'locale' => Language::$locale, 'worker' => getmypid()])
      ));
      $Server->start();
      PHP;
      /**
       * Ask for one path 300 times on one connection.
       *
       * @return array{answers: int, bodies: array<string,true>}
       */
      $Ask = static function (int $port, string $path): array {
         $answers = 0;
         $Bodies = [];
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 5.0);
         if ($Client === false) {
            return ['answers' => 0, 'bodies' => []];
         }
         stream_set_timeout($Client, 30);
         while ($answers < 300) {
            @fwrite($Client, "GET {$path} HTTP/1.1\r\nHost: localhost\r\nAccept-Language: pt-BR, en;q=0.5\r\n\r\n");
            $head = '';
            while (str_ends_with($head, "\r\n\r\n") === false && ($line = @fgets($Client)) !== false) {
               $head .= $line;
            }
            // ? The connection was cut, or the answer is not the page
            if (str_starts_with($head, 'HTTP/1.1 200') === false || preg_match('/^content-length: (\d+)/im', $head, $Length) !== 1) {
               break;
            }
            $Bodies[(string) stream_get_contents($Client, (int) $Length[1])] = true;
            $answers++;
         }
         fclose($Client);

         return ['answers' => $answers, 'bodies' => $Bodies];
      };

      $Observed = [];
      foreach (['/', '/metrics'] as $path) {
         // @ Reserve a free loopback port
         $Reservation = stream_socket_server('tcp://127.0.0.1:0');
         $name = is_resource($Reservation) ? (string) stream_socket_get_name($Reservation, false) : '';
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         if (is_resource($Reservation)) {
            fclose($Reservation);
         }
         $storage = Temporaries::reserve('encoder-hooks-jit');
         $log = "{$storage}/server.log";
         $Process = proc_open(
            [...$PHP, $script, BOOTGLY_ROOT_BASE, (string) $port],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            ['BOOTGLY_STORAGE_DIR' => "{$storage}/"] + getenv()
         );
         $master = is_resource($Process) ? (int) proc_get_status($Process)['pid'] : 0;
         try {
            // @ Wait until the server accepts
            $deadline = hrtime(true) + 30_000_000_000;
            while (($Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 1.0)) === false && hrtime(true) < $deadline) {
               usleep(10_000);
            }
            if ($Client !== false) {
               fclose($Client);
            }

            ['answers' => $answers, 'bodies' => $Bodies] = $Ask($port, $path);
            $Pages = array_map(static fn (string $body): mixed => json_decode($body, true), array_keys($Bodies));
            $Observed[$path] = [
               'answers' => $answers,
               // # The pages say one thing only when one worker made them all
               'page' => $path === '/' && count($Pages) === 1 ? ['jit' => $Pages[0]['jit'] ?? null, 'locale' => $Pages[0]['locale'] ?? null] : count($Pages) > 0,
               'crashes' => substr_count((string) file_get_contents($log), 'crashed'),
            ];
         }
         finally {
            // ! The whole session group; never PID 0/-1 (this runner's group)
            if ($master > 0) {
               posix_kill(-$master, SIGKILL);
            }
            if (is_resource($Process)) {
               proc_close($Process);
            }
            remove_recursively($storage);
         }
      }

      yield new Assertion(description: 'Every request is answered by the worker that answered the first')
         ->expect($Observed, Op::Identical, [
            '/' => ['answers' => 300, 'page' => ['jit' => true, 'locale' => 'pt-BR'], 'crashes' => 0],
            '/metrics' => ['answers' => 300, 'page' => true, 'crashes' => 0],
         ])
         ->assert();
   })
);
