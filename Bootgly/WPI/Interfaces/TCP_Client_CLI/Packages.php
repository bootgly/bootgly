<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Client_CLI;


use const PHP_EOL;
use function feof;
use function fread;
use function fwrite;
use function get_resource_type;
use function hrtime;
use function is_finite;
use function is_resource;
use function microtime;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_meta_data;
use function stream_socket_get_name;
use function strlen;
use function substr;
use Throwable;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI as Client;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;


/**
 * The wire bytes of a client connection carry its credential headers, so a
 * debug dump masks them.
 */
class Packages implements WPI\Connections\Packages, WPI\Connections\Drain
{
   use Redactable;


   // * Config
   // ...

   // * Data
   public Logger $Logger {
      get {
         if ( isSet($this->Logger) === false ) {
            $this->Logger = new Logger(channel: static::class);
         }

         return $this->Logger;
      }
   }

   // # IO
   #[Secret]
   public string $output;
   #[Secret]
   public string $input;

   // * Metadata
   public int $written;
   public int $read;
   // # Stats
   public int $writes;
   public int $reads;
   /** @var array<string,int> */
   public array $errors;
   // # Expiration
   public bool $expired;
   /**
    * Whether the `reading()` dispatch that just ended proved the socket drained.
    */
   public private(set) bool $drained = false;
   /**
    * Whether `Connections::connect()` proved PHP's stream read buffer is `0` on
    * this socket. Stamped by `Connections::connect()` through a closure bound
    * to `Connection`'s scope.
    */
   protected bool $unbuffered = false;

   public Connection $Connection;


   public function __construct (Connection &$Connection)
   {
      $this->Connection = $Connection;

      // * Config
      // ...

      // * Data
      // # IO
      $this->output ='';
      $this->input = '';

      // * Metadata
      $this->written = 0;         // Output Data length (bytes written).
      $this->read = 0;            // Input Data length (bytes read).
      // # Stats
      $this->writes = 0;          // Socket Write count
      $this->reads = 0;           // Socket Read count
      $this->errors['write'] = 0; // Socket Writing errors
      $this->errors['read'] = 0;  // Socket Reading errors
      // # Expiration
      $this->expired = false;
   }

   /**
    * Handle failed package operation.
    * 
    * @param resource $Socket
    * @param string $operation
    * @param mixed $result
    *
    * @return bool
    */
   public function fail ($Socket, string $operation, mixed $result): bool
   {
      try {
         $eof = @feof($Socket);
      }
      catch (Throwable) {
         $eof = false;
      }

      // @ Check connection reset?
      if ($eof) {
         // $this->log(
         //    'Failed to ' . $operation . ' package: End-of-file!' . PHP_EOL,
         //    self::LOG_WARNING_LEVEL
         // );

         $this->Connection->peerEOF = true;
         $this->Connection->close();

         return true;
      }

      // @ Check connection close intention?
      if ($result === 0) {
         #$this->Logger->log(debug: 'Failed to ' . $operation . ' package: 0 byte handled!' . PHP_EOL);
      }

      if (is_resource($Socket) && get_resource_type($Socket) === 'stream') {
         $this->Logger->log(
            warning: 'Failed to ' . $operation . ' package: closing connection...' . PHP_EOL
         );

         $this->Connection->close();
      }

      // ! Local handle — PHP rejects array writes chained through the client's
      //   protected(set) $Connections (verified), and ?-> cannot open a write chain
      $Connections = $this->Connection->Client?->Connections;
      if ($Connections !== null) {
         $Connections->errors[$operation]++;
      }

      return false;
   }
   /**
    * Write data to server.
    *
    * The output buffer is authoritative: every call consumes exactly the
    * bytes the kernel accepted, and an unsent suffix STAYS buffered for the
    * next write-ready event — a short `fwrite()` is progress, never
    * completion. The completion hook fires only when the buffer drains.
    *
    * A failed TLS write — which PHP reports as a zero-byte write, the value
    * a full socket returns — fails the connection as plain TCP does instead
    * of waiting for a socket that never drains: it is told from a full
    * socket by the warning its retry raises, caught by a handler of its own
    * whatever the application's handler returns, or by a peer already gone.
    *
    * @param resource $Socket
    * @param null|int<0, max> $length
    *
    * @return bool
    */
   public function writing (&$Socket, null|int $length = null): bool
   {
      // !
      $buffer = $this->output;
      $pending = strlen($buffer);
      $target = $length !== null && $length < $pending ? $length : $pending;
      $written = 0;

      // ? Nothing queued — a spurious write-ready event completes nothing
      if ($target === 0) {
         return true;
      }

      // @
      try {
         while ($written < $target) {
            $chunk = substr($buffer, $written, $target - $written);
            $sent = @fwrite($Socket, $chunk);

            // ? A TLS stream returns 0 both for a full socket (`WANT_WRITE`)
            //   and for a failed `SSL_write()` — a reset server, a fatal record
            //   or alert — where plain TCP returns false. A failed session
            //   fails again, with a warning: write the same chunk once more —
            //   the buffer an OpenSSL retry expects, and no second copy of the
            //   unsent body — under a handler of its own (an application
            //   handler that does not return false would keep PHP from
            //   recording it).
            if ($sent === 0 && $this->Connection->encrypted) {
               $failed = false;
               set_error_handler(static function () use (&$failed): bool {
                  $failed = true;

                  return true;
               });
               // ! A retry that throws reaches the catch below, which fails
               //   the write keeping the prefix already accepted
               try {
                  $sent = @fwrite($Socket, $chunk);
               }
               finally {
                  restore_error_handler();
               }
               // ? A failed write never recovers: fail as plain TCP does. The
               //   failure warns, except on OpenSSL 3.0 once the reset has
               //   been read: there only the lost peer tells it from a full
               //   socket.
               if (
                  $sent === 0
                  && ($failed || @stream_socket_get_name($Socket, true) === false)
               ) {
                  $sent = false;
               }
            }
            // ! Released before the unsent remainder is copied again below:
            //   the call never holds two copies of it
            unset($chunk);

            if ($sent === false) {
               // ! Preserve any prefix accepted by earlier writes in this
               //   call before close() exposes the remainder to accounting.
               $this->output = substr($buffer, $written);
               return $this->fail($Socket, 'write', $written);
            }
            // ? Zero progress — the kernel buffer is full. Yield back to the
            //   readiness loop instead of spinning; the caller's absolute
            //   deadline bounds a peer that never drains.
            if ($sent === 0) {
               $Client = $this->Connection->Client;
               $deadline = $Client?->deadline;
               $monotonicDeadline = $Client?->monotonicDeadline;
               if (
                  ($deadline !== null && microtime(true) >= $deadline)
                  || (
                     $monotonicDeadline !== null
                     && (int) hrtime(true) >= $monotonicDeadline
                  )
               ) {
                  // ! Reconcile a prefix accepted before this zero-progress
                  //   deadline just like false/exception terminal writes.
                  $this->output = substr($buffer, $written);
                  return $this->fail($Socket, 'write', $written);
               }
               break;
            }

            $written += $sent;

            // # Progress hook
            // ? Unlike DataWrite (full-buffer completion), this fires after
            //   every positive socket acceptance so request-boundary ledgers
            //   can timestamp requests completed by intermediate partial writes.
            if ($this->Connection->Client?->onDataProgress !== null) {
               ($this->Connection->Client->onDataProgress)(
                  $Socket,
                  $this->Connection,
                  $this,
                  $sent,
                  $pending - $written,
               );
            }
         }
      }
      catch (Throwable) {
         // ! A stream exception after partial progress must not resurrect
         //   bytes already accepted by the kernel.
         unset($chunk);
         $this->output = substr($buffer, $written);
         return $this->fail($Socket, 'write', $written);
      }

      // @ Consume exactly the accepted bytes — the suffix stays queued for
      //   the next write-ready event
      $this->output = substr($buffer, $written);

      // @ Set Stats
      $Client = $this->Connection->Client;
      $Connections = $Client?->Connections;
      if ($Connections !== null && $Connections->stats && $written > 0) {
         // Global
         $Connections->writes++;
         $Connections->written += $written;
         // Per client — $this->Connection IS the registry entry for $Socket;
         // direct access skips two hash lookups + cast per write.
         $this->Connection->writes++;
      }

      // ?: Unfinished — stay armed for the next write-ready event; the
      //    completion hook must never fire on a partial write
      if ($this->output !== '') {
         return true;
      }

      // # Hook
      if ($Client?->onDataWrite !== null) {
         ($Client->onDataWrite)($Socket, $this->Connection, $this);
      }

      return true;
   }
   /**
    * Read data from server.
    * 
    * @param resource $Socket
    * @param null|int<1,max> $length
    * @param null|int<0,max>|float $timeout
    *
    * @return bool
    */
   public function reading (
      &$Socket, null|int $length = null, null|int|float $timeout = null
   ): bool
   {
      $this->drained = false;

      // ? Reactor fast lane: an ordinary plain TCP dispatch is unsized and
      //   untimed. Adopt its one nonblocking read directly; TLS retains the
      //   generic drain because OpenSSL may hold decrypted bytes outside the
      //   descriptor readiness visible to stream_select().
      if (
         $length === null
         && $timeout === null
         && $this->Connection->encrypted === false
      ) {
         try {
            $buffer = @fread($Socket, 65535);
         }
         catch (Throwable) {
            $buffer = false;
         }

         $input = $buffer === false ? '' : $buffer;
         $received = $buffer === false ? 0 : strlen($buffer);
         if ($buffer === '' && @feof($Socket) === false) {
            $this->expired = true;
         }
         if ($buffer !== false && $this->unbuffered && $received < 65535) {
            $this->drained = true;
         }
      }
      else {
         [$buffer, $input, $received] = $this->receive(
            $Socket,
            $length,
            $timeout
         );
      }

      // @ Check connection close intention by server?
      // Close connection if input data is empty to avoid unnecessary loop?
      // TODO remove?
      if ($buffer === '') {
         // ! `feof()` can move a TLS record out of the event loop's sight
         if ($this->Connection->encrypted ? Probe::end($Socket) : @feof($Socket)) {
            $this->Connection->peerEOF = true;
            $this->Connection->close();
         }
         return false;
      }

      // @ Check issues
      if ($buffer === false) {
         return $this->fail($Socket, 'read', $buffer);
      }

      // @ Set Input
      $this->input = $input;

      // @ Set Stats (disable to max performance in benchmarks)
      $Client = $this->Connection->Client;
      $Connections = $Client?->Connections;
      if ($Connections !== null && $Connections->stats) {
         // Global
         $Connections->reads++;
         $Connections->read += $received;
      }

      // # Hook
      if ($Client?->onDataRead !== null) {
         ($Client->onDataRead)($Socket, $this->Connection, $this);
      }

      // ? Over TLS, the read behind the last record may have met the end (a
      //   `close_notify`, a damaged record), and no event tells it again
      if (
         $this->Connection->encrypted
         && $this->Connection->draining === false
         && is_resource($Socket)
         && stream_get_meta_data($Socket)['eof']
      ) {
         $this->Connection->peerEOF = true;
         $this->Connection->close();
      }

      return true;
   }
   /**
    * Receive through the sized, timed or encrypted compatibility path.
    *
    * @param resource $Socket
    * @param null|int<1,max> $length
    * @param null|int<0,max>|float $timeout
    *
    * @return array{false|string,string,int}
    */
   private function receive (
      &$Socket,
      null|int $length,
      null|int|float $timeout
   ): array
   {
      $input = '';
      $received = 0;
      $total = $length ?? 0;

      $timed = $timeout !== null && is_finite((float) $timeout) && $timeout > 0;
      $started = 0;
      if ($length > 0 || $timed) {
         $started = microtime(true);
      }

      try {
         do {
            // ! Contract: null uses 65535; a sized read re-enters only while
            //   positive bytes remain. PHPStan loses that loop invariant after
            //   `$length -= $bytes`.
            // @phpstan-ignore argument.type
            $buffer = @fread($Socket, $length ?? 65535);
            #$buffer = @stream_socket_recvfrom($Socket, $length ?? 65535);

            if ($buffer === false) break;
            if ($buffer === '') {
               if (Probe::end($Socket)) {
                  break;
               }
               if ($timeout === null || $timed === false || microtime(true) - $started >= $timeout) {
                  $this->expired = true;
                  break;
               }

               continue;
            }

            // ? Dominant path: the whole response arrives in one read — adopt
            //   the buffer by refcount instead of copying it into the empty
            //   accumulator (the copy scales with the response body size).
            if ($input === '') {
               $input = $buffer;
            }
            else {
               $input .= $buffer;
            }

            $bytes = strlen($buffer);
            $received += $bytes;

            if ($length) {
               $length -= $bytes;
               continue;
            }

            // @ TLS may buffer additional decrypted data that stream_select() cannot see.
            //   Try one more non-blocking read to drain any remaining SSL-layer bytes.
            if ($this->Connection->encrypted) {
               $extra = @fread($Socket, 65535);
               if ($extra !== false && $extra !== '') {
                  $input .= $extra;
                  $received += strlen($extra);
               }
            }

            break;
         }
         while ($received < $total || $total === 0);
      }
      catch (Throwable) {
         $buffer = false;
      }

      return [$buffer, $input, $received];
   }

   public function write (&$Socket, null|int $length = null): bool
   {
      return false;
   }
   public function read (&$Socket): void
   {}
}
