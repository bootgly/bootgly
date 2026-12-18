<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * `Response::sleep()` over HTTP/2: ten streams of one connection each defer
 * work that sleeps 0.3 s, and a synchronous stream sent after them. The
 * sleepers share the worker's timers instead of holding it — the synchronous
 * stream ends first, and the ten end together about 0.3 s later instead of
 * one after the other (3 s). A sleeping stream's deferral budget still
 * runs: past it, the stream answers 503.
 */
return new Test(
   description: 'HTTP/2: deferred work sleeping on one connection is multiplexed — a later stream ends first, ten sleepers end together, and a budget cuts a sleep',
   test: new Assertions(Case: function (): Generator {
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
      $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
      $HPACK = new HPACK(4096);

      // @ One write: ten sleeping streams, then one synchronous stream
      $sleepers = range(1, 19, 2);
      $sync = 21;
      $frames = '';
      foreach ($sleepers as $stream) {
         $frames .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $stream, HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'http'],
            [':path', '/sleep/deferred'],
            [':authority', 'localhost:8085']
         ]));
      }
      $frames .= Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, $sync, HPACK::encode([
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/sleep/ping'],
         [':authority', 'localhost:8085']
      ]));
      $started = microtime(true);
      $Client->send($frames);

      // @@ Until every stream ends
      $streams = [...$sleepers, $sync];
      $status = [];
      $data = array_fill_keys($streams, '');
      $ended = [];
      $at = [];
      $deadline = microtime(true) + 5.0;
      while (count($ended) < count($streams) && microtime(true) < $deadline) {
         $frame = $Client->frame($deadline - microtime(true));
         if ($frame === null) {
            break;
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
               if ($name === ':status') {
                  $status[$frame['stream']] = $value;
               }
            }
         }
         else if ($frame['type'] === HTTP2::FRAME_DATA && isSet($data[$frame['stream']])) {
            $data[$frame['stream']] .= $frame['payload'];
         }
         if (isSet($data[$frame['stream']]) && ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $ended[] = $frame['stream'];
            $at[$frame['stream']] = microtime(true) - $started;
         }
      }
      $Client->close();

      $slept = array_intersect_key($data, array_flip($sleepers));
      $sleptAt = array_intersect_key($at, array_flip($sleepers));
      yield assert(
         assertion: count($ended) === 11
            && $ended[0] === $sync
            && ($status[$sync] ?? null) === '200'
            && $data[$sync] === 'method=GET;uri=/sleep/ping;protocol=HTTP/2;body=',
         description: 'the synchronous stream sent after ten sleepers is answered first — observed: '
            . json_encode(['ended' => $ended, 'sync' => $data[$sync]])
      );
      yield assert(
         assertion: array_unique($slept) === [1 => 'slept']
            && count(array_filter($status, static fn (string $code): bool => $code === '200')) === 11
            && $sleptAt !== []
            && min($sleptAt) >= 0.3
            && max($sleptAt) < 1.5,
         description: 'the ten sleepers each answer "slept" after 0.3 s, together, not one after another — observed: '
            . json_encode(['first' => $sleptAt === [] ? null : round(min($sleptAt), 3), 'last' => $sleptAt === [] ? null : round(max($sleptAt), 3)])
      );

      // @ A 5 s sleep under a 0.3 s deferral budget
      $Client = new Client;
      $Client->preface();
      $Client->expect(HTTP2::FRAME_SETTINGS, 5.0);
      $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0));
      $HPACK = new HPACK(4096);
      $started = microtime(true);
      $Client->send(Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, HPACK::encode([
         [':method', 'GET'],
         [':scheme', 'http'],
         [':path', '/sleep/budget'],
         [':authority', 'localhost:8085']
      ])));
      $budgetStatus = null;
      $budgetAt = null;
      $deadline = microtime(true) + 5.0;
      while ($budgetAt === null && microtime(true) < $deadline) {
         $frame = $Client->frame($deadline - microtime(true));
         if ($frame === null) {
            break;
         }
         if ($frame['stream'] !== 1) {
            continue;
         }
         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            foreach ($HPACK->decode($frame['payload'], PHP_INT_MAX) ?? [] as [$name, $value]) {
               if ($name === ':status') {
                  $budgetStatus = $value;
               }
            }
         }
         if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
            $budgetAt = microtime(true) - $started;
         }
      }
      $Client->close();
      yield assert(
         assertion: $budgetStatus === '503' && $budgetAt !== null && $budgetAt >= 0.3 && $budgetAt < 1.5,
         description: 'a stream sleeping 5 s under a 0.3 s budget answers 503 near the budget — observed: '
            . json_encode(['status' => $budgetStatus, 'at' => $budgetAt === null ? null : round($budgetAt, 3)])
      );
   })
);
