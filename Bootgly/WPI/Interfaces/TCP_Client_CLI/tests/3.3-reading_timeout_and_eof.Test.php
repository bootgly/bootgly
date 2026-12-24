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
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Packages;


if (class_exists('TCPClientReadingProbeConnection', false) === false) {
   class TCPClientReadingProbeConnection extends Connection
   {
      public bool $closed = false;


      /** @param resource $Socket */
      public function __construct (mixed &$Socket, TCP_Client_CLI $Client)
      {
         $this->Socket = $Socket;
         $this->Client = $Client;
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

      public function close (): true
      {
         $this->closed = true;
         $this->status = self::STATUS_CLOSED;

         if (is_resource($this->Socket)) {
            @fclose($this->Socket);
         }

         return true;
      }
   }
}


return new Test(
   description: 'Packages::reading() exits immediately on peer EOF, honors float timeouts, and expires non-finite timeouts without spinning',
   test: new Assertions(Case: function (): Generator {
      $Client = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);

      // @ 1: Peer EOF breaks out of timed reading() at once with peerEOF=true and expired=false
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('Unable to open socket pair for EOF reading probe.');
      }
      [$Socket, $Peer] = $Pair;
      stream_set_blocking($Socket, false);
      fclose($Peer);
      $Connection = new TCPClientReadingProbeConnection($Socket, $Client);

      $started = microtime(true);
      try {
         $read = $Connection->reading($Socket, null, 2.0);
         $elapsed = microtime(true) - $started;

         yield new Assertion(
            description: 'Timed reading() on a peer-closed socket returns immediately with peerEOF=true and expired=false'
         )
            ->expect([
               'read' => $read,
               'peerEOF' => $Connection->peerEOF,
               'expired' => $Connection->expired,
               'closed' => $Connection->closed,
               'fast' => $elapsed < 0.25,
            ], Op::Identical, [
               'read' => false,
               'peerEOF' => true,
               'expired' => false,
               'closed' => true,
               'fast' => true,
            ])
            ->assert();
      }
      finally {
         if (is_resource($Socket)) {
            @fclose($Socket);
         }
      }

      // @ 2: Sub-second float timeout waits its fraction and marks expired=true
      $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($Pair === false) {
         throw new RuntimeException('Unable to open socket pair for float timeout probe.');
      }
      [$Socket, $Peer] = $Pair;
      stream_set_blocking($Socket, false);
      $Connection = new TCPClientReadingProbeConnection($Socket, $Client);

      try {
         $started = microtime(true);
         $read = $Connection->reading($Socket, null, 0.06);
         $elapsed = microtime(true) - $started;

         yield new Assertion(
            description: 'Sub-second float timeout waits its fraction and marks expired=true without closing an open peer'
         )
            ->expect([
               'read' => $read,
               'peerEOF' => $Connection->peerEOF,
               'expired' => $Connection->expired,
               'closed' => $Connection->closed,
               'bounded' => $elapsed >= 0.05 && $elapsed < 0.5,
            ], Op::Identical, [
               'read' => false,
               'peerEOF' => false,
               'expired' => true,
               'closed' => false,
               'bounded' => true,
            ])
            ->assert();

         // @ 3: Non-finite and non-positive timeouts (NAN, INF, -INF, 0.0, -1.0) expire immediately without busy-spinning
         $results = [];
         foreach (['NAN' => NAN, 'INF' => INF, '-INF' => -INF, 'zero' => 0.0, 'negative' => -1.0] as $label => $value) {
            $Connection->expired = false;
            $Connection->peerEOF = false;
            $started = microtime(true);
            $ok = $Connection->reading($Socket, null, $value);
            $dt = microtime(true) - $started;
            $results[$label] = [
               'ok' => $ok,
               'expired' => $Connection->expired,
               'fast' => $dt < 0.1,
            ];
         }

         yield new Assertion(
            description: 'Non-finite and non-positive float timeouts expire immediately without busy-spinning'
         )
            ->expect($results, Op::Identical, [
               'NAN' => ['ok' => false, 'expired' => true, 'fast' => true],
               'INF' => ['ok' => false, 'expired' => true, 'fast' => true],
               '-INF' => ['ok' => false, 'expired' => true, 'fast' => true],
               'zero' => ['ok' => false, 'expired' => true, 'fast' => true],
               'negative' => ['ok' => false, 'expired' => true, 'fast' => true],
            ])
            ->assert();
         // @ 4: Unsized/untimed plain-TCP fast lane distinguishes open silence (expired=true) from clean peer EOF (peerEOF=true, expired=false)
         $Connection->expired = false;
         $Connection->peerEOF = false;
         $fastSilent = $Connection->reading($Socket);
         $fastSilentState = [
            'read' => $fastSilent,
            'peerEOF' => $Connection->peerEOF,
            'expired' => $Connection->expired,
            'closed' => $Connection->closed,
         ];

         fclose($Peer);
         $Connection->expired = false;
         $Connection->peerEOF = false;
         $fastEOF = $Connection->reading($Socket);
         $fastEOFState = [
            'read' => $fastEOF,
            'peerEOF' => $Connection->peerEOF,
            'expired' => $Connection->expired,
            'closed' => $Connection->closed,
         ];

         yield new Assertion(
            description: 'Unsized/untimed fast-lane reading() sets expired=true on open silence and peerEOF=true with expired=false on peer EOF'
         )
            ->expect([
               'silent' => $fastSilentState,
               'eof' => $fastEOFState,
            ], Op::Identical, [
               'silent' => ['read' => false, 'peerEOF' => false, 'expired' => true, 'closed' => false],
               'eof' => ['read' => false, 'peerEOF' => true, 'expired' => false, 'closed' => true],
            ])
            ->assert();

         // @ 5: The stream closed here between the read and the look for its end, as by a signal handler
         $ended = null;
         try {
            $ended = Closure::bind(static fn (Packages $Package): bool => $Package->check($Socket), null, Packages::class)($Connection);
         }
         catch (TypeError $Error) {
            $ended = $Error->getMessage();
         }

         yield new Assertion(
            description: 'A stream closed here since the read has no end to look for, and nothing is thrown'
         )
            ->expect([is_resource($Socket), $ended], Op::Identical, [false, false])
            ->assert();
      }
      finally {
         if (is_resource($Socket)) {
            @fclose($Socket);
         }
         if (is_resource($Peer)) {
            @fclose($Peer);
         }
      }
   })
);
