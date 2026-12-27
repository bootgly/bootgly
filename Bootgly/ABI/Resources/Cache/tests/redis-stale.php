<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

/*
 * Drives the native RESP Redis cache driver across an idle server disconnect
 * (plain TCP, persistent TCP, and TLS) against a forked scripted Redis stub.
 * Nothing here is a test; assertions live in `5.18-redis-stale-socket-reconnect.Test.php`.
 */

namespace Bootgly\ABI\Resources\Cache;


require __DIR__ . '/../../../../../autoboot.php';

use const FILE_APPEND;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use function array_filter;
use function array_values;
use function count;
use function explode;
use function extension_loaded;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function fread;
use function function_exists;
use function fwrite;
use function is_file;
use function json_encode;
use function microtime;
use function pcntl_fork;
use function pcntl_waitpid;
use function str_starts_with;
use function stream_context_create;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function strtoupper;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function touch;
use function unlink;
use function usleep;
use ReflectionMethod;
use Throwable;

use Bootgly\ABI\Resources\Cache\Config;
use Bootgly\ABI\Resources\Cache\Drivers\Redis;


$emit = static function (array $payload): never {
   echo json_encode($payload), "\n";
   exit(0);
};

if (extension_loaded('redis') === true) {
   $emit(['skip' => 'ext-redis is loaded, the native RESP path is unreachable']);
}
if (function_exists('pcntl_fork') === false) {
   $emit(['skip' => 'pcntl_fork() is unavailable']);
}

$certificate = (string) ($_SERVER['argv'][2] ?? '');
$key = (string) ($_SERVER['argv'][3] ?? '');

/**
 * Fork a scripted Redis stub that serves an integer counter (`EVAL`/`INCRBY`)
 * and either closes connection #1 after 2 commands (`dropMode: 'server'`) or
 * tests two persistent drivers sharing the same underlying PHP stream where
 * the peer driver closes it (`dropMode: 'shared_persistent'`).
 */
$serve = static function (bool $secure, bool $persistent, string $dropMode = 'server') use ($certificate, $key): array {
   $Context = $secure
      ? stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]])
      : stream_context_create();
   $scheme = $secure ? 'tls' : 'tcp';
   $Listener = @stream_socket_server(
      "{$scheme}://127.0.0.1:0",
      $errno,
      $error,
      STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
      $Context
   );
   if ($Listener === false) {
      return ['error' => "bind failed: {$error}"];
   }

   $address = (string) stream_socket_get_name($Listener, false);
   $port = (int) substr($address, (int) strrpos($address, ':') + 1);
   $transcript = (string) tempnam(sys_get_temp_dir(), 'bootgly-redis-stale-');
   $stop = "{$transcript}.stop";
   $dropped = "{$transcript}.dropped";

   $PID = pcntl_fork();
   if ($PID === 0) {
      $connections = 0;
      $counter = 0;
      $deadline = microtime(true) + 8.0;

      while (microtime(true) < $deadline && is_file($stop) === false) {
         $Peer = @stream_socket_accept($Listener, 0.25);
         if ($Peer === false) {
            continue;
         }
         $connections++;
         $servedOnPeer = 0;
         stream_set_timeout($Peer, 1);

         while (microtime(true) < $deadline) {
            $bytes = @fread($Peer, 16384);
            if ($bytes === false || $bytes === '') {
               break;
            }

            $offset = 0;
            $size = strlen($bytes);
            $shouldClose = false;

            while ($offset < $size && $bytes[$offset] === '*') {
               $CRLF = strpos($bytes, "\r\n", $offset);
               if ($CRLF === false) {
                  break;
               }
               $count = (int) substr($bytes, $offset + 1, $CRLF - $offset - 1);
               $offset = $CRLF + 2;
               $arguments = [];

               for ($i = 0; $i < $count; $i++) {
                  $CRLF = strpos($bytes, "\r\n", $offset);
                  if ($CRLF === false) {
                     break 2;
                  }
                  $length = (int) substr($bytes, $offset + 1, $CRLF - $offset - 1);
                  $arguments[] = substr($bytes, $CRLF + 2, $length);
                  $offset = $CRLF + 2 + $length + 2;
               }

               $command = strtoupper((string) ($arguments[0] ?? ''));
               @file_put_contents($transcript, "{$connections}|{$command}\n", FILE_APPEND);

               if ($command === 'ECHO') {
                  $token = (string) ($arguments[1] ?? '');
                  @fwrite($Peer, '$' . strlen($token) . "\r\n{$token}\r\n");
               }
               elseif ($command === 'EVAL' || $command === 'INCRBY') {
                  $counter++;
                  $servedOnPeer++;
                  @fwrite($Peer, ":{$counter}\r\n");
                  if ($dropMode === 'server' && $connections === 1 && $servedOnPeer === 2) {
                     $shouldClose = true;
                     break;
                  }
               }
               else {
                  @fwrite($Peer, "+OK\r\n");
               }
            }

            if ($shouldClose) {
               break;
            }
         }

         @fclose($Peer);
         if ($connections === 1) {
            @touch($dropped);
         }
      }

      @fclose($Listener);
      exit(0);
   }

   @fclose($Listener);

   $values = [];
   $errors = [];

   try {
      $config = [
         'driver' => 'redis',
         'host' => '127.0.0.1',
         'port' => $port,
         'secure' => $secure,
         'persistent' => $persistent,
         'timeout' => 2.0,
         'prefix' => ($secure ? 'tls' : ($dropMode === 'shared_persistent' ? 'shared' : ($persistent ? 'persist' : 'tcp'))),
      ];
      $Driver = new Redis(new Config($config));
      $PeerDriver = $dropMode === 'shared_persistent' ? new Redis(new Config($config)) : null;

      for ($i = 1; $i <= 4; $i++) {
         if ($i === 3) {
            if ($dropMode === 'shared_persistent' && $PeerDriver !== null) {
               // ! Peer opens the same persistent stream and drops it client-side,
               //   leaving $Driver->connected === true while is_resource($Driver->Socket) === false
               $PeerDriver->check('probe');
               (new ReflectionMethod($PeerDriver, 'drop'))->invoke($PeerDriver);
            }
            else {
               $wait = microtime(true) + 2.0;
               while (is_file($dropped) === false && microtime(true) < $wait) {
                  usleep(5_000);
               }
               // ! Give the kernel loopback a moment to deliver FIN/close_notify
               usleep(20_000);
            }
         }
         try {
            $values[] = $Driver->increment('counter', 1, 60);
         }
         catch (Throwable $Throwable) {
            $errors[] = $Throwable->getMessage();
         }
      }
   }
   finally {
      @touch($stop);
      pcntl_waitpid($PID, $status);
      $lines = array_values(array_filter(
         explode("\n", (string) @file_get_contents($transcript))
      ));
      @unlink($transcript);
      @unlink($stop);
      @unlink($dropped);
   }

   $conns = [];
   foreach ($lines as $line) {
      if (str_starts_with($line, '1|') || str_starts_with($line, '2|') || str_starts_with($line, '3|')) {
         $conns[(int) $line[0]] = true;
      }
   }

   return [
      'values' => $values,
      'errors' => $errors,
      'connections' => count($conns),
      'transcript' => $lines,
   ];
};

$results = [
   'tcp' => $serve(false, false),
   'persistent' => $serve(false, true),
   'shared_persistent' => $serve(false, true, 'shared_persistent'),
];
if (extension_loaded('openssl') && is_file($certificate) && is_file($key)) {
   $results['tls'] = $serve(true, false);
}

$emit($results);
