<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


/**
 * An upgrade predicate registered with `on(Events::HandshakeRequested)` holds
 * whatever the order of `on()` and `configure()`: a server's `configure()`
 * no longer clears it, so an Origin allowlist registered first still refuses
 * a disallowed Origin with `403` instead of upgrading it.
 *
 * A child PHP builds each server: constructing `WS_Server_CLI` replaces the
 * process's event loop and registers its shutdown, which this runner must
 * not inherit.
 */
return new Test(
   description: 'An upgrade predicate set before configure() still refuses a disallowed Origin',
   skip: function_exists('proc_open') === false,
   test: function () {
      $Script = <<<'PHP'
require getenv('WSP_AUTOBOOT');

use Bootgly\API\Endpoints\Server\Modes;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Configs;
use Bootgly\WPI\Nodes\WS_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\WS_Server_CLI\Events;
use Bootgly\WPI\Nodes\WS_Server_CLI\Handshake;

$Allowlist = static fn ($Request): bool => $Request->Header->get('Origin') === 'https://app.example';

// ! One disallowed-Origin upgrade, decoded over a socket pair
$upgrade = static function (): array {
   $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
   $Connection = new Connection($Pair[0], '127.0.0.1', 40001);
   $head = "GET /ws HTTP/1.1\r\nHost: localhost\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
      . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n"
      . "Origin: https://evil.example\r\n\r\n";
   $State = (new Decoder_)->decode($Connection, $head, strlen($head));
   stream_set_blocking($Pair[1], false);
   $wire = (string) fread($Pair[1], 4096);

   return ['state' => $State->name, 'line' => (string) strtok($wire, "\r\n")];
};

$Results = [];

// @ on() before configure()
$WS = new WS_Server_CLI(Modes::Foreground);
$WS->on(Events::HandshakeRequested, $Allowlist);
$WS->configure(new Configs(host: '127.0.0.1', port: (int) getenv('WSP_PORT_A'), workers: 1));
$Results['on, configure'] = ['predicate' => Handshake::$predicate !== null] + $upgrade();

// @ configure() before on(), on a second server of the same process
$WS = new WS_Server_CLI(Modes::Foreground);
$WS->configure(new Configs(host: '127.0.0.1', port: (int) getenv('WSP_PORT_B'), workers: 1));
$WS->on(Events::HandshakeRequested, $Allowlist);
$Results['configure, on'] = ['predicate' => Handshake::$predicate !== null] + $upgrade();

// @ A new server starts with no predicate of its own
$WS = new WS_Server_CLI(Modes::Foreground);
$Results['new server'] = ['predicate' => Handshake::$predicate !== null];

echo json_encode($Results);
PHP;

      $Storage = Temporaries::reserve('handshake-predicate-order');
      $Environment = (array) getenv();
      $Environment['WSP_AUTOBOOT'] = BOOTGLY_ROOT_DIR . 'autoboot.php';
      // ! Two ports nothing listens on: configure() binds nothing
      $Environment['WSP_PORT_A'] = '1';
      $Environment['WSP_PORT_B'] = '2';
      $Environment['BOOTGLY_STORAGE_DIR'] = "{$Storage}/";

      $output = '';
      $Process = null;
      try {
         $Process = proc_open(
            [PHP_BINARY, '-d', 'zend.assertions=1', '-r', $Script],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', "{$Storage}/stderr.log", 'a']],
            $Pipes,
            BOOTGLY_ROOT_BASE,
            $Environment,
         );
         if (is_resource($Process)) {
            stream_set_blocking($Pipes[1], false);
            $deadline = hrtime(true) + 20_000_000_000;
            // @@ Read until EOF or the deadline
            while (feof($Pipes[1]) === false && hrtime(true) < $deadline) {
               $chunk = fread($Pipes[1], 8192);
               if ($chunk === false || $chunk === '') {
                  usleep(10_000);
                  continue;
               }
               $output .= $chunk;
            }
            fclose($Pipes[1]);
         }
      }
      finally {
         if (is_resource($Process)) {
            proc_terminate($Process, SIGKILL);
            proc_close($Process);
         }

         // ! Remove only inside the reserved storage, which sits under its root
         $real = realpath($Storage);
         $root = realpath(dirname($Storage));
         if ($real !== false && $root !== false && str_starts_with($real, "{$root}/")) {
            $Entries = new RecursiveIteratorIterator(
               new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
               RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($Entries as $Entry) {
               $path = $Entry->getPathname();
               if (str_starts_with($path, "{$real}/") === false) {
                  continue;
               }
               if ($Entry->isDir() && $Entry->isLink() === false) {
                  @rmdir($path);
               }
               else {
                  @unlink($path);
               }
            }
            @rmdir($real);
         }
      }

      $Results = json_decode($output, true);
      $Refused = ['predicate' => true, 'state' => 'Rejected', 'line' => 'HTTP/1.1 403 Forbidden'];

      yield assert(
         assertion: is_array($Results) && ($Results['on, configure'] ?? null) === $Refused,
         description: 'on() then configure(): the predicate holds and refuses the Origin with 403: ' . json_encode($Results['on, configure'] ?? $output)
      );
      yield assert(
         assertion: is_array($Results) && ($Results['configure, on'] ?? null) === $Refused,
         description: 'configure() then on(): the predicate refuses the Origin with 403: ' . json_encode($Results['configure, on'] ?? $output)
      );
      yield assert(
         assertion: is_array($Results) && ($Results['new server'] ?? null) === ['predicate' => false],
         description: 'a new server starts with no predicate: ' . json_encode($Results['new server'] ?? $output)
      );
   }
);
