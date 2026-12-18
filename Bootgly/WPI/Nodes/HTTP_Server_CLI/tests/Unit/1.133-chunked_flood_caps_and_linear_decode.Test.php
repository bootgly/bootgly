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
use Bootgly\ACI\Events\Timer;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Chunked;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * H-HSC-14 — `Decoder_Chunked` must bound chunk-count / tiny-chunk framing
 * amplification (including after a leading giant chunk and scaling with
 * `$maxBodySize`), cumulative chunk-extension / pre-semicolon BWS / leading-zero
 * metadata bytes across chunks, incremental trailer-line count, and the 5 s
 * trailer deadline (including silent-peer polling via `Connection::inspect()`),
 * while keeping single-line 8 KiB extensions, split reads, and pipeline cursor
 * accounting exact.
 */
return new Test(
   description: 'H-HSC-14: Decoder_Chunked bounds tiny chunks, cumulative extensions/BWS/zeros, incremental trailers, and silent trailer deadlines while preserving split-read cursor accuracy',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldRequest = isSet(Server::$Request) ? Server::$Request : null;
      $OldResponse = isSet(Server::$Response) ? Server::$Response : null;
      $OldRouter = isSet(Server::$Router) ? Server::$Router : null;
      $OldDecoder = TCP_Server_CLI::$Decoder;
      $OldEncoder = TCP_Server_CLI::$Encoder;
      $OldApplication = TCP_Server_CLI::$Application;
      $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $oldContext = isSet(TCP_Server_CLI::$context) ? TCP_Server_CLI::$context : null;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      $oldMaxBodySize = Request::$maxBodySize;
      $oldConnections = Connections::$Connections;
      $pair = false;
      $pair2 = false;
      $Connection = null;
      $Connection2 = null;

      try {
         Timer::del();
         TCP_Server_CLI::$context = [];
         $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($pair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }

         $Connection = new Connection($pair[0], '127.0.0.1', 51033);
         $Connection->encrypted = false;

         $Package = new class($Connection) extends TCPPackages {
            public string $rejection = '';

            public function reject (string $raw): void
            {
               $this->rejected = true;
               $this->rejection = $raw;
            }
         };

         $Server = new Server;
         pcntl_alarm(0);
         $Collection = new Connections($Server);
         TCP_Server_CLI::$Event = new Select($Collection);
         $WPI->Server = $Server;

         $head = "POST /spec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\nTransfer-Encoding: chunked\r\n\r\n";

         $Decode = static function (string $body) use ($Package, $head): array {
            $Package->rejected = false;
            $Package->rejection = '';
            $Package->consumed = 0;
            $Package->Decoder = null;
            $Request = new Request;
            $wire = "{$head}{$body}";
            $state = $Request->decode($Package, $wire, strlen($wire));

            return [
               'state' => $state,
               'rejection' => $Package->rejection,
               'body' => $Request->Body->raw,
               'consumed' => $Package->consumed,
               'headLen' => strlen($head),
            ];
         };

         $r400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
         $r431 = "HTTP/1.1 431 Request Header Fields Too Large\r\n\r\n";

         // @ 1. Tiny-chunk flood rejected (including after a leading giant chunk);
         //      NDJSON-style record+delimiter stream (`64B + 1B`), modest small-chunk,
         //      normal multi-chunk, and scaled 1 KiB-average uploads accepted while
         //      16 B-chunk amplification under huge `$maxBodySize` is rejected (R2-M4)
         $smallOk = $Decode(str_repeat("1\r\nA\r\n", 256) . "0\r\n\r\n");
         $ndjsonOk = $Decode(str_repeat("40\r\n" . str_repeat('R', 64) . "\r\n1\r\n\n\r\n", 260) . "0\r\n\r\n");
         $normalChunk = "20\r\n" . str_repeat('B', 32) . "\r\n";
         $normalOk = $Decode(str_repeat($normalChunk, 512) . "0\r\n\r\n");
         $tinyFlood = $Decode(str_repeat("1\r\nA\r\n", 257) . "0\r\n\r\n");
         $maskedTiny = $Decode("4000\r\n" . str_repeat('Z', 16384) . "\r\n" . str_repeat("1\r\nA\r\n", 257) . "0\r\n\r\n");
         $countFlood = $Decode(str_repeat("10\r\n" . str_repeat('C', 16) . "\r\n", 4097) . "0\r\n\r\n");

         Request::$maxBodySize = 32 * 1024 * 1024;
         $scaledOk = $Decode(str_repeat("400\r\n" . str_repeat('D', 1024) . "\r\n", 4097) . "0\r\n\r\n");
         Request::$maxBodySize = 512 * 1024 * 1024;
         $scaledSmallAvgRej = $Decode(str_repeat("10\r\n" . str_repeat('C', 16) . "\r\n", 4097) . "0\r\n\r\n");
         Request::$maxBodySize = $oldMaxBodySize;

         yield new Assertion(
            description: 'Tiny-chunk (even after a leading giant chunk) and excessive/low-average chunk floods reject with 400 while valid, NDJSON, and scaled bodies complete',
         )
            ->expect([
               'small_state' => $smallOk['state'],
               'small_len' => strlen($smallOk['body']),
               'ndjson_state' => $ndjsonOk['state'],
               'ndjson_len' => strlen($ndjsonOk['body']),
               'normal_state' => $normalOk['state'],
               'normal_len' => strlen($normalOk['body']),
               'tiny_state' => $tinyFlood['state'],
               'tiny_rej' => $tinyFlood['rejection'],
               'masked_tiny_state' => $maskedTiny['state'],
               'masked_tiny_rej' => $maskedTiny['rejection'],
               'count_state' => $countFlood['state'],
               'count_rej' => $countFlood['rejection'],
               'scaled_state' => $scaledOk['state'],
               'scaled_len' => strlen($scaledOk['body']),
               'scaled_small_avg_state' => $scaledSmallAvgRej['state'],
               'scaled_small_avg_rej' => $scaledSmallAvgRej['rejection'],
            ])
            ->to->be([
               'small_state' => States::Complete,
               'small_len' => 256,
               'ndjson_state' => States::Complete,
               'ndjson_len' => 260 * 65,
               'normal_state' => States::Complete,
               'normal_len' => 16384,
               'tiny_state' => States::Rejected,
               'tiny_rej' => $r400,
               'masked_tiny_state' => States::Rejected,
               'masked_tiny_rej' => $r400,
               'count_state' => States::Rejected,
               'count_rej' => $r400,
               'scaled_state' => States::Complete,
               'scaled_len' => 4097 * 1024,
               'scaled_small_avg_state' => States::Rejected,
               'scaled_small_avg_rej' => $r400,
            ])
            ->assert();

         // @ 2. Cumulative chunk-extension, pre-semicolon BWS, and leading-zero cap (8192 B)
         $singleMaxExt = '1;' . str_repeat('a', 8190) . "\r\nA\r\n0\r\n\r\n";
         $singleExtOk = $Decode($singleMaxExt);
         $modestZerosOk = $Decode("00001\r\nA\r\n000\r\n\r\n");
         $cumExtFlood = str_repeat('1;e=' . str_repeat('a', 4094) . "\r\nA\r\n", 3) . "0\r\n\r\n";
         $cumExtRej = $Decode($cumExtFlood);
         $preBwsFlood = str_repeat('1' . str_repeat(' ', 4096) . ";a=1\r\nA\r\n", 3) . "0\r\n\r\n";
         $preBwsRej = $Decode($preBwsFlood);
         $leadingZerosFlood = str_repeat(str_repeat('0', 4096) . "1\r\nA\r\n", 3) . "0\r\n\r\n";
         $leadingZerosRej = $Decode($leadingZerosFlood);

         yield new Assertion(
            description: 'Cumulative extensions, pre-semicolon BWS, and leading zeros above 8192 B reject with 431 while single 8 KiB lines and modest zeros pass',
         )
            ->expect([
               'single_state' => $singleExtOk['state'],
               'single_body' => $singleExtOk['body'],
               'zeros_ok_state' => $modestZerosOk['state'],
               'zeros_ok_body' => $modestZerosOk['body'],
               'cum_state' => $cumExtRej['state'],
               'cum_rej' => $cumExtRej['rejection'],
               'bws_state' => $preBwsRej['state'],
               'bws_rej' => $preBwsRej['rejection'],
               'zeros_rej_state' => $leadingZerosRej['state'],
               'zeros_rej' => $leadingZerosRej['rejection'],
            ])
            ->to->be([
               'single_state' => States::Complete,
               'single_body' => 'A',
               'zeros_ok_state' => States::Complete,
               'zeros_ok_body' => 'A',
               'cum_state' => States::Rejected,
               'cum_rej' => $r431,
               'bws_state' => States::Rejected,
               'bws_rej' => $r431,
               'zeros_rej_state' => States::Rejected,
               'zeros_rej' => $r431,
            ])
            ->assert();

         // @ 3. Incremental trailer-line count cap (64 lines), including incomplete trailer section
         $okTrailers = $Decode("1\r\nA\r\n0\r\n" . str_repeat("X-T: 1\r\n", 64) . "\r\n");
         $completeTooMany = $Decode("1\r\nA\r\n0\r\n" . str_repeat("X-T: 1\r\n", 65) . "\r\n");
         $incompleteTooMany = $Decode("1\r\nA\r\n0\r\n" . str_repeat("X-T: 1\r\n", 65));

         yield new Assertion(
            description: 'Up to 64 trailers complete; >64 trailers reject immediately with 431 even before the final CRLF',
         )
            ->expect([
               'ok_state' => $okTrailers['state'],
               'ok_body' => $okTrailers['body'],
               'complete_state' => $completeTooMany['state'],
               'complete_rej' => $completeTooMany['rejection'],
               'incomplete_state' => $incompleteTooMany['state'],
               'incomplete_rej' => $incompleteTooMany['rejection'],
            ])
            ->to->be([
               'ok_state' => States::Complete,
               'ok_body' => 'A',
               'complete_state' => States::Rejected,
               'complete_rej' => $r431,
               'incomplete_state' => States::Rejected,
               'incomplete_rej' => $r431,
            ])
            ->assert();

         // @ 4. Split-read cursor & pipelined suffix accounting across chunk/CRLF/trailer boundaries
         $SplitRequest = new Request;
         $SplitRequest->Body->waiting = true;
         $SplitDecoder = new Decoder_Chunked;
         $SplitDecoder->Request = $SplitRequest;
         $SplitDecoder->init();
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->Decoder = $SplitDecoder;

         $pipelined = "GET /next HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n";
         $fragments = [
            "5;a=1",
            "\r\nhel",
            "lo\r",
            "\n3\r\nbar\r\n0\r\nX-A: 1\r\n",
            "X-B: 2\r\n\r\n{$pipelined}",
         ];
         $states = [];
         $lastConsumed = 0;
         foreach ($fragments as $fragment) {
            $state = $SplitDecoder->decode($Package, $fragment, strlen($fragment));
            $states[] = $state;
            $lastConsumed = $Package->consumed;
         }
         $expectedLastConsumed = strlen("X-B: 2\r\n\r\n");

         yield new Assertion(
            description: 'Split reads across size, data, CRLF, and trailers reassemble cleanly and report exact consumed bytes before a pipelined suffix',
         )
            ->expect([
               'states' => $states,
               'body' => $SplitRequest->Body->raw,
               'last_consumed' => $lastConsumed,
            ])
            ->to->be([
               'states' => [
                  States::Incomplete,
                  States::Incomplete,
                  States::Incomplete,
                  States::Incomplete,
                  States::Complete,
               ],
               'body' => 'hellobar',
               'last_consumed' => $expectedLastConsumed,
            ])
            ->assert();

         // @ 5. 5s TRAILER_DEADLINE + silent-peer polling via Connection::inspect()
         //      and real Connections::sweep() with connectionIdleTimeout === 0 (R2-H5)
         $TrailerRequest = new Request;
         $TrailerRequest->Body->waiting = true;
         $TrailerDecoder = new Decoder_Chunked;
         $TrailerDecoder->Request = $TrailerRequest;
         $TrailerDecoder->init();
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->Decoder = $TrailerDecoder;

         $partial = "1\r\nA\r\n0\r\nX-A: 1\r\n";
         $tState = $TrailerDecoder->decode($Package, $partial, strlen($partial));
         $TrailerStarted = new ReflectionProperty(Decoder_Chunked::class, 'trailerStarted');
         // 3 s margin below 5 s deadline prevents wall-second rollover flakiness (R2-M5)
         $TrailerStarted->setValue($TrailerDecoder, time() - 2);
         $expAt2 = $TrailerDecoder->expire();
         $TrailerStarted->setValue($TrailerDecoder, time() - 5);
         $expAt5 = $TrailerDecoder->expire();

         // Silent peer with expired TrailerDecoder installed on Connection receives 408 and lingers/closes via inspect()
         stream_set_blocking($pair[1], false);
         $Connection->Decoder = $TrailerDecoder;
         $Connection->inspect(time());
         $silentWire = (string) @fread($pair[1], 1024);
         $silentClosed = $Connection->rejected === true
            && $Connection->Decoder === null
            && ($Connection->lingering > 0 || $Connection->status > Connections::STATUS_ESTABLISHED)
            && $silentWire === "HTTP/1.1 408 Request Timeout\r\n\r\n";

         // Real Connections::sweep() rejects expired TrailerDecoder with 408 even when connectionIdleTimeout === 0
         TCP_Server_CLI::$connectionIdleTimeout = 0;
         $pair2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($pair2 === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($pair2[1], false);
         $Connection2 = new Connection($pair2[0], '127.0.0.1', 51034);
         $TrailerDecoder2 = new Decoder_Chunked;
         $TrailerDecoder2->Request = new Request;
         $TrailerDecoder2->init();
         $TrailerDecoder2->decode($Package, $partial, strlen($partial));
         $TrailerStarted->setValue($TrailerDecoder2, time() - 5);
         $Connection2->Decoder = $TrailerDecoder2;
         Connections::$Connections = [$Connection2->id => $Connection2];
         Connections::sweep();
         $sweepWire = (string) @fread($pair2[1], 1024);
         $sweepZeroIdleClosed = $Connection2->due === 0
            && $Connection2->rejected === true
            && $Connection2->Decoder === null
            && ($Connection2->lingering > 0 || $Connection2->status > Connections::STATUS_ESTABLISHED)
            && $sweepWire === "HTTP/1.1 408 Request Timeout\r\n\r\n";

         yield new Assertion(
            description: 'TRAILER_DEADLINE (5s) expires after 5s and Connections::sweep()/inspect() reject silent peers with 408 + lingering close even with connectionIdleTimeout === 0',
         )
            ->expect([
               'partial_state' => $tState,
               'exp_at2' => $expAt2,
               'exp_at5' => $expAt5,
               'silent_closed' => $silentClosed,
               'sweep_zero_idle_closed' => $sweepZeroIdleClosed,
            ])
            ->to->be([
               'partial_state' => States::Incomplete,
               'exp_at2' => false,
               'exp_at5' => true,
               'silent_closed' => true,
               'sweep_zero_idle_closed' => true,
            ])
            ->assert();
      }
      finally {
         Request::$maxBodySize = $oldMaxBodySize;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         if ($Connection !== null) {
            $Connection->close();
         }
         if ($Connection2 !== null) {
            $Connection2->close();
         }
         foreach ([$pair, $pair2] as $p) {
            if (is_array($p)) {
               if (is_resource($p[0])) {
                  @fclose($p[0]);
               }
               if (is_resource($p[1])) {
                  @fclose($p[1]);
               }
            }
         }
         Connections::$Connections = $oldConnections;
         Closure::bind(static function (): void {
            Connections::$Supervised = [];
            Connections::$Carrying = [];
            Connections::$Lingering = [];
            Connections::$Sweeper = null;
            Connections::$sweep = 0;
            Connections::$pressured = false;
            Connections::$saturated = false;
            Connections::$saturatedRecently = false;
            Connections::$reclaimExhaustedAt = 0;
            Connections::$stalledExhaustedAt = 0;
            Connections::$Selected = null;
         }, null, Connections::class)();
         Timer::del();
         TCP_Server_CLI::$Decoder = $OldDecoder;
         TCP_Server_CLI::$Encoder = $OldEncoder;
         TCP_Server_CLI::$Application = $OldApplication;
         if ($oldContext !== null) {
            TCP_Server_CLI::$context = $oldContext;
         }
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($OldRequest !== null) {
            Server::$Request = $OldRequest;
         }
         if ($OldResponse !== null) {
            Server::$Response = $OldResponse;
         }
         if ($OldRouter !== null) {
            Server::$Router = $OldRouter;
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         pcntl_alarm(0);
      }
   }),
);
