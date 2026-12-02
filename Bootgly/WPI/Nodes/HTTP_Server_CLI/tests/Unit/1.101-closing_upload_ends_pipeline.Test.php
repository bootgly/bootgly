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
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


if (! class_exists('U1101Connection', false)) {
   class U1101Connection extends Connection
   {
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
         $this->writes = 0;
      }

      public function close (): true
      {
         $this->status = Connections::STATUS_CLOSED;

         return true;
      }
   }
}

if (! class_exists('U1101Response', false)) {
   class U1101Response extends Response
   {
      /**
       * Queue one streamed file record, as `upload()` does, without a file on
       * disk: `encode()` only sizes and hands over the record.
       */
      public function queue (bool $close): void
      {
         $this->stream = true;
         $this->files[] = [
            'file' => '/nonexistent',
            'identity' => [],
            'parts' => [['offset' => 0, 'length' => 4]],
            'pads' => [],
            'close' => $close,
         ];
         $this->sent = true;
      }
   }
}

/**
 * Regression for TCP-77: a streamed file that closes the connection once it is
 * sent (`upload(close: true)`, the default) must end the connection as
 * `Connection: close` does — the head says so, and `closeAfterWrite` stops the
 * transport from handling anything pipelined behind it. Before the fix the
 * close was only seen when the file finished (`uploadCloseRequested`), after
 * the pipelined requests had already run, and their answers were discarded.
 */
return new Test(
   description: 'A closing upload() ends the pipeline at encode time',
   test: new Assertions(Case: function (): Generator {
      // ! Encode one file response for a method, protocol, close flag and
      //   HTTP/2 stream (0: HTTP/1.x).
      $encode = static function (string $method, string $protocol, bool $close, int $stream = 0): array {
         $Socket = fopen('php://memory', 'w+');
         if ($Socket === false) {
            throw new RuntimeException('Could not open the transport fixture.');
         }

         $Connection = new U1101Connection($Socket);
         $Package = new class($Connection) extends TCPPackages {
            public function __construct (Connection $Connection)
            {
               $this->Connection = $Connection;

               $this->cache = true;
               $this->changed = true;
               $this->input = '';
               $this->output = '';
               $this->callbacks = [&$this->input];
               $this->expired = false;
               $this->consumed = 0;
               $this->rejected = false;

               $this->downloading = [];
               $this->uploading = [];
               $this->closeAfterWrite = false;
            }
         };

         $Request = new Request;
         $Request->method = $method;
         $Request->protocol = $protocol;
         $Request->stream = $stream;

         $Response = new U1101Response;
         $Response->reset($Package, $Request);
         $Response->queue($close);

         $length = null;
         $head = $Response->encode($Package, $length);
         fclose($Socket);

         return [
            'header' => preg_match('/\r\nConnection:\s*close\r\n/i', $head) === 1,
            'closeAfterWrite' => $Package->closeAfterWrite,
            'queued' => $Package->uploading !== [],
         ];
      };

      // # HTTP/1.1, close (the default) — the head and the transport close
      $result = $encode('GET', 'HTTP/1.1', true);
      yield new Assertion(
         description: 'HTTP/1.1 upload(close: true) sends Connection: close and closes after write',
      )
         ->expect($result)
         ->to->be(['header' => true, 'closeAfterWrite' => true, 'queued' => true])
         ->assert();

      // # HTTP/1.1, close: false — the control: the connection stays open
      $result = $encode('GET', 'HTTP/1.1', false);
      yield new Assertion(
         description: 'HTTP/1.1 upload(close: false) keeps the connection open',
      )
         ->expect($result)
         ->to->be(['header' => false, 'closeAfterWrite' => false, 'queued' => true])
         ->assert();

      // # HTTP/1.0 — no keep-alive head to change, the transport still closes
      $result = $encode('GET', 'HTTP/1.0', true);
      yield new Assertion(
         description: 'HTTP/1.0 upload(close: true) closes after write, with no Connection header',
      )
         ->expect($result)
         ->to->be(['header' => false, 'closeAfterWrite' => true, 'queued' => true])
         ->assert();

      // # HEAD — no file is streamed, so its close never applies
      $result = $encode('HEAD', 'HTTP/1.1', true);
      yield new Assertion(
         description: 'HEAD of a closing upload() streams nothing and keeps the connection',
      )
         ->expect($result)
         ->to->be(['header' => false, 'closeAfterWrite' => false, 'queued' => false])
         ->assert();

      // # HTTP/2 — a stream's file closes the stream, never the connection
      //   other streams share
      $result = $encode('GET', 'HTTP/2', true, 1);
      yield new Assertion(
         description: 'An HTTP/2 stream\'s closing upload() leaves the connection open',
      )
         ->expect($result['closeAfterWrite'])
         ->to->be(false)
         ->assert();
   })
);
