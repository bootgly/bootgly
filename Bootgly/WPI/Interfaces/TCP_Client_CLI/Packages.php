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
use const STREAM_PEEK;
use function feof;
use function fread;
use function function_exists;
use function fwrite;
use function get_resource_type;
use function hrtime;
use function is_finite;
use function is_resource;
use function microtime;
use function ord;
use function restore_error_handler;
use function set_error_handler;
use function stream_get_meta_data;
use function stream_select;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function strlen;
use function substr;
use Throwable;
use TypeError;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ACI\Logs\Logger;
use Bootgly\WPI;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Events\Interests;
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


   /**
    * Maximum encrypted bytes peeked before a TLS `fread()` to validate record
    * framing across split/truncated records (HCLI-49). Covers all TLS 1.2/1.3
    * alerts and multiple coalesced post-handshake `NewSessionTicket` records.
    */
   private const int TLS_PEEK = 2048;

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
   /**
    * Whether a write is running: the socket may have taken bytes that `$output` still shows.
    */
   public private(set) bool $sending = false;
   /**
    * What the TLS session waits for instead of what was tried, which the socket
    * was ready for: `TLS::WRITE` after a read, `TLS::READ` after a write,
    * `TLS::NONE` otherwise. The loop watches the socket for that (`cross()`).
    */
   private int $crossed = TLS::NONE;
   /** Whether the loop watched the socket for reads when it crossed. */
   private bool $watched = true;
   /** Set with the first write of a TLS session that moved nothing. */
   private null|TLS $TLS = null;
   /** Whether a TLS read hit an OpenSSL error or an unclean TCP EOF/RST without a closure alert. */
   private bool $unclean = false;
   /** Partial 5-byte TLS record header carried across split reads (0..4 bytes). */
   private string $tlsHeader = '';
   /** Remaining octets of an in-progress TLS record (`0` = boundary, `>0` = exact, `-1` = large > TLS_PEEK). */
   private int $tlsRemaining = 0;
   /** Content-type byte of the in-progress TLS record (e.g. `0x15` Alert, `0x17` AppData). */
   private int $tlsType = 0;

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
      // ? On encrypted TLS sockets, `@feof()` silently consumes a bare TCP FIN
      //   under PHP's `SSL_OP_IGNORE_UNEXPECTED_EOF` without a `close_notify`
      //   alert — never set `peerEOF` from `fail()` on TLS (HCLI-49).
      if ($this->Connection->encrypted === false) {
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
    * whatever the application's handler returns, by a peer already gone, or by
    * what the session waits for (`TLS->diagnose()`).
    *
    * @param resource $Socket
    * @param null|int<0, max> $length
    *
    * @return bool
    */
   public function writing (&$Socket, null|int $length = null): bool
   {
      // ? The socket takes bytes again and a read waited for that, or a write
      //   that waited for the server is tried again
      if ($this->crossed !== TLS::NONE && $this->uncross($Socket) === false) {
         return false;
      }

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
      $this->sending = true;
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
               //   failure warns, except on OpenSSL 3.0: once the reset has
               //   been read, where only the lost peer tells it from a full
               //   socket, and once a fatal alert has.
               if (
                  $sent === 0
                  && ($failed || @stream_socket_get_name($Socket, true) === false)
               ) {
                  $sent = false;
               }
               else if ($sent === 0) {
                  $waited = ($this->TLS ??= new TLS)->diagnose($Socket);
                  // ? Ended: no write will move anything
                  if ($waited === TLS::NONE) {
                     $sent = false;
                  }
                  // ? A renegotiation, or a part of a key update, waits for the
                  //   server, and the socket stays writable meanwhile
                  else if ($waited === TLS::READ) {
                     $this->cross($Socket, TLS::READ);
                  }
               }
            }
            // ! Released before the unsent remainder is copied again below:
            //   the call never holds two copies of it
            unset($chunk);

            if ($sent === false) {
               // ! Preserve any prefix accepted by earlier writes in this
               //   call before close() exposes the remainder to accounting.
               $this->output = substr($buffer, $written);
               $this->sending = false;
               // @ Peer may have sent an early final response (e.g. HTTP 413)
               //   and closed/RSTed immediately while unread upload bytes
               //   remained; drain queued inbound bytes before tearing down
               if ($this->crossed === TLS::NONE) {
                  for ($pass = 0; $pass < 16; $pass++) {
                     if (
                        is_resource($Socket) === false
                        || $this->Connection->status !== Connection::STATUS_ESTABLISHED
                     ) {
                        return false;
                     }
                     try {
                        $peek = @stream_socket_recvfrom($Socket, 1, STREAM_PEEK);
                        $unread = ($peek !== false && $peek !== '')
                           || ($this->Connection->encrypted && stream_get_meta_data($Socket)['unread_bytes'] > 0);
                     }
                     catch (TypeError) {
                        break;
                     }
                     if ($unread === false) {
                        break;
                     }
                     if ($this->reading($Socket) === false) {
                        break;
                     }
                  }
               }
               if ($this->Connection->status !== Connection::STATUS_ESTABLISHED) {
                  return false;
               }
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
                  $this->sending = false;
                  return $this->fail($Socket, 'write', $written);
               }
               break;
            }

            $written += $sent;
            $this->TLS?->clear();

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
         // ! Thrown by a signal handler right after a write, it hides what that write
         //   took: `$sending` stays set, and nobody takes the output for unsent
         unset($chunk);
         $this->output = substr($buffer, $written);
         return $this->fail($Socket, 'write', $written);
      }

      // @ Consume exactly the accepted bytes — the suffix stays queued for
      //   the next write-ready event
      $this->output = substr($buffer, $written);
      $this->sending = false;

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
      // ? The server sent something: a write waited for that
      if ($this->crossed !== TLS::NONE) {
         $lent = $this->crossed === TLS::READ && $this->watched === false;
         if ($this->uncross($Socket) === false) {
            return false;
         }
         // ?: The protocol reads nothing for now (an HTTP/1.1 request on its way):
         //    the write takes what the session waited for, and nothing else
         if ($lent) {
            return $this->writing($Socket);
         }
      }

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
         if ($buffer === '' && $this->check($Socket) === false) {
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
         // ? Over TLS, a read that failed (bad MAC / decrypt error) or hit a
         //   bare TCP FIN/RST with no closure alert must never be marked as a
         //   clean peerEOF (RFC 9112 §9.8, HCLI-49)
         if ($this->unclean) {
            $this->Connection->close();
            return false;
         }

         // ? Crossed: the session lives, and it waits to write
         if ($this->crossed !== TLS::WRITE && $this->check($Socket)) {
            if (
               $this->Connection->encrypted === false
               || (is_resource($Socket) && stream_get_meta_data($Socket)['eof'])
            ) {
               $this->Connection->peerEOF = true;
            }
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
      //   `close_notify`, a bare FIN, or a damaged record), and no event tells
      //   it again. Only a clean closure alert marks `peerEOF`.
      if (
         $this->Connection->encrypted
         && $this->Connection->draining === false
         && is_resource($Socket)
         && ($this->unclean || stream_get_meta_data($Socket)['eof'])
      ) {
         if ($this->unclean === false) {
            $this->Connection->peerEOF = true;
         }
         $this->Connection->close();
      }

      return true;
   }
   /**
    * Walk TLS record headers inside a pre-read kernel `$peek` buffer against
    * the partial-record state carried from prior `WANT_READ` calls (HCLI-49).
    *
    * @param false|string $peek Raw encrypted bytes currently queued in the socket.
    *
    * @return array{header:string,remaining:int,completed:int,type:int}
    */
   private function inspect (false|string $peek): array
   {
      if ($peek === false || $peek === '') {
         return [
            'header' => $this->tlsHeader,
            'remaining' => $this->tlsRemaining,
            'completed' => 0,
            'type' => $this->tlsType,
         ];
      }

      if ($this->tlsRemaining === -1) {
         return [
            'header' => '',
            'remaining' => -1,
            'completed' => 0,
            'type' => $this->tlsType,
         ];
      }

      $header = $this->tlsHeader;
      $remaining = $this->tlsRemaining;
      $type = $this->tlsType;
      $lastType = 0;
      $completed = 0;
      $pos = 0;
      $len = strlen($peek);
      $capped = $len >= self::TLS_PEEK;

      if ($remaining > 0) {
         if ($len < $remaining) {
            return [
               'header' => '',
               'remaining' => $capped ? -1 : ($remaining - $len),
               'completed' => 0,
               'type' => $type,
            ];
         }

         $pos = $remaining;
         $remaining = 0;
         $lastType = $type;
         $type = 0;
         $completed++;
      }

      if ($header !== '' && $pos < $len) {
         $need = 5 - strlen($header);
         if ($len - $pos < $need) {
            return [
               'header' => $header . substr($peek, $pos),
               'remaining' => 0,
               'completed' => $completed,
               'type' => $lastType,
            ];
         }

         $fullHeader = $header . substr($peek, $pos, $need);
         $pos += $need;
         $header = '';
         $recordType = ord($fullHeader[0]);
         $recordLen = (ord($fullHeader[3]) << 8) | ord($fullHeader[4]);
         if ($len - $pos < $recordLen) {
            return [
               'header' => '',
               'remaining' => $capped ? -1 : ($recordLen - ($len - $pos)),
               'completed' => $completed,
               'type' => $recordType,
            ];
         }

         $pos += $recordLen;
         $lastType = $recordType;
         $completed++;
      }

      while ($pos < $len) {
         if ($len - $pos < 5) {
            $header = substr($peek, $pos);
            break;
         }

         $recordType = ord($peek[$pos]);
         $recordLen = (ord($peek[$pos + 3]) << 8) | ord($peek[$pos + 4]);
         $total = 5 + $recordLen;
         if ($pos + $total <= $len) {
            $pos += $total;
            $lastType = $recordType;
            $completed++;
            continue;
         }

         $remaining = $capped ? -1 : (($pos + $total) - $len);
         $type = $recordType;
         break;
      }

      // :
      return [
         'header' => $header,
         'remaining' => $remaining,
         'completed' => $completed,
         'type' => $remaining !== 0 ? $type : $lastType,
      ];
   }
   /**
    * Perform one read on an encrypted stream while distinguishing OpenSSL read
    * errors, bare TCP FIN/RST, and truncated TLS records from a clean TLS
    * `close_notify` EOF (HCLI-49).
    *
    * Tracks TLS record header + payload boundaries across partial reads so a
    * legitimate TCP-fragmented `close_notify` succeeds while bare FIN, TCP RST,
    * truncated 1..4-byte headers, forged 5-byte headers with truncated payload,
    * and corrupt records/bad MACs all mark `$this->unclean = true`.
    *
    * @param resource $Socket
    * @param int<1,max> $length
    *
    * @return false|string
    */
   private function fetch ($Socket, int $length): false|string
   {
      $peek = @stream_socket_recvfrom($Socket, self::TLS_PEEK, STREAM_PEEK);

      $warned = false;
      set_error_handler(static function () use (&$warned): bool {
         $warned = true;

         return true;
      });
      try {
         $chunk = @fread($Socket, $length);
      }
      finally {
         restore_error_handler();
      }

      if ($warned) {
         $this->unclean = true;
         $this->tlsHeader = '';
         $this->tlsRemaining = 0;
         $this->tlsType = 0;
      }
      else if ($chunk !== '' && $chunk !== false) {
         // @ Plaintext decrypted — OpenSSL stopped cleanly on a TLS record boundary
         $this->tlsHeader = '';
         $this->tlsRemaining = 0;
         $this->tlsType = 0;
      }
      else {
         $state = $this->inspect($peek);
         $meta = is_resource($Socket) ? stream_get_meta_data($Socket) : null;
         $eof = $meta !== null && $meta['eof'];
         if ($eof) {
            $protocol = isset($meta['crypto']) ? $meta['crypto']['protocol'] : null;
            $tls12NonAlert = $protocol !== null && $protocol !== 'TLSv1.3' && $state['type'] !== 0x15;
            if (
               $peek === false
               || $peek === ''
               || $state['completed'] === 0
               || $state['header'] !== ''
               || $state['remaining'] !== 0
               || $tls12NonAlert
            ) {
               $this->unclean = true;
            }
            $this->tlsHeader = '';
            $this->tlsRemaining = 0;
            $this->tlsType = 0;
         }
         else if ($peek !== false && $peek !== '') {
            // ? Only advance partial-record framing if OpenSSL actually consumed bytes
            //   (if WANT_WRITE left `$peek` untouched in the kernel queue, keep prior state)
            $after = is_resource($Socket)
               ? @stream_socket_recvfrom($Socket, strlen($peek), STREAM_PEEK)
               : false;
            if ($after !== $peek) {
               $this->tlsHeader = $state['header'];
               $this->tlsRemaining = $state['remaining'];
               $this->tlsType = $state['type'];
            }
         }
      }

      // :
      return $chunk;
   }
   /**
    * Wrapper around `TLS::probe()` that keeps warning and TLS record-framing
    * accounting consistent on PHP 8.5 (where `TLS::probe()` performs a fallback `fread()`).
    *
    * @param resource $Socket
    * @param false|string $buffer
    * @param int<1,max> $length
    *
    * @param-out false|string $buffer
    */
   private function probe ($Socket, false|string &$buffer, int $length): bool
   {
      if (function_exists('stream_socket_get_crypto_status')) {
         return TLS::probe($Socket, $buffer, $length);
      }

      // ? Already at EOF from `fetch()` — never re-inspect or re-read
      $before = stream_get_meta_data($Socket);
      if ($before['eof']) {
         return false;
      }

      $peek = @stream_socket_recvfrom($Socket, self::TLS_PEEK, STREAM_PEEK);

      $warned = false;
      set_error_handler(static function () use (&$warned): bool {
         $warned = true;

         return true;
      });
      try {
         $wantsWrite = TLS::probe($Socket, $buffer, $length);
      }
      finally {
         restore_error_handler();
      }

      if ($warned) {
         $this->unclean = true;
         $this->tlsHeader = '';
         $this->tlsRemaining = 0;
         $this->tlsType = 0;

         return false;
      }

      if ($wantsWrite === false) {
         if ($buffer !== '' && $buffer !== false) {
            $this->tlsHeader = '';
            $this->tlsRemaining = 0;
            $this->tlsType = 0;
         }
         else {
            $meta = is_resource($Socket) ? stream_get_meta_data($Socket) : null;
            if ($meta !== null && $meta['eof']) {
               $state = $this->inspect($peek);
               $protocol = isset($meta['crypto']) ? $meta['crypto']['protocol'] : null;
               $tls12NonAlert = $protocol !== null && $protocol !== 'TLSv1.3' && $state['type'] !== 0x15;
               if (
                  $peek === false
                  || $peek === ''
                  || $state['completed'] === 0
                  || $state['header'] !== ''
                  || $state['remaining'] !== 0
                  || $tls12NonAlert
               ) {
                  $this->unclean = true;
               }
               $this->tlsHeader = '';
               $this->tlsRemaining = 0;
               $this->tlsType = 0;
            }
            else if ($peek !== false && $peek !== '') {
               // ? Persist partial TLS record framing if fallback `fread()` consumed bytes
               $after = is_resource($Socket)
                  ? @stream_socket_recvfrom($Socket, strlen($peek), STREAM_PEEK)
                  : false;
               if ($after !== $peek) {
                  $state = $this->inspect($peek);
                  $this->tlsHeader = $state['header'];
                  $this->tlsRemaining = $state['remaining'];
                  $this->tlsType = $state['type'];
               }
            }
         }
      }

      // :
      return $wantsWrite;
   }
   /**
    * Check whether the server ended the stream, after a read that returned nothing.
    *
    * @param resource $Socket
    *
    * @return bool `false` too when a signal handler closed the connection since that read: it was
    *         ended here, and `feof()` takes no closed stream.
    */
   private function check ($Socket): bool
   {
      try {
         // ! `feof()` can move a TLS record out of the event loop's sight
         return $this->Connection->encrypted ? Probe::end($Socket) : @feof($Socket);
      }
      catch (TypeError) {
         return false;
      }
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
            if ($this->Connection->encrypted) {
               // @phpstan-ignore argument.type
               $buffer = $this->fetch($Socket, $length ?? 65535);
            }
            else {
               // @phpstan-ignore argument.type
               $buffer = @fread($Socket, $length ?? 65535);
            }
            #$buffer = @stream_socket_recvfrom($Socket, $length ?? 65535);

            // ? The read of a dispatch: the session may have to write first
            if (
               $buffer === ''
               && $this->unclean === false
               && $length === null
               && $timeout === null
               && $this->probe($Socket, $buffer, 65535)
            ) {
               $this->cross($Socket, TLS::WRITE);
               $this->expired = true;
               break;
            }

            if ($buffer === false || $this->unclean) break;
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
            //   Probe readability first so a clean close_notify cannot race an EAGAIN peek,
            //   then try one non-blocking read to drain any remaining SSL-layer bytes.
            if ($this->Connection->encrypted) {
               $read = [$Socket];
               $write = null;
               $except = null;
               if (@stream_select($read, $write, $except, 0, 0) === 1) {
                  $extra = $this->fetch($Socket, 65535);
                  if ($extra !== false && $extra !== '') {
                     $input .= $extra;
                     $received += strlen($extra);
                  }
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

   /**
    * Watch the socket for what the TLS session waits for, instead of what was
    * tried: the socket is ready for that one, and would be reported at once, on
    * every pass, for as long as the server leaves the session waiting.
    *
    * @param resource $Socket
    * @param int $status `TLS::WRITE` after a read, `TLS::READ` after a write.
    */
   private function cross ($Socket, int $status): void
   {
      $Event = $this->Connection->Event;
      // ? No reactor watches this socket
      if ($Event === null) {
         return;
      }

      [$awaited, $tried] = $status === TLS::WRITE
         ? [$Event::EVENT_WRITE, $Event::EVENT_READ]
         : [$Event::EVENT_READ, $Event::EVENT_WRITE];
      $this->crossed = $status;
      $this->watched = $Event instanceof Interests
         ? $Event->find($Socket, $Event::EVENT_READ)
         : true;
      if ($Event->add($Socket, $awaited, $this->Connection) === false) {
         $this->Connection->close();

         return;
      }
      $Event->del($Socket, $tried);

      if ($status === TLS::READ) {
         $this->TLS?->defer($Event, function () use ($Socket): void {
            if ($this->crossed === TLS::READ && $this->Connection->status <= Connection::STATUS_ESTABLISHED) {
               $this->uncross($Socket);
            }
         });
      }
   }
   /**
    * Watch the socket again for what was watched before the session crossed: for
    * reads only if the protocol took them then and still does, and for writes
    * while output is owed.
    *
    * @param resource $Socket
    *
    * @return bool `false` when the loop refused the socket, and the connection was
    *         closed.
    */
   private function uncross ($Socket): bool
   {
      $waited = $this->crossed;
      $this->crossed = TLS::NONE;

      $Event = $this->Connection->Event;
      if ($Event === null) {
         return true;
      }

      $this->TLS?->cancel($Event);
      // ? The protocol stopped its reads meanwhile (a WebSocket session that closes)
      if (
         $waited === TLS::READ
         && $Event instanceof Interests
         && $Event->find($Socket, $Event::EVENT_READ) === false
      ) {
         $this->watched = false;
      }

      $registered = true;
      if ($this->watched) {
         $registered = $Event->add($Socket, $Event::EVENT_READ, $this->Connection);
      }
      else {
         $Event->del($Socket, $Event::EVENT_READ);
      }
      if ($this->output === '') {
         $Event->del($Socket, $Event::EVENT_WRITE);
      }
      else if ($registered) {
         $registered = $Event->add($Socket, $Event::EVENT_WRITE, $this->Connection);
      }
      if ($registered === false) {
         $this->Connection->close();
      }

      // :
      return $registered;
   }

   public function write (&$Socket, null|int $length = null): bool
   {
      return false;
   }
   public function read (&$Socket): void
   {}
}
