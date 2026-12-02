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
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame;


/**
 * CHUNK-1 — a chunked request body draws on the worker memory budget only
 * when it outlives the transport read that carried its head.
 *
 * The budget bounds what a worker holds BETWEEN event-loop callbacks. A
 * chunked body that completes in the read that carried its head holds
 * nothing past that read — exactly like a complete Content-Length body, which
 * was never charged — yet every such request paid the whole ledger: a token
 * built per request, the parsed head weighed field by field, a reservation
 * before parsing and its release. `Request::decode()` now decodes the bytes
 * that read already carries inline, and installs (and charges) the decoder
 * only when the body stays unfinished. Pinned:
 *
 * - head and whole body in one read: Complete, the body decoded, the wire
 *   cursor at the end of the request, nothing installed, the ledgers never
 *   moved — and a request pipelined behind it keeps its bytes;
 * - head and part of the body: the decoder is installed and charged with the
 *   head and the body it holds; the rest of the body completes it and the
 *   ledgers return to their base;
 * - the head alone: installed and charged, as before;
 * - a malformed chunk in the head's read is refused inline, nothing kept;
 * - an exhausted budget: a body complete in the head's read is still served
 *   (as a complete Content-Length body is), one that outlives it is refused
 *   with 503 and nothing kept;
 * - `Bodies` opens its footprint in the worker budget on its first charge.
 */
if (! class_exists('U1106Connection', false)) {
   class U1106Connection extends Connection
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
         $this->writes = 1;
      }

      // ! No event loop in this process: a close only marks the status.
      public function close (): true
      {
         $this->status = Connections::STATUS_CLOSED;

         return true;
      }
   }
}


return new Test(
   description: 'CHUNK-1: a chunked body draws on the worker budget only when it outlives the read that carried its head',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldRequest = $WPI->Request ?? null;
      $limit = TCP_Server_CLI::$maxWorkerPendingBytes;
      /** @var array<int,resource> $Sockets */
      $Sockets = [];

      if (! isset($WPI->Server)) {
         /** @var HTTP_Server_CLI $Server */
         $Server = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         $WPI->Server = $Server;
      }
      HTTP_Server_CLI::$Request = new Request;
      $WPI->Request = &HTTP_Server_CLI::$Request;

      $Total = new ReflectionProperty(Bodies::class, 'total');
      $Opened = new ReflectionProperty(Bodies::class, 'Buffers');

      try {
         // @ Both ledgers the body decoders move: the worker budget and the
         //   raw unfinished-body sum
         $Ledger = static fn (): array => [TCP_Server_CLI::$pendingBytes, $Total->getValue()];
         $base = $Ledger();

         $n = 0;
         // @ One peer's first read through the shared entry decoder
         $Drive = function (string $wire) use (&$Sockets): array {
            $Socket = fopen('php://memory', 'w+');
            if (! is_resource($Socket)) {
               throw new RuntimeException('U1106 probe stream did not open.');
            }
            $Sockets[] = $Socket;

            $Connection = new U1106Connection($Socket);
            $Package = new class($Connection) extends TCPPackages {};
            $Package->changed = true;
            $State = (new Decoder_)->decode($Package, $wire, strlen($wire));

            return [$Package, $State, $Socket];
         };
         // @ What the peer was told
         $Answer = static function (mixed $Socket): string {
            rewind($Socket);

            return (string) stream_get_contents($Socket);
         };
         $Head = static fn (int $n): string => "POST /u1106?n={$n} HTTP/1.1\r\nHost: localhost\r\n"
            . "Content-Type: application/octet-stream\r\nTransfer-Encoding: chunked\r\n\r\n";
         // @ What the parsed head costs, priced by production
         $Weigh = static function (string $head): int {
            $Socket = fopen('php://memory', 'w+');
            $Connection = new U1106Connection($Socket);
            $Package = new class($Connection) extends TCPPackages {};
            $Frame = Frame::parse($Package, $head, strlen($head));
            if (is_resource($Socket)) {
               fclose($Socket);
            }

            return $Frame === null ? -1 : Frame::weigh($Frame->headerRaw, $Frame->fields);
         };

         // --- Head and whole body in one read
         $head = $Head(++$n);
         $body = "5\r\nhello\r\n6\r\n world\r\n0\r\n\r\n";
         [$Package, $State] = $Drive("{$head}{$body}");
         /** @var Request $Request */
         $Request = $Package->decoded;

         yield new Assertion(
            description: 'A body complete in the head\'s read decodes inline: Complete, nothing installed, cursor at its end'
         )
            ->expect([
               $State,
               $Request->Body->raw,
               $Request->Body->waiting,
               $Package->Decoder,
               $Package->consumed,
            ])
            ->to->be([States::Complete, 'hello world', false, null, strlen($head) + strlen($body)])
            ->assert();

         yield new Assertion(
            description: '... and never moves the worker budget nor the unfinished-body sum'
         )
            ->expect($Ledger())
            ->to->be($base)
            ->assert();

         // --- A request pipelined behind it keeps its bytes
         $head = $Head(++$n);
         $next = "GET /u1106/next HTTP/1.1\r\nHost: localhost\r\n\r\n";
         [$Package, $State] = $Drive("{$head}2\r\nok\r\n0\r\n\r\n{$next}");

         yield new Assertion(
            description: 'The wire cursor stops at the terminal chunk: the pipelined request stays for the transport'
         )
            ->expect([$State, $Package->consumed, $Package->Decoder, $Ledger()])
            ->to->be([States::Complete, strlen($head) + strlen("2\r\nok\r\n0\r\n\r\n"), null, $base])
            ->assert();

         // --- Head and part of the body: installed and charged
         $head = $Head(++$n);
         $part = "5\r\nhel";
         [$Package, $State] = $Drive("{$head}{$part}");
         $Decoder = $Package->Decoder;
         /** @var Request $Request */
         $Request = $Package->decoded;
         $charged = $Ledger();

         yield new Assertion(
            description: 'A body that outlives the head\'s read installs the decoder, every byte consumed'
         )
            ->expect([
               $State,
               $Decoder instanceof Decoder_Chunked,
               $Request->Body->waiting,
               $Package->consumed,
            ])
            ->to->be([States::Complete, true, true, strlen($head) + strlen($part)])
            ->assert();

         yield new Assertion(
            description: '... charged with its parsed head and the body it holds'
         )
            ->expect([
               $Decoder instanceof Decoder_Chunked ? $Decoder->Bodies->head : -1,
               $charged[0] - $base[0],
               $charged[1] - $base[1],
            ])
            ->to->be([$Weigh($head), $Weigh($head) + Buffers::weigh(3), 3])
            ->assert();

         // @ A later read re-prices the installed decoder before it parses:
         //   the body held so far and the whole read, at their footprint
         $more = "lo\r\n6\r\n wo";
         $State = $Decoder instanceof Decoder_Chunked
            ? $Decoder->decode($Package, $more, strlen($more))
            : States::Rejected;
         $held = 3 + strlen($more);

         yield new Assertion(
            description: '... every later read re-prices it with the body and wire it then holds'
         )
            ->expect([
               $State,
               $Package->Decoder === $Decoder,
               $Ledger()[0] - $base[0],
               $Ledger()[1] - $base[1],
            ])
            ->to->be([
               States::Incomplete,
               true,
               $Weigh($head) + Buffers::weigh($held) + Buffers::weigh(strlen($more)),
               $held,
            ])
            ->assert();

         $rest = "rld\r\n0\r\n\r\n";
         $State = $Decoder instanceof Decoder_Chunked
            ? $Decoder->decode($Package, $rest, strlen($rest))
            : States::Rejected;

         yield new Assertion(
            description: '... and the rest of the body completes it, the ledgers back at their base'
         )
            ->expect([$State, $Request->Body->raw, $Package->Decoder, $Package->consumed, $Ledger()])
            ->to->be([States::Complete, 'hello world', null, strlen($rest), $base])
            ->assert();

         // --- The head alone: installed and charged, as before
         $head = $Head(++$n);
         [$Package, $State] = $Drive($head);
         $Decoder = $Package->Decoder;
         $charged = $Ledger();

         yield new Assertion(
            description: 'The head alone installs the decoder charged with that head'
         )
            ->expect([
               $State,
               $Decoder instanceof Decoder_Chunked ? $Decoder->Bodies->head : -1,
               $charged[0] - $base[0],
               $Package->consumed,
            ])
            ->to->be([States::Complete, $Weigh($head), $Weigh($head), strlen($head)])
            ->assert();

         if ($Decoder instanceof Decoder_Chunked) {
            $Decoder->disconnect();
         }
         $Package->Decoder = null;

         // --- A malformed chunk in the head's read: refused inline
         $head = $Head(++$n);
         [$Package, $State, $Socket] = $Drive("{$head}zz\r\nhello\r\n0\r\n\r\n");

         yield new Assertion(
            description: 'A malformed chunk size in the head\'s read is refused with 400, nothing kept'
         )
            ->expect([
               $State,
               str_starts_with($Answer($Socket), 'HTTP/1.1 400 '),
               $Package->Decoder,
               $Package->consumed,
               $Ledger(),
            ])
            ->to->be([States::Rejected, true, null, 0, $base])
            ->assert();

         // --- An exhausted budget
         TCP_Server_CLI::$maxWorkerPendingBytes = 1;

         $head = $Head(++$n);
         [$Package, $State] = $Drive("{$head}2\r\nok\r\n0\r\n\r\n");
         /** @var Request $Request */
         $Request = $Package->decoded;

         yield new Assertion(
            description: 'With the budget exhausted, a body complete in the head\'s read is still served'
         )
            ->expect([$State, $Request->Body->raw, $Package->Decoder, $Ledger()])
            ->to->be([States::Complete, 'ok', null, $base])
            ->assert();

         $head = $Head(++$n);
         [$Package, $State, $Socket] = $Drive("{$head}5\r\nhel");
         /** @var Request $Request */
         $Request = $Package->decoded;

         yield new Assertion(
            description: '... while one that outlives it is refused with 503, nothing kept, the body no longer awaited'
         )
            ->expect([
               $State,
               str_starts_with($Answer($Socket), 'HTTP/1.1 503 '),
               $Package->Decoder,
               $Package->consumed,
               $Request->Body->waiting,
               $Ledger(),
            ])
            ->to->be([States::Rejected, true, null, 0, false, $base])
            ->assert();

         TCP_Server_CLI::$maxWorkerPendingBytes = $limit;

         // --- Bodies opens its footprint on its first charge
         $Bodies = new Bodies;
         $before = $Opened->getValue($Bodies);
         $Bodies->release();
         $released = $Opened->getValue($Bodies);
         $Charged = new Bodies;
         $held = $Charged->hold(64);
         $after = $Opened->getValue($Charged);
         $Charged->release();

         yield new Assertion(
            description: 'Bodies opens its worker-budget footprint on its first charge, never before'
         )
            ->expect([$before, $released, $held, $after instanceof Buffers, $Ledger()])
            ->to->be([null, null, true, true, $base])
            ->assert();
      }
      finally {
         TCP_Server_CLI::$maxWorkerPendingBytes = $limit;
         if ($OldRequest !== null) {
            $WPI->Request = $OldRequest;
         }
         foreach ($Sockets as $Socket) {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }
      }
   })
);
