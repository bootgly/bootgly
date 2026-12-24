<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Connections;


use const STREAM_PEEK;
use function fread;
use function function_exists;
use function hrtime;
use function max;
use function min;
use function stream_get_meta_data;
use function stream_select;
use function stream_socket_get_crypto_status;
use function stream_socket_recvfrom;
use Closure;
use Throwable;

use Bootgly\ACI\Events\Scheduler;


/**
 * What a TLS session waits for, after a read or a write that moved nothing.
 *
 * TLS reads and writes cross: a session may have to write before it reads on (a
 * peer asked for a key update in return, and the socket is full) or to read
 * before it writes (a peer began a renegotiation, or sent a part of a key
 * update). `fread()` then gives `''` and `fwrite()` gives `0`, as on a socket
 * with nothing to give or to take — but the socket is ready for what was tried,
 * so the loop reports it again at once and for as long as the peer likes. The
 * owner of the connection asks here, and watches the socket for what the session
 * waits for instead.
 *
 * PHP 8.6 tells it (`stream_socket_get_crypto_status()`), and it is a fact.
 * Before it, the socket does: see each method. What a write waits for is then a
 * guess, and an instance keeps the writes in a row that moved nothing, so that
 * no single one of them decides: a connection has one from the first of them on.
 * Only a read or a write that moved nothing pays.
 */
class TLS
{
   /** Nothing: the session ended. */
   public const int NONE = 0;
   /** Bytes of the peer (`STREAM_CRYPTO_STATUS_WANT_READ`). */
   public const int READ = 1;
   /** Room in the socket (`STREAM_CRYPTO_STATUS_WANT_WRITE`). */
   public const int WRITE = 2;

   /**
    * Writes in a row that move nothing on a socket with room, before a guess
    * counts. PHP gives `0`, too, for a part of a record that left, and a session
    * that lives was seen to do it more than 60 times in a row.
    */
   public const int ATTEMPTS = 64;
   /** Those of them that a `defer()`red try may repeat. */
   public const int RETRIES = 8;
   /**
    * Nanoseconds without a byte moved on a socket with room, before a session
    * counts as ended. It is the first wait of `defer()`, too.
    */
   public const int PATIENCE = 20_000_000;
   /** The longest wait of `defer()`, in nanoseconds. */
   public const int PAUSE = 1_000_000_000;

   // * Metadata
   // # Writes in a row that moved nothing on a socket with room
   private int $attempts = 0;
   /** When the first of them was, on the monotonic clock. */
   private int $since = 0;
   /** Whether the peer had ended its half by then. */
   private bool $ended = false;
   /** The timer of the try that is due, `0` for none. */
   private int $timer = 0;


   /**
    * Tell, after an empty read, whether the session has to write before it reads
    * on. Call it before anything else touches the stream: `feof()` reads, too.
    *
    * Before PHP 8.6 a session that waits to write is one that leaves in the
    * kernel queue, untouched, the bytes that one more read finds there. That read
    * may bring data, when they arrived after the empty one: it is the caller's.
    *
    * @param resource $Socket
    * @param false|string $buffer What the empty read gave; replaced by what the
    *        other one gives.
    * @param int<1,max> $length The length of the read.
    *
    * @param-out false|string $buffer
    */
   public static function probe ($Socket, false|string &$buffer, int $length): bool
   {
      if (function_exists('stream_socket_get_crypto_status')) {
         return @stream_socket_get_crypto_status($Socket) === self::WRITE;
      }

      // ? The bytes of the peer, sealed: the same ones twice are ones not taken
      $queue = @stream_socket_recvfrom($Socket, 64, STREAM_PEEK);
      if ($queue === false || $queue === '' || stream_get_meta_data($Socket)['eof']) {
         return false;
      }
      try {
         $buffer = @fread($Socket, $length);
      }
      catch (Throwable) {
         $buffer = false;
      }

      // :
      return $buffer === ''
         && @stream_socket_recvfrom($Socket, 64, STREAM_PEEK) === $queue;
   }

   /**
    * Tell what the session waits for, after a write that moved nothing. One that
    * waits for a peer that ended its half waits for nothing, and ended as well.
    *
    * Before PHP 8.6 only a full socket is certain (`WRITE`). On a socket with
    * room, a session that ended (`NONE`) is told from one that waits for its peer
    * (`READ`) by the end of the stream — and either may be one that lives, whose
    * socket has just got room. So the answer stays `WRITE`, and the next event
    * tries again, until `ATTEMPTS` writes in a row moved nothing, and for `NONE`,
    * which no later write can correct, until `PATIENCE` has passed as well.
    * `READ` stays a guess: whoever acts on it also asks for a `defer()`red try.
    *
    * @param resource $Socket
    *
    * @return self::NONE|self::READ|self::WRITE
    */
   public function diagnose ($Socket): int
   {
      if (function_exists('stream_socket_get_crypto_status')) {
         return @stream_socket_get_crypto_status($Socket);
      }

      // ?: The socket is full
      $read = null;
      $write = [$Socket];
      $except = null;
      if (@stream_select($read, $write, $except, 0) !== 1) {
         $this->attempts = 0;

         return self::WRITE;
      }

      // @
      $now = (int) hrtime(true);
      $ended = stream_get_meta_data($Socket)['eof']
         || @stream_socket_recvfrom($Socket, 1, STREAM_PEEK) === '';
      if ($this->attempts === 0 || $this->ended !== $ended) {
         $this->attempts = 0;
         $this->since = $now;
         $this->ended = $ended;
      }
      $this->attempts++;

      // ?: Too soon to tell
      if (
         $this->attempts < self::ATTEMPTS
         || ($ended && $now - $this->since < self::PATIENCE)
      ) {
         return self::WRITE;
      }

      // :
      return $ended
         ? self::NONE
         : self::READ;
   }
   /** Forget the writes that moved nothing: one moved something. */
   public function clear (): void
   {
      $this->attempts = 0;
   }
   /**
    * Try again later, whatever the peer does: `READ` was a guess, and a session
    * that lives waits for nothing its peer will send. The waits grow with the
    * time without progress, up to `PAUSE`, and one of them is due at most: once
    * the wait ends by itself, `cancel()` it.
    * PHP 8.6 guesses nothing, and defers nothing.
    *
    * @param Closure(): void $Retry Puts the connection back to waiting for room.
    */
   public function defer (Scheduler $Event, Closure $Retry): void
   {
      if ($this->timer !== 0 || function_exists('stream_socket_get_crypto_status')) {
         return;
      }

      $now = (int) hrtime(true);
      $wait = $this->attempts === 0
         ? self::PATIENCE
         : min(max($now - $this->since, self::PATIENCE), self::PAUSE);
      $this->timer = $Event->defer($now + $wait, function () use ($Retry): void {
         $this->timer = 0;
         $this->attempts = min($this->attempts, self::ATTEMPTS - self::RETRIES);

         $Retry();
      });
   }
   /**
    * Give up the try that is due: the wait it belongs to ended. A loop that is
    * destroyed drops its timers without a word, so none may outlive its wait.
    */
   public function cancel (Scheduler $Event): void
   {
      // ?
      if ($this->timer === 0) {
         return;
      }

      $Event->cancel($this->timer);
      $this->timer = 0;
   }
}
