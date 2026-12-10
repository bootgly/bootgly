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
use Bootgly\API\Environments;
use Bootgly\API\Workables\Server as SAPI;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;


/**
 * C-REQ-1 — RFC 9110 §10.1.1 / §15.2: a server MUST NOT send 1xx responses
 * to an HTTP/1.0 client and MUST ignore a `100-continue` expectation in an
 * HTTP/1.0 request, including when the header block was warmed in
 * `Frame::$scans` by an earlier HTTP/1.1 request.
 */
return new Test(
   description: 'C-REQ-1: HTTP/1.0 requests with Expect: 100-continue never receive 100 Continue',
   test: new Assertions(Case: function (): Generator {
      $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($pair === false) {
         throw new RuntimeException('stream_socket_pair failed');
      }
      stream_set_blocking($pair[0], false);
      stream_set_blocking($pair[1], false);

      $Connection = new Connection($pair[0], '127.0.0.1', 51001);
      $Connection->encrypted = false;

      $Package = new class($Connection) extends TCPPackages {
         public string $rejection = '';
         public string $written = '';

         public function reject (string $raw): void
         {
            $this->rejected = true;
            $this->rejection = $raw;
         }

         public function writing (&$Socket, null|int $length = null, string $buffer = ''): bool
         {
            $this->written .= $buffer;
            return true;
         }
      };

      $Reflection = new ReflectionClass(Frame::class);
      $scansProp = $Reflection->getProperty('scans');
      $savedScans = $scansProp->getValue();
      $scansProp->setValue(null, []);
      $savedEnv = SAPI::$Environment;

      $Decode = static function (string $wire) use ($Package): array {
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->written = '';
         $Package->Decoder = null;
         $Package->closeAfterDrain = false;

         $Request = new Request;
         $buf = $wire;
         $state = $Request->decode($Package, $buf, strlen($wire));

         return [
            'state' => $state,
            'written' => $Package->written,
            'rejected' => $Package->rejected,
            'rejection' => $Package->rejection,
            'body' => $Request->Body->raw,
            'waiting' => $Request->Body->waiting,
            'close' => $Request->closeConnection,
         ];
      };

      try {
         SAPI::$Environment = Environments::Production;

         // @ Warm the header-block scan memo with HTTP/1.1 Expect: 100-continue
         $headBlock = "Host: 127.0.0.1:8080\r\nExpect: 100-continue\r\nContent-Length: 5\r\n\r\n";
         $h11 = $Decode("POST /spec HTTP/1.1\r\n{$headBlock}hello");
         yield new Assertion(
            description: 'Control: HTTP/1.1 Expect: 100-continue still emits 100 Continue',
         )
            ->expect([$h11['state'], $h11['written'], $h11['body']])
            ->to->be([States::Complete, "HTTP/1.1 100 Continue\r\n\r\n", 'hello'])
            ->assert();

         // @ Same header block replayed via HTTP/1.0 (memo hit + head+body together)
         $h10Replay = $Decode("POST /spec HTTP/1.0\r\n{$headBlock}hello");
         yield new Assertion(
            description: 'HTTP/1.0 replaying the memo-warmed Expect block emits no 100 Continue',
         )
            ->expect([$h10Replay['state'], $h10Replay['written'], $h10Replay['body'], $h10Replay['close']])
            ->to->be([States::Complete, '', 'hello', true])
            ->assert();

         // @ HTTP/1.0 head-only with Connection: keep-alive (waits for body without sending 100)
         $h10Split = $Decode("POST /spec HTTP/1.0\r\nHost: 127.0.0.1:8080\r\nConnection: keep-alive\r\nExpect: 100-continue\r\nContent-Length: 5\r\n\r\n");
         yield new Assertion(
            description: 'HTTP/1.0 keep-alive head-only Expect waits for body without sending 100 Continue',
         )
            ->expect([$h10Split['state'], $h10Split['waiting'], $h10Split['written'], $h10Split['close']])
            ->to->be([States::Complete, true, '', false])
            ->assert();

         // @ Control: HTTP/1.0 with unknown expectation still rejects with 417
         $h10Unknown = $Decode("POST /spec HTTP/1.0\r\nHost: 127.0.0.1:8080\r\nExpect: 999-unknown\r\nContent-Length: 0\r\n\r\n");
         yield new Assertion(
            description: 'Control: HTTP/1.0 with unknown Expect value still answers 417',
         )
            ->expect([$h10Unknown['state'], $h10Unknown['rejection']])
            ->to->be([States::Rejected, "HTTP/1.1 417 Expectation Failed\r\n\r\n"])
            ->assert();
      }
      finally {
         $scansProp->setValue(null, $savedScans);
         SAPI::$Environment = $savedEnv;
         fclose($pair[0]);
         fclose($pair[1]);
      }
   })
);
