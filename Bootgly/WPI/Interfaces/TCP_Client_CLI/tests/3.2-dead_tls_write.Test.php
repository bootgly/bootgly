<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Events;


/**
 * A failed TLS write fails the connection at once.
 *
 * PHP reports a failed `SSL_write()` as a zero-byte write, the same value a
 * full socket returns. Read as backpressure, an upload to a server that reset
 * the connection kept its unsent body on a socket that never stops being
 * writable, and the client spun on it until the response timeout — forever
 * with `timeout = 0`. Pinned on real TLS connections with no deadline, the
 * write dispatches the reactor makes driven by hand:
 *
 * - a live server that does not read keeps the connection and its owed body
 *   — a full socket is backpressure, even right after an unrelated
 *   suppressed warning — and the write that left it owed held one copy of
 *   that body at most;
 * - a server that resets the connection mid-upload: the next write closes it;
 * - a server that resets between two writes of one call: the write that
 *   fails closes it, the bytes accepted before it stay consumed, and it held
 *   one copy of the unsent body at most;
 * - the same reset under an application error handler that returns nothing,
 *   so no error is recorded: it still closes;
 * - the same reset, already read outside the client: it still closes;
 * - a live server that half-closed its side keeps the connection and its
 *   owed body, as a server that does not read does;
 * - a TLS session that went fatal (a corrupt record, read outside the
 *   client) while its TCP connection stays open, under that handler: the
 *   next write closes it;
 * - a cleartext stream that cannot name its peer stays backpressure from its
 *   first zero-byte write: the retry is for TLS streams only;
 * - a write that throws (its socket closed under it by a progress hook) fails
 *   keeping only the unsent bytes, held once.
 *
 * Once the reset has been read, OpenSSL 3.0 raises no warning on the write:
 * there only the lost peer tells the failure apart, and the reset read
 * outside the client pins it. Where the write still warns (OpenSSL 3.5 and
 * later), the warning alone tells it.
 */
return new Test(
   description: 'It should fail a dead TLS write at once instead of waiting for a socket that never drains',
   test: new Assertions(Case: function (): Generator {
      $Sockets = [];
      /** @var array<int,Connection> $Connections */
      $Connections = [];
      $handling = false;
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
      // ! Far more than the loopback buffers take from a server that does not
      //   read: an upload always leaves an owed body behind (and a case whose
      //   body fit fails on its `owed`, never passes empty)
      $body = str_repeat('x', 16 * 1024 * 1024);
      // ! An event registers once: one progress hook for the whole spec, which
      //   runs the case's own `$Progress` while a case sets it
      $Progress = null;
      $Client->on(
         Events::DataProgress,
         static function ($Socket, $Connection, $Package, int $sent) use (&$Progress): void {
            if ($Progress !== null) {
               $Progress($Socket, $sent);
            }
         }
      );

      // ! Wait (bounded) until a socket has something to read; a relay, when
      //   there is one, carries the bytes there meanwhile
      $await = static function ($Socket, null|Closure $Pump = null): void {
         $deadline = (int) hrtime(true) + 1_000_000_000;
         do {
            if ($Pump !== null) {
               $Pump();
            }
            $Reads = [$Socket];
            $Writes = null;
            $Excepts = null;
            if ((int) @stream_select($Reads, $Writes, $Excepts, 0, 1_000) > 0) {
               return;
            }
         } while ((int) hrtime(true) < $deadline);
      };
      // ! A plain TCP connection to a listener, both ends nonblocking; `$TLS`
      //   makes the listener a TLS server, whose handshake `$handshake` drives
      $connect = static function (bool $TLS) use (&$Sockets): array {
         $Listener = @stream_socket_server(
            'tcp://127.0.0.1:0',
            $code,
            $message,
            context: stream_context_create(['ssl' => $TLS ? [
               'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
               'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
               'verify_peer' => false,
            ] : []])
         );
         if ($Listener === false) {
            throw new RuntimeException("3.2 could not listen: {$code} {$message}");
         }
         $Sockets[] = $Listener;
         $address = (string) stream_socket_get_name($Listener, false);
         $Socket = @stream_socket_client(
            "tcp://{$address}",
            $code,
            $message,
            2,
            context: stream_context_create(['ssl' => [
               'verify_peer' => false,
               'verify_peer_name' => false,
               'allow_self_signed' => true,
            ]])
         );
         $Accepted = is_resource($Socket) ? @stream_socket_accept($Listener, 2) : false;
         if (is_resource($Socket) === false || is_resource($Accepted) === false) {
            throw new RuntimeException('3.2 could not connect.');
         }
         foreach ([$Socket, $Accepted] as $Stream) {
            $Sockets[] = $Stream;
            stream_set_blocking($Stream, false);
         }

         return [$Accepted, $Socket];
      };
      $handshake = static function ($Server, $Socket, null|Closure $Pump = null): void {
         $client = 0;
         $server = 0;
         $deadline = (int) hrtime(true) + 2_000_000_000;
         while (($client !== true || $server !== true) && (int) hrtime(true) < $deadline) {
            if ($Pump !== null) {
               $Pump();
            }
            if ($client !== true) {
               $client = @stream_socket_enable_crypto($Socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            }
            if ($Pump !== null) {
               $Pump();
            }
            if ($server !== true) {
               $server = @stream_socket_enable_crypto($Server, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
            }
            if ($client === false || $server === false) {
               throw new RuntimeException('3.2 TLS handshake failed.');
            }
         }
         if ($client !== true || $server !== true) {
            throw new RuntimeException('3.2 TLS handshake timed out.');
         }
      };
      // ! The client connection of an established TLS session, its upload
      //   started: the first write fills the loopback buffers
      $upload = static function ($Socket) use ($Client, $body, &$Connections): array {
         // ! The runner's memory limit holds one owed body at a time
         foreach ($Connections as $Measured) {
            $Measured->output = '';
         }
         $Connection = new Connection($Socket, false, $Client);
         $Connections[] = $Connection;
         $Connection->encrypted = true;
         $Connection->output = $body;
         // ! The memory this write call takes beyond what it started with
         memory_reset_peak_usage();
         $base = memory_get_usage();
         $Connection->writing($Socket);
         $peak = memory_get_peak_usage() - $base;

         return [$Connection, strlen($Connection->output), $peak];
      };

      try {
         // # A live server that does not read: backpressure, never a failure
         [$Server, $Socket] = $connect(true);
         $handshake($Server, $Socket);
         [$Connection, $owed, $peak] = $upload($Socket);

         // @ Write dispatches on the full socket, each after an unrelated
         //   suppressed warning: a zero-byte write that only follows a stale
         //   error is still backpressure
         $stale = true;
         for ($i = 0; $i < 3; $i++) {
            @trigger_error('3.2 stale warning', E_USER_WARNING);
            $stale = $stale && error_get_last() !== null;
            $Connection->writing($Socket);
         }

         $state = json_encode([$owed, $stale, $Connection->status, strlen($Connection->output), $peak]);

         yield new Assertion(
            description: "a live server that does not read keeps the connection and its owed body (owed: {$owed} bytes)",
            fallback: "A full TLS socket was read as a failed write: {$state}"
         )
            ->expect([$owed > 0, $stale, $Connection->status, $Connection->output !== ''])
            ->to->be([true, true, Connection::STATUS_ESTABLISHED, true])
            ->assert();

         // ! A second copy of the owed body, held while the first is made,
         //   doubles what a large upload needs (an OOM well below the limit)
         yield new Assertion(
            description: "the write that left the body owed held one copy of it at most (peak: {$peak} bytes)",
            fallback: "The write held more than one copy of the owed body: {$state}"
         )
            ->expect($peak < $owed * 1.5)
            ->to->be(true)
            ->assert();

         // # The server resets the connection mid-upload: its end closes with
         //   the upload unread
         fclose($Server);
         $await($Socket);
         $Connection->writing($Socket);

         yield new Assertion(
            description: 'a server that resets the connection mid-upload: the next write closes it',
            fallback: "A reset TLS connection was kept open (status: {$Connection->status})."
         )
            ->expect($Connection->status > Connection::STATUS_ESTABLISHED)
            ->to->be(true)
            ->assert();

         // # The server resets between two writes of one call: the bytes the
         //   kernel took before the failed write stay consumed
         [$Server, $Socket] = $connect(true);
         $handshake($Server, $Socket);
         $accepted = 0;
         $Reset = $Server;
         $Progress = static function ($Socket, int $sent) use (&$accepted, &$Reset, $await): void {
            $accepted += $sent;
            // @ After the first accepted slice the server resets: the next
            //   write of this same call meets the dead session
            if (is_resource($Reset)) {
               fclose($Reset);
               $await($Socket);
            }
         };
         [$Connection, $owed, $peak] = $upload($Socket);
         $Progress = null;
         $state = json_encode([$accepted, $owed, strlen($body), $Connection->status, $peak]);

         yield new Assertion(
            description: "a server that resets between two writes of one call: the failed write closes it and keeps only the unsent bytes, held once (accepted: {$accepted} bytes, peak: {$peak} bytes)",
            fallback: "A mid-call reset kept the connection open or the accepted bytes queued: {$state}"
         )
            ->expect([$accepted > 0, $Connection->status > Connection::STATUS_ESTABLISHED, $owed, $peak < $owed * 1.5])
            ->to->be([true, true, strlen($body) - $accepted, true])
            ->assert();

         // # The same reset, with no error recorded for the failed write
         [$Server, $Socket] = $connect(true);
         $handshake($Server, $Socket);
         [$Connection, $owed] = $upload($Socket);

         fclose($Server);
         $await($Socket);
         // ! An application handler that does not return false (here it
         //   returns nothing) keeps PHP from recording any error, `@` included
         set_error_handler(static function (): void {});
         $handling = true;
         error_clear_last();
         $Connection->writing($Socket);
         $recorded = error_get_last();
         restore_error_handler();
         $handling = false;

         $state = json_encode([$owed, $recorded, $Connection->status]);

         yield new Assertion(
            description: "a reset under an application handler that records no error: the next write still closes it (owed: {$owed} bytes)",
            fallback: "A reset TLS connection was kept open under the handler: {$state}"
         )
            ->expect([$owed > 0, $recorded, $Connection->status > Connection::STATUS_ESTABLISHED])
            ->to->be([true, null, true])
            ->assert();

         // # The same reset, already read outside the client: after it,
         //   OpenSSL 3.0 raises nothing on the write — only the lost peer
         //   tells the failure apart
         [$Server, $Socket] = $connect(true);
         $handshake($Server, $Socket);
         [$Connection, $owed] = $upload($Socket);

         fclose($Server);
         $await($Socket);
         @fread($Socket, 65_536);
         $Connection->writing($Socket);

         $state = json_encode([$owed, $Connection->status]);

         yield new Assertion(
            description: "a reset already read outside the client: the next write still closes it (owed: {$owed} bytes)",
            fallback: "A reset TLS connection read elsewhere was kept open: {$state}"
         )
            ->expect([$owed > 0, $Connection->status > Connection::STATUS_ESTABLISHED])
            ->to->be([true, true])
            ->assert();

         // # A live server that half-closed its side: still backpressure
         [$Server, $Socket] = $connect(true);
         $handshake($Server, $Socket);
         [$Connection, $owed] = $upload($Socket);

         stream_socket_shutdown($Server, STREAM_SHUT_WR);
         $await($Socket);
         for ($i = 0; $i < 3; $i++) {
            $Connection->writing($Socket);
         }

         $state = json_encode([$owed, $Connection->status, strlen($Connection->output)]);

         yield new Assertion(
            description: "a live server that half-closed its side keeps the connection and its owed body (owed: {$owed} bytes)",
            fallback: "A half-closed TLS server was read as a failed write: {$state}"
         )
            ->expect([$owed > 0, $Connection->status, $Connection->output !== ''])
            ->to->be([true, Connection::STATUS_ESTABLISHED, true])
            ->assert();

         // # The TCP connection stays open, the TLS session goes fatal: a relay
         //   sits between the client and the server, and a corrupt record is
         //   injected on its client side
         [$Server, $Near] = $connect(true);
         [$Far, $Socket] = $connect(false);
         // ! The relay: `$Far` is the client's peer, `$Near` the server's
         $Pump = static function () use ($Near, $Far): void {
            $up = @fread($Far, 65_536);
            if ($up !== false && $up !== '') {
               @fwrite($Near, $up);
            }
            $down = @fread($Near, 65_536);
            if ($down !== false && $down !== '') {
               @fwrite($Far, $down);
            }
         };
         $handshake($Server, $Socket, $Pump);
         // @ Whatever the server sent after its handshake reaches the client
         for ($i = 0; $i < 20; $i++) {
            $Pump();
         }
         [$Connection, $owed] = $upload($Socket);

         // @ A corrupt application record, read outside the client: its TLS
         //   session fails on it, while its TCP connection stays open
         $padding = str_repeat("\x00", 32);
         @fwrite($Far, "\x17\x03\x03\x00\x20{$padding}");
         $await($Socket);
         // ! Under the application handler that records nothing: the failed
         //   write is still told apart
         set_error_handler(static function (): void {});
         $handling = true;
         @fread($Socket, 65_536);
         // @ The relay drains what the client already sent, so its socket is
         //   writable again — the reactor dispatches the write
         $deadline = (int) hrtime(true) + 1_000_000_000;
         while ((int) hrtime(true) < $deadline) {
            $drained = @fread($Far, 1_048_576);
            if ($drained === false || $drained === '') {
               break;
            }
         }
         $connected = @stream_socket_get_name($Socket, true) !== false;
         $Connection->writing($Socket);
         restore_error_handler();
         $handling = false;

         $state = json_encode([$owed, $connected, $Connection->status]);

         yield new Assertion(
            description: "a TLS session that went fatal on an open connection, under an application handler that records no error: the next write closes it (owed: {$owed} bytes)",
            fallback: "A fatal TLS session on an open connection was kept open: {$state}"
         )
            ->expect([$owed > 0, $connected, $Connection->status > Connection::STATUS_ESTABLISHED])
            ->to->be([true, true, true])
            ->assert();

         // # A cleartext stream that cannot name its peer (a socket pair, as
         //   a scripted double would be): its zero-byte write is backpressure
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         if ($Pair === false) {
            throw new RuntimeException('3.2 could not open a socket pair.');
         }
         foreach ($Pair as $Stream) {
            $Sockets[] = $Stream;
            stream_set_blocking($Stream, false);
         }
         [$Socket] = $Pair;
         // ! The constructor names the peer, which a socket pair cannot
         $Plain = new class ($Socket) extends Connection {
            /** @param resource $Socket */
            public function __construct (&$Socket)
            {
               $this->Socket = $Socket;
               $this->id = (int) $Socket;
               $this->timers = [];
               $this->encrypted = false;
               $this->peerEOF = false;
               $this->status = self::STATUS_ESTABLISHED;
               $this->output = '';
               $this->input = '';
               $this->written = 0;
               $this->read = 0;
               $this->writes = 0;
               $this->reads = 0;
               $this->errors = ['write' => 0, 'read' => 0];
               $this->expired = false;
               $this->Connection = $this;
            }
         };
         foreach ($Connections as $Measured) {
            $Measured->output = '';
         }
         $Connections[] = $Plain;
         $Plain->output = str_repeat('x', 4 * 1024 * 1024);
         $Plain->writing($Socket);
         $owed = strlen($Plain->output);
         for ($i = 0; $i < 3; $i++) {
            $Plain->writing($Socket);
         }

         $state = json_encode([$owed, $Plain->status, strlen($Plain->output)]);

         yield new Assertion(
            description: "a cleartext stream that cannot name its peer keeps the connection and its owed body (owed: {$owed} bytes)",
            fallback: "A full cleartext stream was read as a failed write: {$state}"
         )
            ->expect([$owed > 0, $Plain->status, $Plain->output !== ''])
            ->to->be([true, Connection::STATUS_ESTABLISHED, true])
            ->assert();

         // # A write that throws: a progress hook closes the socket after the
         //   first accepted slice, so the next write of the call meets a
         //   closed resource
         [$Server, $Socket] = $connect(false);
         $accepted = 0;
         $Progress = static function ($Stream, int $sent) use (&$accepted, &$Socket): void {
            $accepted += $sent;
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         };
         foreach ($Connections as $Measured) {
            $Measured->output = '';
         }
         $Thrown = new Connection($Socket, false, $Client);
         $Connections[] = $Thrown;
         $Thrown->output = $body;
         memory_reset_peak_usage();
         $base = memory_get_usage();
         $returned = $Thrown->writing($Socket);
         $peak = memory_get_peak_usage() - $base;
         $Progress = null;
         $owed = strlen($Thrown->output);
         $state = json_encode([$returned, $accepted, $owed, strlen($body), $peak]);

         yield new Assertion(
            description: "a write that throws fails keeping only the unsent bytes, held once (accepted: {$accepted} bytes, peak: {$peak} bytes)",
            fallback: "A throwing write kept the accepted bytes or held a second copy of the unsent ones: {$state}"
         )
            ->expect([$returned, $accepted > 0, $owed, $peak < $owed * 1.5])
            ->to->be([false, true, strlen($body) - $accepted, true])
            ->assert();
      }
      finally {
         $Progress = null;
         if ($handling) {
            restore_error_handler();
         }
         foreach ($Connections as $Connection) {
            $Connection->close();
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               fclose($Socket);
            }
         }
      }
   })
);
