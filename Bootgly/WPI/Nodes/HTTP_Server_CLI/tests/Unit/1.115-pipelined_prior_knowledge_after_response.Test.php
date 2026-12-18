<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Encoder as ServerEncoder;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Modules\HTTP\Protocols;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * Regression — HTTP/2 prior knowledge (RFC 9113 §3.3) only starts a
 * connection: the sniff commits to HTTP/2 only while the connection has
 * not been answered (`writes === 0`). A pipelined read holds its responses
 * and writes them at its end, so the first response of the read is not on
 * the wire yet when the next request is decoded — the connection must
 * count as answered all the same.
 *
 * One read carries an HTTP/1.1 request and, behind it, the HTTP/2
 * connection preface:
 *
 * - the connection stays HTTP/1.1: the preface line is an HTTP/1.1
 *   request line with an unsupported version, refused with a 505;
 * - the wire is the first response, then the refusal.
 */

if (! class_exists('U1115Stream', false)) {
   class U1115Stream
   {
      public static string $input = '';
      public static int $offset = 0;
      public static string $written = '';

      public mixed $context;

      public static function reset (string $input): void
      {
         self::$input = $input;
         self::$offset = 0;
         self::$written = '';
      }

      public function stream_open (string $path, string $mode, int $options, null|string &$opened_path): bool
      {
         return true;
      }

      public function stream_read (int $count): string
      {
         $chunk = substr(self::$input, self::$offset, $count);
         self::$offset += strlen($chunk);

         return $chunk;
      }

      public function stream_write (string $data): int
      {
         self::$written .= $data;

         return strlen($data);
      }

      public function stream_eof (): bool
      {
         return self::$offset >= strlen(self::$input);
      }

      /** @return array<string,mixed> */
      public function stream_stat (): array
      {
         return [];
      }
   }
}

if (! class_exists('U1115Connection', false)) {
   class U1115Connection extends Connection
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
         // ! Not answered yet: the prior-knowledge sniff is armed
         $this->writes = 0;
      }

      public function close (): true
      {
         $this->closed = true;
         $this->status = Connections::STATUS_CLOSED;

         if (is_resource($this->Socket)) {
            @fclose($this->Socket);
         }

         return true;
      }
   }
}

if (! class_exists('U1115Encoder', false)) {
   class U1115Encoder implements ServerEncoder
   {
      public static int $responses = 0;

      public static function encode (ServerPackages $Package, null|int &$length): string
      {
         $ordinal = ++self::$responses;
         $body = "R{$ordinal}";
         $length = strlen($body);

         return $body;
      }
   }
}


return new Test(
   description: 'It should keep a connection answered in a pipelined read on HTTP/1.1 when the HTTP/2 preface follows',
   test: new Assertions(Case: function (): Generator {
      $scheme = 'bootgly-u1115-preface';
      if (! in_array($scheme, stream_get_wrappers(), true)) {
         stream_wrapper_register($scheme, U1115Stream::class);
      }

      U1115Stream::reset("GET /u1115 HTTP/1.1\r\nHost: localhost\r\n\r\nPRI * HTTP/2.0\r\n\r\nSM\r\n\r\n");
      U1115Encoder::$responses = 0;

      $Socket = fopen("{$scheme}://probe", 'w+');
      if (! is_resource($Socket)) {
         yield new Assertion(description: 'U1115 probe stream opens')
            ->expect(false)
            ->to->be(true)
            ->assert();
         return;
      }

      $WPI = WPI;
      $OldRequest = $WPI->Request ?? null;
      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $OldProtocols = HTTP_Server_CLI::$protocols;
      $oldHTTP2 = HTTP_Server_CLI::$enableHTTP2;

      $Connection = new U1115Connection($Socket);
      $Package = new class($Connection) extends TCPPackages {};

      TCPServer::$Decoder = new Decoder_;
      TCPServer::$Encoder = new U1115Encoder;
      HTTP_Server_CLI::$protocols = Protocols::Auto;
      HTTP_Server_CLI::$enableHTTP2 = true;

      try {
         $WPI->Request = new Request;

         // @ One read: an HTTP/1.1 request, the HTTP/2 preface behind it
         $Package->reading($Socket);

         yield new Assertion(
            description: 'The connection stays HTTP/1.1: the preface is refused as an HTTP/1.1 request line',
         )
            ->expect([
               $Package->Decoder instanceof Decoder_HTTP2,
               $Package->rejected,
            ])
            ->to->be([false, true])
            ->assert();

         yield new Assertion(
            description: 'The wire is the first response, then the 505 refusal',
         )
            ->expect(U1115Stream::$written)
            ->to->be("R1HTTP/1.1 505 HTTP Version Not Supported\r\n\r\n")
            ->assert();
      }
      finally {
         TCPServer::$Decoder = $OldDecoder;
         TCPServer::$Encoder = $OldEncoder;
         HTTP_Server_CLI::$protocols = $OldProtocols;
         HTTP_Server_CLI::$enableHTTP2 = $oldHTTP2;
         $Package->Buffers->release();
         if ($OldRequest !== null) {
            $WPI->Request = $OldRequest;
         }

         if (is_resource($Socket)) {
            @fclose($Socket);
         }
      }
   })
);
