<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * Edge-triggered write readiness on mask-3 (`READ + WRITE`) watchers
 * (OL-POLL-1 Phase 2):
 *
 * Because `EPOLLET` is per file descriptor, adding `EVENT_READ` alongside
 * `EVENT_WRITE` makes the write side edge-triggered too. Harvest rearm
 * restores exact level semantics for writers:
 *
 * (a) Mask-3 writer with `SO_SNDBUF` 16 KiB completes a 2 MiB response while
 *     the peer drains concurrently;
 * (b) Mask-3 writer returning early (capped 4 KiB per dispatch, simulating
 *     relieving / write budget) completes a 256 KiB transfer without hanging;
 * (c) `EPOLLOUT` after partial drain: a mask-3 writer that saturates the send
 *     buffer to EAGAIN wakes and completes once the peer drains bytes.
 */
return new Test(
   description: 'Poll ET: mask-3 (READ+WRITE) writers complete 2 MiB constrained transfers, early returns, and post-drain EPOLLOUT',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Connections = new class implements Connections {
         public function connect (): bool { return true; }
      };
      $Sockets = [];
      $tcpPair = static function (int $bufSize = 16_384) use (&$Sockets): array {
         $Srv = stream_socket_server('tcp://127.0.0.1:0', $ec, $em);
         if ($Srv === false) {
            throw new RuntimeException("Could not bind loopback listener: {$em}");
         }
         $addr = (string) stream_socket_get_name($Srv, false);
         $Client = stream_socket_client("tcp://{$addr}", $ec, $em, 2.0);
         $Peer = stream_socket_accept($Srv, 2.0);
         fclose($Srv);
         if ($Client === false || $Peer === false) {
            throw new RuntimeException('Could not establish loopback TCP pair.');
         }
         foreach ([$Peer, $Client] as $S) {
            stream_set_blocking($S, false);
            stream_set_read_buffer($S, 0);
            stream_set_write_buffer($S, 0);
            $Sockets[] = $S;
         }
         // ! Shrink SO_SNDBUF on the sender only (post-handshake SO_RCVBUF below loopback's
         //   64 KiB MSS triggers Linux TCP SWS deadlock even on level-triggered Select)
         if (function_exists('socket_import_stream')) {
            $Raw = socket_import_stream($Peer);
            if ($Raw !== false) {
               @socket_set_option($Raw, SOL_SOCKET, SO_SNDBUF, $bufSize);
            }
         }

         return [$Peer, $Client];
      };

      try {
         // # (a) Mask-3 writer with SO_SNDBUF 16 KiB completes a 2 MiB response
         [$srvA, $cliA] = $tcpPair(16_384);
         $Loop = new Poll($Connections);
         $totalA = 2 * 1024 * 1024;
         $payloadA = str_repeat('0123456789ABCDEF', $totalA / 16);
         $expectedHashA = hash('sha256', $payloadA);

         $WriterA = new class ($Loop, $payloadA) {
            private Poll $Loop;
            private string $data;
            public int $offset = 0;
            public int $total;
            public int $writeDispatches = 0;
            public bool $done = false;
            public function __construct (Poll $Loop, string $data)
            {
               $this->Loop = $Loop;
               $this->data = $data;
               $this->total = strlen($data);
            }
            public function reading (mixed $Socket): void
            {
               @fread($Socket, 65_536);
            }
            public function writing (mixed $Socket): void
            {
               $this->writeDispatches++;
               $n = @fwrite($Socket, substr($this->data, $this->offset, 65_536));
               if (is_int($n) && $n > 0) {
                  $this->offset += $n;
               }
               if ($this->offset >= $this->total) {
                  $this->done = true;
                  $this->Loop->del($Socket, Poll::EVENT_WRITE);
               }
            }
         };
         $ReaderA = new class ($Loop, $totalA) {
            private Poll $Loop;
            private int $target;
            public string $got = '';
            public function __construct (Poll $Loop, int $target)
            {
               $this->Loop = $Loop;
               $this->target = $target;
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 16_384);
               if (is_string($chunk) && $chunk !== '') {
                  $this->got .= $chunk;
               }
               if (strlen($this->got) >= $this->target) {
                  $this->Loop->loop = false;
               }
            }
         };
         // ! Mask 3: both EVENT_READ and EVENT_WRITE on $srvA
         $Loop->add($srvA, Poll::EVENT_READ, $WriterA);
         $Loop->add($srvA, Poll::EVENT_WRITE, $WriterA);
         $Loop->add($cliA, Poll::EVENT_READ, $ReaderA);
         $Loop->defer(microtime(true) + 5.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $scanningA = $Loop->edge && $Loop->scanning;
         $Loop->destroy();

         yield assert(
            assertion: $WriterA->done === true
               && strlen($ReaderA->got) === $totalA
               && hash('sha256', $ReaderA->got) === $expectedHashA
               && $WriterA->writeDispatches > 1
               && $scanningA === false,
            description: "(a) Mask-3 writer with 16 KiB SO_SNDBUF completes 2 MiB response — sent={$WriterA->offset}, recv="
               . strlen($ReaderA->got) . ", dispatches={$WriterA->writeDispatches}, scanning=" . var_export($scanningA, true)
         );

         // # (b) Mask-3 writer returning early (relieving / 4 KiB budget per dispatch) completes 256 KiB
         [$srvB, $cliB] = $tcpPair(65_536);
         $Loop = new Poll($Connections);
         $totalB = 262_144;
         $payloadB = str_repeat('B', $totalB);

         $RelievingWriter = new class ($Loop, $payloadB) {
            private Poll $Loop;
            private string $data;
            public int $offset = 0;
            public int $total;
            public int $calls = 0;
            public int $earlyReturns = 0;
            public function __construct (Poll $Loop, string $data)
            {
               $this->Loop = $Loop;
               $this->data = $data;
               $this->total = strlen($data);
            }
            public function reading (mixed $Socket): void
            {
               @fread($Socket, 65_536);
            }
            public function writing (mixed $Socket): void
            {
               $this->calls++;
               // ! Every 3rd dispatch returns immediately without calling fwrite (relieving simulation)
               if ($this->calls % 3 === 0) {
                  $this->earlyReturns++;

                  return;
               }
               $n = @fwrite($Socket, substr($this->data, $this->offset, 4096));
               if (is_int($n) && $n > 0) {
                  $this->offset += $n;
               }
               if ($this->offset >= $this->total) {
                  $this->Loop->del($Socket, Poll::EVENT_WRITE);
               }
            }
         };
         $ReaderB = new class ($Loop, $totalB) {
            private Poll $Loop;
            private int $target;
            public int $bytes = 0;
            public function __construct (Poll $Loop, int $target)
            {
               $this->Loop = $Loop;
               $this->target = $target;
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 65_536);
               if (is_string($chunk)) {
                  $this->bytes += strlen($chunk);
               }
               if ($this->bytes >= $this->target) {
                  $this->Loop->loop = false;
               }
            }
         };
         $Loop->add($srvB, Poll::EVENT_READ, $RelievingWriter);
         $Loop->add($srvB, Poll::EVENT_WRITE, $RelievingWriter);
         $Loop->add($cliB, Poll::EVENT_READ, $ReaderB);
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $RelievingWriter->offset === $totalB
               && $ReaderB->bytes === $totalB
               && $RelievingWriter->earlyReturns >= 20,
            description: "(b) Relieving mask-3 writer completes 256 KiB despite early returns — sent={$RelievingWriter->offset}, recv={$ReaderB->bytes}, earlyReturns={$RelievingWriter->earlyReturns}"
         );

         // # (c) EPOLLOUT after full send-buffer stall + partial peer drain
         [$srvC, $cliC] = $tcpPair(16_384);
         $Loop = new Poll($Connections);
         $chunkC = str_repeat('C', 16_384);
         $prefilled = 0;
         // ! Saturate $srvC send buffer to EAGAIN before entering the loop
         for ($i = 0; $i < 256; $i++) {
            $n = @fwrite($srvC, $chunkC);
            if (is_int($n) && $n > 0) {
               $prefilled += $n;
            }
            else {
               break;
            }
         }
         $extra = str_repeat('D', 32_768);
         $StallWriter = new class ($Loop, $extra) {
            private Poll $Loop;
            private string $tail;
            public int $sent = 0;
            public int $wakes = 0;
            public function __construct (Poll $Loop, string $tail)
            {
               $this->Loop = $Loop;
               $this->tail = $tail;
            }
            public function reading (mixed $Socket): void { @fread($Socket, 65_536); }
            public function writing (mixed $Socket): void
            {
               $this->wakes++;
               $n = @fwrite($Socket, substr($this->tail, $this->sent));
               if (is_int($n) && $n > 0) {
                  $this->sent += $n;
               }
               if ($this->sent >= strlen($this->tail)) {
                  $this->Loop->del($Socket, Poll::EVENT_WRITE);
               }
            }
         };
         $totalC = $prefilled + strlen($extra);
         $DrainReader = new class ($Loop, $totalC) {
            private Poll $Loop;
            private int $target;
            public int $bytes = 0;
            public function __construct (Poll $Loop, int $target)
            {
               $this->Loop = $Loop;
               $this->target = $target;
            }
            public function reading (mixed $Socket): void
            {
               $chunk = @fread($Socket, 16_384);
               if (is_string($chunk)) {
                  $this->bytes += strlen($chunk);
               }
               if ($this->bytes >= $this->target) {
                  $this->Loop->loop = false;
               }
            }
         };
         $Loop->add($srvC, Poll::EVENT_READ, $StallWriter);
         $Loop->add($srvC, Poll::EVENT_WRITE, $StallWriter);
         // ! Delay peer draining slightly so the writer definitely experiences the blocked->writable transition
         $Loop->defer(microtime(true) + 0.02, static function () use ($Loop, $cliC, $DrainReader): void {
            $Loop->add($cliC, Poll::EVENT_READ, $DrainReader);
         });
         $Loop->defer(microtime(true) + 3.0, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $Loop->destroy();

         yield assert(
            assertion: $prefilled > 0
               && $StallWriter->wakes >= 1
               && $StallWriter->sent === strlen($extra)
               && $DrainReader->bytes === $totalC,
            description: "(c) Mask-3 writer wakes on EPOLLOUT after partial drain — prefilled={$prefilled}, wakes={$StallWriter->wakes}, extraSent={$StallWriter->sent}, totalRecv={$DrainReader->bytes}/{$totalC}"
         );
      }
      finally {
         foreach ($Sockets as $Stream) {
            if (is_resource($Stream)) {
               @fclose($Stream);
            }
         }
      }
   }
);
