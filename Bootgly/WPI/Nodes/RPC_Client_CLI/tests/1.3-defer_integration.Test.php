<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI\tests;


use function assert;
use function fclose;
use function fwrite;
use function json_decode;
use function stream_socket_client;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\WPI\Nodes\RPC_Client_CLI\Tests\Harness;


return new Test(
   description: 'RPC_Client_CLI inside HTTP_Server_CLI::defer(): all call types, multiplex, timeout, eviction, pre-defer & resource guards',
   test: function () {
      Harness::control('/test/reset');

      // # 1. Unary inside defer()
      [$c1, $b1] = Harness::request('GET', '/defer/unary');
      $j1 = json_decode($b1, true);

      yield assert(
         assertion: $c1 === 200
            && ($j1['result'] ?? null) === 42
            && ($j1['code'] ?? null) === Codes::Ok->value,
         description: 'Unary gRPC call succeeds inside HTTP_Server_CLI::defer() on adopted worker reactor'
      );

      // # 2. ServerStream inside defer()
      [$c2, $b2] = Harness::request('GET', '/defer/server-stream');
      $j2 = json_decode($b2, true);

      yield assert(
         assertion: $c2 === 200
            && ($j2['items'] ?? null) === ['srv#1', 'srv#2', 'srv#3', 'srv#4']
            && ($j2['head'] ?? null) === 'server'
            && ($j2['trail'] ?? null) === '4',
         description: 'ServerStream gRPC call succeeds inside HTTP_Server_CLI::defer()'
      );

      // # 3. ClientStream & BidiStream ping-pong inside defer()
      [$cCs, $bCs] = Harness::request('GET', '/defer/client-stream');
      $jCs = json_decode($bCs, true);

      [$c3, $b3] = Harness::request('GET', '/defer/bidi');
      $j3 = json_decode($b3, true);

      yield assert(
         assertion: $cCs === 200
            && ($jCs['count'] ?? null) === 3
            && ($jCs['bytes'] ?? null) === 6
            && ($jCs['trail'] ?? null) === '3'
            && $c3 === 200
            && ($j3['out'] ?? null) === ['pong:one', 'pong:two', 'pong:three']
            && ($j3['eof'] ?? null) === true
            && ($j3['trail'] ?? null) === '3',
         description: 'ClientStream and BidiStream ping-pong gRPC calls succeed inside HTTP_Server_CLI::defer()'
      );

      // # 4. 10 concurrent multiplexed gRPC streams over 1 upstream HTTP/2 connection + per-call timeout inside defer()
      [$c4, $b4] = Harness::request('GET', '/defer/multiplex');
      $j4 = json_decode($b4, true);
      $metrics = Harness::measure();

      [$cTo, $bTo] = Harness::request('GET', '/defer/timeout');
      $jTo = json_decode($bTo, true);

      yield assert(
         assertion: $c4 === 200
            && ($j4['count'] ?? null) === 10
            && ($j4['uniquePorts'] ?? null) === 1
            && ($metrics['batches']['defer-mpx'] ?? 0) === 1
            && $cTo === 200
            && ($jTo['code'] ?? null) === Codes::DeadlineExceeded->value,
         description: '10 multiplexed streams share 1 connection and per-call timeout expires cleanly inside defer()'
      );

      // # 5. LogicException guards: RPC_Client_CLI without Response, HTTP::step()/push()/credit() outside defer & re-entrant step()
      [$c5, $b5] = Harness::request('GET', '/defer/no-response');
      $j5 = json_decode($b5, true);

      [$cG, $bG] = Harness::request('GET', '/defer/http-resource-guards');
      $jG = json_decode($bG, true);

      yield assert(
         assertion: $c5 === 200
            && ($j5['logicException'] ?? null) === true
            && $cG === 200
            && ($jG['outsideStep'] ?? null) === true
            && ($jG['outsidePush'] ?? null) === true
            && ($jG['outsideCredit'] ?? null) === true
            && ($jG['reentrantThrew'] ?? null) === true,
         description: 'defer() guards reject RPC_Client_CLI without Response, outside-defer HTTP::step()/push()/credit(), and re-entrant step()'
      );

      // # 6. Outer HTTP client disconnect mid-flight cancels upstream call(), open(), and pre-defer-constructed clients cleanly
      //      and never throws LogicException when cancel()/close() run inside evicted defer() finally blocks (R1-08)
      $disconnectAndVerify = static function (string $path, string $startedKey, string $cleanedKey): bool {
         Harness::control('/test/reset');
         $Sock = @stream_socket_client('tcp://127.0.0.1:' . Harness::PORT_H2C, $errno, $errstr, 3.0);
         if ($Sock === false) {
            return false;
         }
         @fwrite($Sock, "GET {$path} HTTP/1.1\r\nHost: 127.0.0.1:" . Harness::PORT_H2C . "\r\n\r\n");
         $started = Harness::poll(
            static fn (): array => Harness::measure(),
            static fn (array $m): bool => ($m[$startedKey] ?? 0) >= 1 && ($m['slowStarted'] ?? 0) >= 1,
            timeout: 3.0,
         );
         @fclose($Sock);

         $after = Harness::poll(
            static fn (): array => Harness::measure(),
            static fn (array $m): bool => ($m[$cleanedKey] ?? 0) >= 1 && ($m['slowCancelled'] ?? 0) >= 1,
            timeout: 3.0,
         );

         return ($started['slowStarted'] ?? 0) >= 1
            && ($after[$cleanedKey] ?? 0) >= 1
            && ($after['slowCancelled'] ?? 0) >= 1
            && ($after['slowCompleted'] ?? 0) === 0;
      };

      $evictCallOk = $disconnectAndVerify('/defer/cancel', 'deferCancelStarted', 'deferCancelCleaned');
      $evictOpenOk = $disconnectAndVerify('/defer/evict-open', 'deferEvictOpenStarted', 'deferEvictOpenCleaned');
      $settledCleanOk = (Harness::measure()['deferSettledClean'] ?? 0) >= 1;
      $evictPreOk = $disconnectAndVerify('/defer/constructed-before', 'deferPreStarted', 'deferPreCleaned');

      // Verify server remains healthy and serves follow-up unary call immediately
      [$c6, $b6] = Harness::request('GET', '/defer/unary');
      $j6 = json_decode($b6, true);

      yield assert(
         assertion: $evictCallOk
            && $evictOpenOk
            && $settledCleanOk
            && $evictPreOk
            && $c6 === 200
            && ($j6['result'] ?? null) === 42,
         description: 'Outer disconnect cancels call(), open(), and pre-defer clients cleanly with safe finally cancel()/close()'
      );
   }
);
