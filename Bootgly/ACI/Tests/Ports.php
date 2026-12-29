<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Tests;


use const AF_INET;
use const AF_INET6;
use const SOCK_DGRAM;
use const SOL_UDP;
use function fclose;
use function file_get_contents;
use function fread;
use function hrtime;
use function in_array;
use function max;
use function preg_match;
use function random_int;
use function socket_bind;
use function socket_close;
use function socket_create;
use function stream_select;
use function stream_set_blocking;
use function stream_socket_client;
use function stream_socket_server;
use function trim;
use function usleep;
use InvalidArgumentException;
use RuntimeException;


/**
 * Network ports for the servers that tests launch.
 *
 * A test that needs a port for another process has to name it before that
 * process binds it. Binding port 0, reading the number and closing it gives a
 * port of the ephemeral range: until the server binds it, the kernel may give
 * it to any other bind of port 0 and to any outgoing connection, and the server
 * finds it in use. reserve() takes the port from outside that range, where only
 * who asks for that very number gets it. On a machine whose ephemeral range
 * leaves no room for that (from 1024 to 65535), it chooses inside it: a port is
 * then only less likely to be taken.
 */
class Ports
{
   // * Config
   /**
    * The first and the last port to choose from: outside the ephemeral range of
    * the kernel by default, when that leaves enough of them.
    *
    * @var null|array{int,int}
    */
   public static null|array $range = null;

   // * Metadata
   /**
    * The ports this process already gave: none is given twice.
    *
    * @var array<int>
    */
   private static array $reserved = [];


   /**
    * Choose a port that is free on every local address, for a server to bind.
    *
    * @param string $transport `tcp` or `udp`.
    *
    * @return int The port. Nothing holds it: another process that asks for this
    *         very number can still take it.
    *
    * @throws InvalidArgumentException When the transport is neither.
    * @throws RuntimeException When no free port was found.
    */
   public static function reserve (string $transport = 'tcp'): int
   {
      // ?
      if (in_array($transport, ['tcp', 'udp'], true) === false) {
         throw new InvalidArgumentException("A port is of `tcp` or `udp`, not of `{$transport}`.");
      }

      // !
      // ! The ephemeral range, where Linux says it; its default elsewhere
      $setting = (string) @file_get_contents('/proc/sys/net/ipv4/ip_local_port_range');
      [$low, $high] = preg_match('/^(\d+)\s+(\d+)/', $setting, $matches) === 1
         ? [(int) $matches[1], (int) $matches[2]]
         : [32_768, 60_999];
      [$first, $last] = self::$range ?? self::delimit($low, $high);

      // @@
      for ($attempt = 0; $attempt < 1_000; $attempt++) {
         $port = random_int($first, $last);
         if (in_array($port, self::$reserved, true) === false && self::probe($transport, $port)) {
            self::$reserved[] = $port;

            // :
            return $port;
         }
      }

      throw new RuntimeException("No free {$transport} port was found from {$first} to {$last}.");
   }

   /**
    * Wait until the server launched on a TCP port of 127.0.0.1 serves it.
    *
    * An accepted connection does not say so: a server that starts opens the port
    * once only to see whether it is taken, and whoever connects at that instant
    * is closed with no answer. A connection that stays open is the server's.
    *
    * @param int $port The port.
    * @param float $seconds How long to wait for it.
    *
    * @return bool Whether it serves the port.
    */
   public static function await (int $port, float $seconds = 10.0): bool
   {
      $deadline = hrtime(true) + (int) ($seconds * 1e9);

      // @@
      do {
         $Client = @stream_socket_client("tcp://127.0.0.1:{$port}", $code, $message, 0.5);
         if ($Client !== false) {
            // ? Readable with nothing to read: closed from the other side
            $Read = [$Client];
            $Write = $Except = null;
            stream_set_blocking($Client, false);
            $open = stream_select($Read, $Write, $Except, 0, 100_000) === 0
               || (string) @fread($Client, 1) !== '';
            fclose($Client);
            if ($open) {
               return true;
            }
         }
         usleep(10_000);
      } while (hrtime(true) < $deadline);

      // :
      return false;
   }

   /**
    * Delimit the ports next to an ephemeral range: below it, above it when there
    * is no room below, or a part of it when there is none on either side.
    *
    * @return array{int,int}
    */
   private static function delimit (int $low, int $high): array
   {
      // :
      return match (true) {
         $low >= 2_048 => [max(1_024, $low - 12_768), $low - 1],
         $high <= 64_511 => [$high + 1, 65_535],
         default => [20_000, 32_000]
      };
   }

   /**
    * Probe whether a port is free on every local address of both families.
    */
   private static function probe (string $transport, int $port): bool
   {
      // ! Without IPv6 no port at all can be bound there
      return self::bind($transport, '0.0.0.0', $port)
         && (self::bind($transport, '[::]', $port) || self::bind($transport, '[::]', 0) === false);
   }

   /**
    * Bind one address and release it: whether nothing else had it.
    */
   private static function bind (string $transport, string $address, int $port): bool
   {
      // ? TCP: a port that something listens on is refused
      if ($transport === 'tcp') {
         $Socket = @stream_socket_server("tcp://{$address}:{$port}");
         if ($Socket === false) {
            return false;
         }
         fclose($Socket);

         return true;
      }

      // ! UDP: a stream bind carries SO_REUSEADDR and shares a port that is
      //   taken; the one of ext-sockets, which the UDP server needs too, does not
      $Socket = @socket_create($address === '[::]' ? AF_INET6 : AF_INET, SOCK_DGRAM, SOL_UDP);
      if ($Socket === false) {
         return false;
      }
      $bound = @socket_bind($Socket, trim($address, '[]'), $port);
      socket_close($Socket);

      return $bound;
   }
}
