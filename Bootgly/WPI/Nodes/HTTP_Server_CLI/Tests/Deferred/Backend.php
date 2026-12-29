<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Deferred;


use const PHP_FLOAT_MAX;
use const SIGCONT;
use const SIGKILL;
use const SIGSTOP;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const STREAM_SOCK_STREAM;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function hrtime;
use function min;
use function pack;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_getpid;
use function posix_getppid;
use function posix_kill;
use function str_contains;
use function str_starts_with;
use function stream_context_create;
use function stream_select;
use function stream_set_blocking;
use function stream_set_chunk_size;
use function stream_socket_accept;
use function stream_socket_get_name;
use function stream_socket_pair;
use function stream_socket_server;
use function strlen;
use function strpos;
use function strrpos;
use function substr;
use function unpack;
use RuntimeException;


/**
 * A database peer in a process of its own, for the specs whose wait holds the
 * whole test process: PostgreSQL (trust authentication, simple queries with no
 * rows) or Redis (`PONG` to `PING`, `OK` to anything else), one answer per
 * request, `$delay` seconds after it arrived whole — or, for one that names
 * `HOLD`, at the next `release()`: how long it waits is the spec's to say, not
 * the machine's.
 */
final class Backend
{
   // * Config
   public private(set) string $kind;
   public private(set) float $delay;

   // * Metadata
   public private(set) int $port;
   private int $PID;
   /** The process that asked for this peer. */
   private int $parent;
   /** @var resource The end of the control channel `release()` writes to. */
   private mixed $control;


   /**
    * @param string $kind `pgsql` or `redis`.
    */
   public function __construct (string $kind, float $delay)
   {
      // * Config
      $this->kind = $kind;
      $this->delay = $delay;

      // @
      // ! The backlog of the peer, not PHP's 32: past it a connection waits a
      //   second for its retransmission
      $server = stream_socket_server(
         'tcp://127.0.0.1:0',
         $code,
         $message,
         STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
         stream_context_create(['socket' => ['backlog' => 512]])
      );

      if ($server === false) {
         throw new RuntimeException("Unable to open the database peer: {$message}");
      }

      stream_set_blocking($server, false);
      $name = (string) stream_socket_get_name($server, false);
      $this->parent = posix_getpid();
      // ! Never a signal: the runner may fork this process inside a handler, and
      //   PHP runs no other until that one returns
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

      if ($Pair === false) {
         throw new RuntimeException('Unable to open the control channel of the database peer.');
      }

      [$this->control, $control] = $Pair;
      $PID = pcntl_fork();

      if ($PID === -1) {
         throw new RuntimeException('Unable to fork the database peer.');
      }

      if ($PID === 0) {
         try {
            $this->serving($server, $control);
         }
         finally {
            // ! Never the shutdown functions of the test process in its child
            posix_kill(posix_getpid(), SIGKILL);
         }
      }

      fclose($server);
      fclose($control);

      // * Metadata
      $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
      $this->PID = $PID;
   }

   /**
    * Stop reading: what is written meanwhile stays in the socket buffers, and
    * past them on the writer's side.
    */
   public function pause (): void
   {
      posix_kill($this->PID, SIGSTOP);
   }

   /**
    * Read and answer again.
    */
   public function resume (): void
   {
      posix_kill($this->PID, SIGCONT);
   }

   /**
    * Answer the requests that name `HOLD` and arrived by now. None that comes
    * after this call is answered by it.
    */
   public function release (): void
   {
      fwrite($this->control, '.');
      // ! Until the peer did it, or is gone
      fread($this->control, 1);
   }

   /**
    * End the peer process.
    */
   public function stop (): void
   {
      posix_kill($this->PID, SIGKILL);
      pcntl_waitpid($this->PID, $status);
   }

   /**
    * Serve the listener until the process is killed, or the one that asked for
    * it is gone: killed there, it stops nobody.
    *
    * @param resource $server
    * @param resource $control
    */
   private function serving (mixed $server, mixed $control): void
   {
      $clients = [];
      $buffers = [];
      $started = [];
      $statuses = [];
      $owed = [];
      stream_set_blocking($control, false);

      // @@
      while (posix_getppid() === $this->parent) {
         $read = [$server, $control, ...$clients];
         $write = null;
         $except = null;
         @stream_select($read, $write, $except, 0, 10_000);

         $client = @stream_socket_accept($server, 0);

         if ($client !== false) {
            stream_set_blocking($client, false);
            stream_set_chunk_size($client, 1_048_576);
            $clients[] = $client;
            $buffers[] = '';
            $started[] = $this->kind === 'redis';
         }

         $now = hrtime(true) / 1e9;

         // @@
         foreach ($clients as $id => $client) {
            $data = @fread($client, 1_048_576);

            if ($data === '' || $data === false) {
               if (feof($client)) {
                  fclose($client);
                  unset($clients[$id]);
               }

               continue;
            }

            // ! Let go of the last copy: appending to a shared string copies it whole
            $buffer = '';
            $buffers[$id] .= $data;

            // @@ Whole messages only
            while (true) {
               $buffer = $buffers[$id];

               if ($this->kind === 'redis') {
                  $length = $this->measure($buffer);

                  if ($length === 0) {
                     break;
                  }

                  $buffers[$id] = substr($buffer, $length);
                  $owed[] = [
                     $this->time($now, substr($buffer, 0, $length)),
                     $id,
                     str_starts_with($buffer, "*1\r\n$4\r\nPING\r\n") ? "+PONG\r\n" : "+OK\r\n"
                  ];

                  continue;
               }

               // ! The startup message alone carries no type byte
               $head = $started[$id] ? 1 : 0;

               if (strlen($buffer) < $head + 4) {
                  break;
               }

               /** @var array{1:int} $length */
               $length = unpack('N', substr($buffer, $head, 4));

               if (strlen($buffer) < $head + $length[1]) {
                  break;
               }

               $buffers[$id] = substr($buffer, $head + $length[1]);

               if ($started[$id] === false) {
                  $started[$id] = true;
                  fwrite($client, 'R' . pack('N', 8) . pack('N', 0)
                     . 'K' . pack('N', 12) . pack('N', 4242) . pack('N', 9999)
                     . 'Z' . pack('N', 5) . 'I');
               }
               else if ($buffer[0] === 'Q') {
                  $request = substr($buffer, 5, $length[1] - 4);
                  // ! The end of a transaction, never `ROLLBACK TO`
                  $statuses[$id] = match (true) {
                     str_starts_with($request, 'BEGIN') => 'T',
                     str_starts_with($request, "COMMIT\0"), str_starts_with($request, "ROLLBACK\0") => 'I',
                     default => $statuses[$id] ?? 'I'
                  };
                  $owed[] = [
                     $this->time($now, $request),
                     $id,
                     'C' . pack('N', 13) . "SELECT 0\0" . 'Z' . pack('N', 5) . $statuses[$id]
                  ];
               }
            }
         }

         $released = @fread($control, 1) === '.';

         // @@
         foreach ($owed as $key => [$due, $id, $answer]) {
            if ($due > $now && ($due !== PHP_FLOAT_MAX || $released === false)) {
               continue;
            }

            unset($owed[$key]);

            if (isset($clients[$id])) {
               @fwrite($clients[$id], $answer);
            }
         }

         if ($released) {
            fwrite($control, '.');
         }
      }
   }

   /**
    * Time the answer of one request that arrived `$now`.
    */
   private function time (float $now, string $request): float
   {
      return str_contains($request, 'HOLD') ? PHP_FLOAT_MAX : $now + $this->delay;
   }

   /**
    * Measure the Redis command at the head of a buffer, in bytes: `*<parts>`,
    * then `$<length>` and the bytes of each. Zero while it is not whole.
    */
   private function measure (string $buffer): int
   {
      $end = strpos($buffer, "\r\n");

      if ($end === false) {
         return 0;
      }

      $parts = (int) substr($buffer, 1, $end - 1);
      $offset = $end + 2;

      // @@
      for ($part = 0; $part < $parts; $part++) {
         $end = strpos($buffer, "\r\n", min($offset, strlen($buffer)));

         if ($end === false) {
            return 0;
         }

         $offset = $end + 2 + (int) substr($buffer, $offset + 1, $end - $offset - 1) + 2;
      }

      // :
      return $offset <= strlen($buffer) ? $offset : 0;
   }
}
