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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;


if (! class_exists('U1102Connection', false)) {
   class U1102Connection extends Connection
   {
      public bool $closed = false;

      /** @param resource $Socket */
      public function __construct (mixed &$Socket)
      {
         $this->Socket = $Socket;
         $this->timers = [];
         $this->expiration = 15;
         $this->ip = '127.0.0.1';
         $this->port = 12345;
         $this->encrypted = false;
         $this->handshaking = false;
         $this->handshakeTimer = 0;
         $this->status = Connections::STATUS_ESTABLISHED;
         $this->started = time();
         $this->used = time();
         $this->writes = 1;

         $this->downloading = [];
         $this->uploading = [];
      }

      public function close (): true
      {
         $this->closed = true;
         $this->status = Connections::STATUS_CLOSED;

         return true;
      }
   }
}

/**
 * Regression for SRV-7: a recycling worker sheds the connections that carry
 * no work (`shed()`), at once. A lingering connection — closed for writing
 * after its last response, still discarding what the client sends — looks
 * idle to it, but closing it then turns the client's late bytes into a reset
 * that can destroy the response it has not read yet. The lingering close ends
 * it within its own deadline; `shed()` must leave it alone.
 */
return new Test(
   description: 'A recycling worker does not shed a lingering connection',
   test: new Assertions(Case: function (): Generator {
      $Saved = Connections::$Connections;

      $Pairs = [];
      try {
         // ! Two idle keep-alive connections, no input waiting
         $open = static function () use (&$Pairs): U1102Connection {
            $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            if ($Pair === false) {
               throw new RuntimeException('Could not open a socket pair.');
            }
            $Pairs[] = $Pair;

            return new U1102Connection($Pair[0]);
         };
         $Idle = $open();
         $Lingering = $open();
         // ! The second one is lingering
         Closure::bind(function (): void {
            $this->lingering = 1;
         }, $Lingering, Packages::class)();

         Connections::$Connections = [1 => $Idle, 2 => $Lingering];

         $Node = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         Closure::bind(function (): void {
            $this->shed();
         }, $Node, HTTP_Server_CLI::class)();

         yield new Assertion(
            description: 'an idle keep-alive connection is shed (the control)',
         )
            ->expect($Idle->closed)
            ->to->be(true)
            ->assert();

         yield new Assertion(
            description: 'a lingering connection is left to its own deadline',
         )
            ->expect($Lingering->closed)
            ->to->be(false)
            ->assert();
      }
      finally {
         Connections::$Connections = $Saved;
         foreach ($Pairs as $Pair) {
            foreach ($Pair as $End) {
               if (is_resource($End)) {
                  fclose($End);
               }
            }
         }
      }
   })
);
