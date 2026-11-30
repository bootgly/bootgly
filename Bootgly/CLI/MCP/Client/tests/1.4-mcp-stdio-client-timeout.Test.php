<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\CLI\MCP\Client;


use const PHP_BINARY;
use const SIGALRM;
use function assert;
use function file_get_contents;
use function function_exists;
use function json_decode;
use function json_encode;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function restore_error_handler;
use function set_error_handler;
use Throwable;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\MCP_Client;
use Bootgly\API\RPC\MCP_Client\Failure;
use Bootgly\API\RPC\MCP_Client\Failure\Kinds;
use Bootgly\CLI\MCP\Client;


/**
 * A request past its deadline fails with `Timeout`, and the server is told:
 * `notifications/cancelled` naming the request, in both eras. Its late
 * answer is dropped — the next request gets its own answer, never the
 * late one. A signal that cuts the wait short is not a failure: the
 * client waits again.
 */
return new Test(
   description: 'CLI\MCP\Client: timeout, cancellation and the late answer',
   test: function () {
      // !
      $child = __DIR__ . '/child.php';

      // @@
      foreach (['legacy', 'stateless'] as $era) {
         // ! An argv of its own: no era cached by another case, so the ids are known
         $Transport = new Client([PHP_BINARY, $child, $era, 'timeout'], timeout: 1);
         $Client = new MCP_Client($Transport, 'App', '1');
         $Client->call('echo');

         // @ Past the deadline
         $Failure = null;
         try {
            $Client->call('slow', ['ms' => 1300]);
         }
         catch (Throwable $Throwable) {
            $Failure = $Throwable;
         }
         yield assert(
            assertion: $Failure instanceof Failure && $Failure->kind === Kinds::Timeout,
            description: "{$era}: a request past its deadline is a Timeout failure"
         );

         // @ The next request: its own answer; the server got the cancellation
         $result = $Client->call('cancels');
         $cancels = json_decode($result['content'][0]['text'] ?? 'null', true);
         yield assert(
            assertion: $cancels === [$era === 'legacy' ? 4 : 3],
            description: "{$era}: notifications/cancelled named the request, the late answer was dropped (got " . json_encode($result) . ')'
         );
         $Client->close();
      }

      // @ A signal mid-wait (EINTR): the client waits again, the answer arrives —
      //   also under an application error handler that swallows every warning,
      //   with a signal handler that raises one of its own
      if (function_exists('pcntl_alarm')) {
         foreach (['plain', 'noisy'] as $mode) {
            $async = pcntl_async_signals(true);
            $previous = pcntl_signal_get_handler(SIGALRM);
            $signals = 0;
            pcntl_signal(SIGALRM, function () use (&$signals, $mode) {
               $signals++;
               if ($mode === 'noisy') {
                  @file_get_contents('/nonexistent/' . $signals);
               }
            });
            if ($mode === 'noisy') {
               set_error_handler(static fn (): bool => true);
            }
            $answer = null;
            $Client = new MCP_Client(new Client([PHP_BINARY, $child, 'legacy', "signal-{$mode}"], timeout: 5), 'App', '1');
            try {
               $Client->call('echo');
               pcntl_alarm(1);
               $result = $Client->call('slow', ['ms' => 1500]);
               $answer = $result['isError'] ?? false;
            }
            catch (Throwable $Throwable) {
               $answer = $Throwable->getMessage();
            }
            finally {
               pcntl_alarm(0);
               if ($mode === 'noisy') {
                  restore_error_handler();
               }
               pcntl_signal(SIGALRM, $previous);
               pcntl_async_signals($async);
               $Client->close();
            }
            yield assert(
               assertion: $signals === 1 && $answer === false,
               description: "{$mode}: a signal mid-wait is waited through, the answer arrives (" . json_encode([$signals, $answer]) . ')'
            );
         }
      }
   }
);
