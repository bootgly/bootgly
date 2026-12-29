<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Events\Selector;


use const E_WARNING;
use const STREAM_PEEK;
use function feof;
use function fstat;
use function is_array;
use function is_callable;
use function is_resource;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function stream_get_meta_data;
use function stream_select;
use function stream_socket_recvfrom;
use Throwable;
use TypeError;
use ValueError;


/**
 * Shared stream readiness probing and classification helpers used by both
 * `Selector::poll()` and `Bootgly\WPI\Events\Poll`.
 *
 * Centralizes three PHP 8.6 `Io\Poll` boundary adaptations:
 * - `surface()`: moves bytes already decrypted inside OpenSSL (`SSL_pending()`)
 *   into PHP's stream read buffer via a zero-time `stream_select()`, because
 *   `Io\Poll` does not query OpenSSL (`.docs/PHP/BUGS.md` `PHP-2`, `PHP-4`).
 * - `end()`: asks a stream for its EOF as `feof()` does, without moving a TLS
 *   record into OpenSSL, where no `Io\Poll` wait would report it.
 * - `classify()`: distinguishes always-ready regular files and character
 *   devices (`/dev/null`, `php://temp`) from truly invalid handles after
 *   `Io\Poll` refuses them with `ERROR_NOSUPPORT` (`.docs/PHP/IMPROVEMENTS.md` `PHP-2`).
 */
final class Probe
{
   /**
    * Move bytes OpenSSL already decrypted for one or more crypto streams into
    * PHP's read buffer so the Fiber queue and non-core `Poll` owners observe
    * them in `unread_bytes`, and level-triggered `Io\Poll` backends report
    * them. An edge-triggered loop resumes a Fiber on them without parking
    * only for a bounded run of consecutive awaits that consume none of them;
    * past it the Fiber parks until new peer bytes arrive or its deadline, if
    * any, passes.
    *
    * Absorbs `stream_select()`'s `FD_SETSIZE` warning and closed-stream
    * `ValueError`/`TypeError` chains (PHP 8.6 `PHP-4`), while allowing
    * unrelated error-handler or asynchronous-signal exceptions to propagate.
    *
    * @param resource|list<resource> $Target
    */
   public static function surface (mixed $Target): void
   {
      $Streams = is_array($Target) ? $Target : [$Target];
      if ($Streams === []) {
         return;
      }

      $Previous = set_error_handler(
         static function (
            int $level,
            string $message,
            string $file,
            int $line,
         ) use (&$Previous): bool {
            if (
               $level === E_WARNING
               && str_contains($message, 'stream_select()')
               && str_contains($message, 'FD_SETSIZE')
            ) {
               return true;
            }

            if (is_callable($Previous)) {
               return $Previous($level, $message, $file, $line) !== false;
            }

            return false;
         }
      );

      try {
         foreach ($Streams as $Stream) {
            if (is_resource($Stream) === false) {
               continue;
            }

            $read = [$Stream];
            $write = null;
            $except = null;
            try {
               @stream_select($read, $write, $except, 0, 0);
            }
            catch (TypeError | ValueError $Throwable) {
               // ? Only failures raised solely by stream_select() itself (including
               //   PHP 8.6's closed-stream ValueError->TypeError chain) are absorbed;
               //   async-signal or `$Previous` error-handler exceptions propagate
               if (self::attribute($Throwable, __FILE__, 'stream_select', chained: true) === false) {
                  throw $Throwable;
               }
            }
         }
      }
      finally {
         restore_error_handler();
      }
   }

   /**
    * Tell whether the peer ended a stream, as `feof()` does, without touching
    * the bytes that wait on it.
    *
    * On a crypto stream `feof()` calls OpenSSL's `SSL_peek()` when the socket is
    * readable: a record that has just arrived leaves the kernel queue for
    * OpenSSL, `Io\Poll` never reports it, and its connection waits for the next
    * bytes of its peer. This asks for what the last read met, then peeks the
    * socket below OpenSSL. An end behind bytes that wait (a TLS `close_notify`
    * too) and a reset are not told here: the loop reports the socket for them,
    * and the read that follows meets the end. A crypto stream must be
    * non-blocking: on a blocking one the peek waits for a byte.
    *
    * Ask only when OpenSSL holds nothing: after an empty read, or after one that
    * asked for a whole record (16 KiB) or more. The rest of a record read in
    * parts is not seen here, and an end behind it would be told too early.
    *
    * @param resource $Stream
    */
   public static function end (mixed $Stream): bool
   {
      $meta = stream_get_meta_data($Stream);
      // ? A plain stream has nowhere to hide a byte
      if (isSet($meta['crypto']) === false) {
         return feof($Stream);
      }
      if ($meta['unread_bytes'] > 0) {
         return false;
      }
      if ($meta['eof']) {
         return true;
      }

      // : Nothing but an ended peer answers an empty string (`false`: no byte yet)
      return @stream_socket_recvfrom($Stream, 1, STREAM_PEEK) === '';
   }

   /**
    * Tell whether a stream rejected by `Io\Poll` with `ERROR_NOSUPPORT` is an
    * always-ready regular file (`S_IFREG`) or character device (`S_IFCHR`, e.g.
    * `/dev/null`, `php://temp`, `STDIN </dev/null`), matching `stream_select()`.
    *
    * Directories and unstatable handles return `false`.
    *
    * @param resource $Stream
    */
   public static function classify (mixed $Stream): bool
   {
      if (is_resource($Stream) === false) {
         return false;
      }

      $stat = @fstat($Stream);
      $type = ($stat !== false ? $stat['mode'] : 0) & 0170000;

      // :
      return $type === 0100000 || $type === 0020000;
   }

   /**
    * Verify that `$Throwable` was raised directly by the given native call in
    * `$file`, distinguishing native failures from asynchronous signal or
    * userland error-handler exceptions.
    *
    * When `$chained` is `true`, every `$previous` link must also be a
    * `TypeError` or `ValueError` raised by the same native call in `$file`
    * (PHP 8.6's `stream_select()` closed-stream chain). When `$chained` is
    * `false`, `$Throwable->getPrevious()` must be `null`.
    */
   public static function attribute (
      Throwable $Throwable,
      string $file,
      string $function,
      null|string $class = null,
      bool $chained = false,
   ): bool
   {
      if ($chained === false) {
         $frame = $Throwable->getTrace()[0] ?? null;

         // :
         return $Throwable->getPrevious() === null
            && $frame !== null
            && ($frame['file'] ?? '') === $file
            && ($frame['class'] ?? null) === $class
            && $frame['function'] === $function;
      }

      for ($Current = $Throwable; $Current !== null; $Current = $Current->getPrevious()) {
         $frame = $Current->getTrace()[0] ?? null;
         if (
            ($Current instanceof TypeError || $Current instanceof ValueError) === false
            || $frame === null
            || ($frame['file'] ?? '') !== $file
            || ($frame['class'] ?? null) !== $class
            || $frame['function'] !== $function
         ) {
            return false;
         }
      }

      // :
      return true;
   }
}
