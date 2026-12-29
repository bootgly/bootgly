<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\Tests\HTTP;


use const AF_INET;
use const SIGKILL;
use const SO_REUSEADDR;
use const SOCK_STREAM;
use const SOL_SOCKET;
use const SOL_TCP;
use function array_shift;
use function assert;
use function class_exists;
use function count;
use function gc_collect_cycles;
use function hexdec;
use function microtime;
use function pcntl_fork;
use function pcntl_waitpid;
use function posix_kill;
use function socket_accept;
use function socket_bind;
use function socket_close;
use function socket_create;
use function socket_getsockname;
use function socket_listen;
use function socket_read;
use function socket_set_nonblock;
use function socket_set_option;
use function socket_write;
use function str_contains;
use function strpos;
use function substr;
use function usleep;
use Fiber;
use Generator;
use InvalidArgumentException;
use LogicException;

use Bootgly\ACI\Events\Delay;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Events as RequestEvents;
use Bootgly\WPI\Nodes\HTTP_Client_CLI\Request\Response as ClientResponse;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response\Resources\HTTP;
use Io\Poll\Context;


return new Test(
   description: 'Resources\HTTP streams $Sink/$Source on caller Fiber, enforces HTTP::cancel() ownership, propagates $idleTimeout and tears down cleanly when cancelled inside $Sink',
   test: function () {
      $Loops = class_exists(Context::class) ? [Select::class, Poll::class] : [Select::class];

      foreach ($Loops as $Loop) {
         $loopName = $Loop === Poll::class ? 'Poll' : 'Select';

         $L = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
         socket_set_option($L, SOL_SOCKET, SO_REUSEADDR, 1);
         socket_bind($L, '127.0.0.1', 0);
         socket_listen($L, 16);
         socket_getsockname($L, $addr, $port);

         $pid = pcntl_fork();
         if ($pid === 0) {
            socket_set_nonblock($L);
            $peers = [];
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline) {
               $p = @socket_accept($L);
               if ($p !== false) {
                  socket_set_nonblock($p);
                  $peers[] = ['sock' => $p, 'buf' => '', 'done' => false];
               }
               foreach ($peers as &$peer) {
                  if ($peer['done']) {
                     continue;
                  }
                  $c = @socket_read($peer['sock'], 8192);
                  if ($c !== false && $c !== '') {
                     $peer['buf'] .= $c;
                     if (str_contains($peer['buf'], 'POST /stream ') && str_contains($peer['buf'], "0\r\n\r\n")) {
                        // Decode chunked body to prove $Source payload actually arrived
                        $sep = strpos($peer['buf'], "\r\n\r\n");
                        $rest = $sep === false ? '' : substr($peer['buf'], $sep + 4);
                        $decoded = '';
                        $off = 0;
                        while (true) {
                           $EOL = strpos($rest, "\r\n", $off);
                           if ($EOL === false) {
                              break;
                           }
                           $sz = (int) hexdec(substr($rest, $off, $EOL - $off));
                           $off = $EOL + 2;
                           if ($sz === 0) {
                              break;
                           }
                           $decoded .= substr($rest, $off, $sz);
                           $off += $sz + 2;
                        }
                        $tag = $decoded === 'hello world' ? 'matched' : 'mismatch';
                        @socket_write(
                           $peer['sock'],
                           "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nX-Body: {$tag}\r\nConnection: close\r\n\r\n"
                           . "5\r\nalpha\r\n4\r\nbeta\r\n0\r\nX-End: done\r\n\r\n"
                        );
                        @socket_close($peer['sock']);
                        $peer['done'] = true;
                     }
                     else if (str_contains($peer['buf'], 'GET /cancel-me ') && str_contains($peer['buf'], "\r\n\r\n")) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n5\r\nfirst\r\n");
                        $peer['done'] = true; // Leave socket open until client cancels
                     }
                     else if (str_contains($peer['buf'], 'GET /idle-stall ') && str_contains($peer['buf'], "\r\n\r\n")) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n3\r\none\r\n");
                        $peer['done'] = true; // Leave open to trip idleTimeout
                     }
                     else if (str_contains($peer['buf'], 'GET /suspend-sink ') && str_contains($peer['buf'], "\r\n\r\n")) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n4\r\nhold\r\n");
                        $peer['done'] = true; // Leave open while Fiber suspends in $Sink
                     }
                     else if (str_contains($peer['buf'], 'GET /fast ') && str_contains($peer['buf'], "\r\n\r\n")) {
                        @socket_write($peer['sock'], "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                        @socket_close($peer['sock']);
                        $peer['done'] = true;
                     }
                  }
               }
               unset($peer);
               usleep(5000);
            }
            foreach ($peers as $peer) {
               @socket_close($peer['sock']);
            }
            @socket_close($L);
            exit(0);
         }
         socket_close($L);

         $Host = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         if ($Loop === Poll::class) {
            $Connections = $Host->Connections;
            $Host->react(new Poll($Connections));
         }
         $Event = $Host->Event;
         $OldEvent = isSet(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
         TCP_Server_CLI::$Event = $Event;

         $sinkSameFiber = true;
         $sourceSameFiber = true;
         $streamBody = '';
         $sourceEchoed = false;
         $trailers = [];
         $activeCancelTrue = false;
         $settledCancelFalse = false;
         $cancelStatus = '';
         $idleTimedOut = false;
         $outsideCancelThrew = false;
         $outsideOnThrew = false;
         $outsideForgetThrew = false;
         $forgetRemovedKey = false;
         $reentrantOnBlocked = false;
         $badCtorIdleThrew = false;
         $genBodyOk = false;
         $ctorIdleOk = false;
         $fastOk = false;

         $HTTP = null;
         $Fiber = null;
         $Fiber = new Fiber(static function () use (
            $port, $Event, &$HTTP, &$Fiber, &$sinkSameFiber, &$sourceSameFiber, &$streamBody,
            &$sourceEchoed, &$trailers, &$activeCancelTrue, &$settledCancelFalse, &$cancelStatus,
            &$idleTimedOut, &$fastOk, &$genBodyOk, &$ctorIdleOk, &$forgetRemovedKey,
            &$reentrantOnBlocked, &$badCtorIdleThrew
         ): void {
            Fiber::suspend();
            try {
               $HTTP = new HTTP(host: '127.0.0.1', port: $port, pool: ['max' => 4], enableHTTP2: false);
               $HTTP->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));

               // 1. Request\Events::Receive + Send + trailers + server verification of streamed body
               $parts = ['hello ', 'world'];
               $HTTP->Client->idleTimeout = 2.0;
               $R = $HTTP
                  ->on(RequestEvents::Receive, static function (string $chunk, ClientResponse $Resp) use (&$Fiber, &$sinkSameFiber, &$streamBody): void {
                     if (Fiber::getCurrent() !== $Fiber) {
                        $sinkSameFiber = false;
                     }
                     $streamBody .= $chunk;
                  }, key: 'duplex')
                  ->on(RequestEvents::Send, static function () use (&$Fiber, &$sourceSameFiber, &$parts): null|string {
                     if (Fiber::getCurrent() !== $Fiber) {
                        $sourceSameFiber = false;
                     }
                     return array_shift($parts);
                  }, key: 'duplex')
                  ->request('POST', '/stream', key: 'duplex');
               $HTTP->forget(key: 'duplex');
               // M16c: verify HTTP::forget(key: 'duplex') actually removed the key
               try {
                  $HTTP->request('GET', '/fast', key: 'duplex');
               }
               catch (InvalidArgumentException) {
                  $forgetRemovedKey = true;
               }
               $HTTP->Client->idleTimeout = 0;
               $sourceEchoed = $R->Header->get('X-Body') === 'matched';
               $trailers = $R->trailers;

               // 1b. SEC-2: re-entrant HTTP::on()/forget() inside Receive throws LogicException without leaking
               $reentOn = false;
               $reentForget = false;
               $HTTP->on(RequestEvents::Receive, static function () use ($HTTP, &$reentOn, &$reentForget): void {
                  try {
                     $HTTP->on(RequestEvents::Receive, static function (): void {});
                  }
                  catch (LogicException) {
                     $reentOn = true;
                  }
                  try {
                     $HTTP->forget();
                  }
                  catch (LogicException) {
                     $reentForget = true;
                  }
               })->request('GET', '/fast');
               $RAfterReent = $HTTP->request('GET', '/fast');
               $reentrantOnBlocked = $reentOn && $reentForget && $RAfterReent->Body->raw === 'ok';

               // Invalid constructor idleTimeout throws InvalidArgumentException
               try {
                  new HTTP(host: '127.0.0.1', port: $port, idleTimeout: -1);
               }
               catch (InvalidArgumentException) {
                  $badCtorIdleThrew = true;
               }

               // 2. Active HTTP::cancel() directly on the owning deferred Fiber (inside Receive)
               $RCancel = $HTTP
                  ->on(RequestEvents::Receive, static function (string $chunk, ClientResponse $Resp) use ($HTTP, &$activeCancelTrue): void {
                     $activeCancelTrue = $HTTP->cancel($Resp);
                  })
                  ->request('GET', '/cancel-me');
               $cancelStatus = $RCancel->status;
               $settledCancelFalse = $HTTP->cancel($RCancel) === false;

               // 3. $idleTimeout enforced via constructor argument AND embedded client property
               $HTTPIdle = new HTTP(host: '127.0.0.1', port: $port, pool: ['max' => 2], enableHTTP2: false, idleTimeout: 0.15);
               $HTTPIdle->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
               $RIdle = $HTTPIdle->on(RequestEvents::Receive, static function (): void {})->request('GET', '/idle-stall');
               $ctorIdleOk = $HTTPIdle->Client->idleTimeout === 0.15;
               $idleTimedOut = $RIdle->code === 0 && $RIdle->status === 'Timeout';

               // 3b. Generator $body upload via HTTP::request()
               $RGen = $HTTP->request('POST', '/stream', body: (static function (): Generator {
                  yield 'hello ';
                  yield 'world';
               })());
               $genBodyOk = $RGen->code === 200 && $RGen->Header->get('X-Body') === 'matched';

               // 4. Subsequent normal call still works cleanly
               $RFast = $HTTP->request('GET', '/fast');
               $fastOk = $RFast->code === 200 && $RFast->Body->raw === 'ok';
            }
            finally {
               $Event->destroy();
            }
         });

         $Token = Cancellation::open($Fiber);
         try {
            $Fiber->start();
            $Event->schedule($Fiber);
            $Event->loop();

            // 5. Ownership check: HTTP::cancel()/on()/forget() outside deferred Fiber throw LogicException
            if ($HTTP !== null) {
               try {
                  $HTTP->cancel(new ClientResponse);
               }
               catch (LogicException) {
                  $outsideCancelThrew = true;
               }
               try {
                  $HTTP->on(RequestEvents::Receive, static function (): void {});
               }
               catch (LogicException) {
                  $outsideOnThrew = true;
               }
               try {
                  $HTTP->forget();
               }
               catch (LogicException) {
                  $outsideForgetThrew = true;
               }
            }
         }
         finally {
            $Token->finish();
         }

         // 6. Generation Cancellation while deferred Fiber is suspended inside $Sink tears down sockets & notifier cleanly (no LogicException leak!)
         $Host2 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
         if ($Loop === Poll::class) {
            $Connections2 = $Host2->Connections;
            $Host2->react(new Poll($Connections2));
         }
         $Event2 = $Host2->Event;
         TCP_Server_CLI::$Event = $Event2;

         $HTTP2 = new HTTP(host: '127.0.0.1', port: $port, pool: ['max' => 2], enableHTTP2: false);
         $HTTP2->schedule(static fn (Readiness $R): mixed => Fiber::suspend($R));
         $connsBeforeCancel = -1;
         $connsAfterCancel = -1;
         $poolAfterCancel = -1;
         $wasSuspendedBeforeCancel = false;
         $reusedAfterCancelOk = false;
         $reentrancyIntactAfterGC = false;
         $batchingIntactAfterGC = false;

         $Fiber2 = new Fiber(static function () use ($HTTP2, &$connsBeforeCancel): void {
            Fiber::suspend();
            $HTTP2->on(RequestEvents::Receive, static function () use ($HTTP2, &$connsBeforeCancel): void {
               $connsBeforeCancel = count($HTTP2->Client->Connections->Connections);
               // Suspend on Delay so the Fiber genuinely stays parked inside Receive ($streaming === 1)
               Fiber::suspend(new Delay(5.0));
            })->request('GET', '/suspend-sink');
         });

         $Token2 = Cancellation::open($Fiber2);
         try {
            $Fiber2->start();
            $Event2->schedule($Fiber2);
            $pollCancel = null;
            $pollCancel = static function () use (
               $Event2, $Token2, $HTTP2, $Fiber2, &$connsBeforeCancel, &$connsAfterCancel,
               &$poolAfterCancel, &$wasSuspendedBeforeCancel, &$pollCancel
            ): void {
               if ($connsBeforeCancel <= 0) {
                  $Event2->defer(microtime(true) + 0.01, $pollCancel);
                  return;
               }
               $wasSuspendedBeforeCancel = $Fiber2->isSuspended();
               $Token2->cancel();
               $connsAfterCancel = count($HTTP2->Client->Connections->Connections);
               $poolAfterCancel = $HTTP2->Client->Pool->created;
               $Event2->destroy();
            };
            $Event2->defer(microtime(true) + 0.01, $pollCancel);
            $Event2->loop();
            $Token2->finish();

            // Attach carried $HTTP2 onto a fresh reactor and run $Fiber3; force GC unwind of
            // evicted $Fiber2 while $Fiber3 is in batch() so epoch guards preserve BOTH $batching and $streaming!
            $Host3 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections3 = $Host3->Connections;
               $Host3->react(new Poll($Connections3));
            }
            $Event3 = $Host3->Event;
            TCP_Server_CLI::$Event = $Event3;
            $HTTP2->Client->react($Event3);

            $Token3 = null;
            $Fiber3 = new Fiber(static function () use (
               $HTTP2, $Event3, &$Fiber2, &$Token2, &$pollCancel, &$Event2, &$Host2,
               &$Token3, &$batchingIntactAfterGC, &$reusedAfterCancelOk, &$reentrancyIntactAfterGC
            ): void {
               Fiber::suspend();
               try {
                  // Start batch BEFORE collecting evicted $Fiber2; if GC unwind clears $batching,
                  // request() would drain immediately instead of staying pending until drain()!
                  $HTTP2->batch();
                  $Fiber2 = null;
                  $Token2 = null;
                  $pollCancel = null;
                  $Event2 = null;
                  $Host2 = null;
                  gc_collect_cycles();
                  $R3b = $HTTP2->request('GET', '/fast');
                  $pendingBeforeDrain = $R3b->code === 0;
                  $HTTP2->drain();
                  $batchingIntactAfterGC = $pendingBeforeDrain && $R3b->code === 200 && $R3b->Body->raw === 'ok';

                  $streamOk = false;
                  $R3s = $HTTP2->on(RequestEvents::Receive, static function (string $c) use (
                     $HTTP2, &$reentrancyIntactAfterGC, &$streamOk
                  ): void {
                     if ($c === 'ok') {
                        $streamOk = true;
                     }
                     $reqBlocked = false;
                     try {
                        $HTTP2->request('GET', '/fast');
                     }
                     catch (LogicException $E) {
                        $reqBlocked = str_contains($E->getMessage(), 're-enter');
                     }
                     $batchBlocked = false;
                     try {
                        $HTTP2->batch();
                     }
                     catch (LogicException $E) {
                        $batchBlocked = str_contains($E->getMessage(), 're-enter');
                     }
                     $reentrancyIntactAfterGC = $reqBlocked && $batchBlocked;
                  })->request('GET', '/fast');
                  $R3 = $HTTP2->request('GET', '/fast');
                  $reusedAfterCancelOk = $streamOk && $R3s->code === 200 && $R3->code === 200 && $R3->Body->raw === 'ok';
               }
               finally {
                  $Token3?->finish();
                  $Event3->destroy();
               }
            });
            $Token3 = Cancellation::open($Fiber3);
            $Fiber3->start();
            $Event3->schedule($Fiber3);
            $Event3->defer(microtime(true) + 1.0, static function () use ($Token3, $Event3): void {
               $Token3->finish();
               $Event3->destroy();
            });
            $Event3->loop();

            // Also pin $Source finally $streamingEpoch guard (HTTP_Client_CLI.php:4315):
            // evict a Fiber suspended inside $Source, force GC unwind, then confirm re-entrancy stays intact!
            $Host4 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections4 = $Host4->Connections;
               $Host4->react(new Poll($Connections4));
            }
            $Event4 = $Host4->Event;
            TCP_Server_CLI::$Event = $Event4;
            $HTTP2->Client->react($Event4);
            $srcEntered = false;
            $Fiber4 = new Fiber(static function () use ($HTTP2, &$srcEntered): void {
               Fiber::suspend();
               $HTTP2->on(RequestEvents::Send, static function () use (&$srcEntered): null {
                  $srcEntered = true;
                  Fiber::suspend(new Delay(5.0));
                  return null;
               })->request('POST', '/echo');
            });
            $Token4 = Cancellation::open($Fiber4);
            $Fiber4->start();
            $Event4->schedule($Fiber4);
            $pollSrcCancel = null;
            $pollSrcCancel = static function () use ($Event4, $Token4, &$srcEntered, &$pollSrcCancel): void {
               if ($srcEntered === false) {
                  $Event4->defer(microtime(true) + 0.01, $pollSrcCancel);
                  return;
               }
               $Token4->cancel();
               $Event4->destroy();
            };
            $Event4->defer(microtime(true) + 0.01, $pollSrcCancel);
            $Event4->loop();
            $Token4->finish();

            $Host5 = new TCP_Client_CLI(TCP_Client_CLI::MODE_TEST);
            if ($Loop === Poll::class) {
               $Connections5 = $Host5->Connections;
               $Host5->react(new Poll($Connections5));
            }
            $Event5 = $Host5->Event;
            TCP_Server_CLI::$Event = $Event5;
            $HTTP2->Client->react($Event5);
            $srcReentrancyIntact = false;
            $Token5 = null;
            $Fiber5 = new Fiber(static function () use (
               $HTTP2, $Event5, &$Fiber4, &$Token4, &$pollSrcCancel, &$Event4, &$Host4,
               &$Token5, &$srcReentrancyIntact
            ): void {
               Fiber::suspend();
               try {
                  $Fiber4 = null;
                  $Token4 = null;
                  $pollSrcCancel = null;
                  $Event4 = null;
                  $Host4 = null;
                  gc_collect_cycles();
                  $HTTP2->on(RequestEvents::Receive, static function () use ($HTTP2, &$srcReentrancyIntact): void {
                     try {
                        $HTTP2->batch();
                     }
                     catch (LogicException $E) {
                        $srcReentrancyIntact = str_contains($E->getMessage(), 're-enter');
                     }
                  })->request('GET', '/fast');
               }
               finally {
                  $Token5?->finish();
                  $Event5->destroy();
               }
            });
            $Token5 = Cancellation::open($Fiber5);
            $Fiber5->start();
            $Event5->schedule($Fiber5);
            $Event5->defer(microtime(true) + 1.0, static function () use ($Token5, $Event5): void {
               $Token5->finish();
               $Event5->destroy();
            });
            $Event5->loop();
            $HTTP2->Client->abort();
         }
         finally {
            if ($OldEvent !== null) {
               TCP_Server_CLI::$Event = $OldEvent;
            }
            posix_kill($pid, SIGKILL);
            pcntl_waitpid($pid, $st);
         }

         yield assert(
            assertion: $sinkSameFiber
               && $sourceSameFiber
               && $sourceEchoed
               && $streamBody === 'alphabeta'
               && $trailers === ['x-end' => 'done']
               && $activeCancelTrue
               && $cancelStatus === 'Cancelled'
               && $settledCancelFalse
               && $outsideCancelThrew
               && $outsideOnThrew
               && $outsideForgetThrew
               && $forgetRemovedKey
               && $reentrantOnBlocked
               && $badCtorIdleThrew
               && $ctorIdleOk
               && $genBodyOk
               && $idleTimedOut
               && $fastOk
               && $wasSuspendedBeforeCancel
               && $connsBeforeCancel === 1
               && $connsAfterCancel === 0
               && $poolAfterCancel === 0
               && $batchingIntactAfterGC
               && $reentrancyIntactAfterGC
               && $srcReentrancyIntact
               && $reusedAfterCancelOk,
            description: "Resources\\HTTP ({$loopName}): \$Sink/\$Source, active HTTP::cancel() ownership, \$idleTimeout, suspended-\$Sink/\$Source Cancellation teardown and post-GC carried reuse/re-entrancy all pass"
         );
      }
   }
);
