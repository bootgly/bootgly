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
use Bootgly\WPI\Nodes\WS_Server_CLI\tests\E2E\Client;
use Io\Poll\Context;

require_once __DIR__ . '/Client.php';


/**
 * Edge-triggered WebSocket frame burst > 64 KiB (`OL-POLL-1` Phase 2):
 *
 * Ten masked text frames of 10 KiB each (~100 KiB > `Packages::READ` 64 KiB)
 * written in a single burst followed by client silence (socket kept open).
 * Every frame must be decoded and echoed intact by the live server.
 */
return new Test(
   description: 'It should echo a >64 KiB burst of WebSocket frames in full without stalling under edge-triggered Poll',
   test: new Assertions(Case: function (): Generator {
      // ? BOOTGLY_REQUIRE_IO_POLL=1 must never fall back to Select silently
      //   (the server picks `Poll` exactly when this PHP has `Io\Poll`)
      if (class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') === '1') {
         yield new Assertion(
            description: 'Io\\Poll is available where BOOTGLY_REQUIRE_IO_POLL=1 asks for it',
            fallback: 'BOOTGLY_REQUIRE_IO_POLL=1 asks for Io\\Poll (PHP 8.6+), but this PHP has none: the server runs Select',
         )
            ->expect(false)
            ->to->be(true)
            ->assert();

         return;
      }

      $Socket = Client::open();
      yield new Assertion(description: 'WebSocket handshake established')
         ->expect($Socket !== false)
         ->to->be(true)
         ->assert();
      if ($Socket === false) {
         return;
      }

      try {
         // @ Build 10 distinct 10 KiB frames (> 100 KiB total > 64 KiB Packages::READ)
         $count = 10;
         $expected = [];
         $wire = '';
         for ($i = 0; $i < $count; $i++) {
            $tag = sprintf('frame-%02d:', $i);
            $payload = $tag . str_repeat(chr(65 + $i), 10_240 - strlen($tag));
            $expected[] = $payload;
            $wire .= Client::mask(0x1, $payload, false, true);
         }

         // @ Write the entire > 100 KiB burst at once, then send NOTHING else
         $offset = 0;
         $total = strlen($wire);
         $deadline = microtime(true) + 3.0;
         while ($offset < $total && microtime(true) < $deadline) {
            $n = @fwrite($Socket, substr($wire, $offset));
            if ($n === false) {
               break;
            }
            if ($n > 0) {
               $offset += $n;
               continue;
            }
            usleep(1_000);
         }

         // @ Read all 10 echo + 10 broadcast replies? Note autoboot handler broadcasts to lobby
         //   (which excludes sender) and returns "echo: {$payload}" to sender — 10 replies total.
         $received = [];
         for ($i = 0; $i < $count; $i++) {
            $msg = Client::message($Socket, 3.0);
            if ($msg === null || $msg['close']) {
               break;
            }
            $received[] = $msg['payload'];
         }

         $matches = 0;
         foreach ($expected as $idx => $payload) {
            if (($received[$idx] ?? null) === "echo: {$payload}") {
               $matches++;
            }
         }

         yield new Assertion(description: 'all 10 frames (>100 KiB burst) are echoed whole and in order')
            ->expect([$offset === $total, count($received), $matches])
            ->to->be([true, $count, $count])
            ->assert();
      }
      finally {
         fclose($Socket);
      }
   })
);
