<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\UDP_Client_CLI;


use const JSON_THROW_ON_ERROR;
use const SIG_DFL;
use const SIG_IGN;
use const SIGINT;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use function fclose;
use function function_exists;
use function fwrite;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function pcntl_async_signals;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_signal_dispatch;
use function pcntl_waitpid;
use function pcntl_wexitstatus;
use function pcntl_wifexited;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_getpid;
use function stream_get_contents;
use function stream_socket_pair;
use function usleep;
use Generator;
use RuntimeException;

use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\UDP_Client_CLI;


return new Test(
   description: 'UDP_Client_CLI: fork-inherited shutdown hook does not signal parent or self-kill owner under SIG_DFL',
   skip: function_exists('pcntl_fork') === false
      || function_exists('pcntl_signal') === false,
   test: new Assertions(Case: function (): Generator {
      // @ 1) Fork-isolation probe ($owner guard): a forked child exiting 0
      //   must never deliver SIGINT to the parent that instantiated UDP_Client_CLI
      $Sockets = stream_socket_pair(
         STREAM_PF_UNIX,
         STREAM_SOCK_STREAM,
         STREAM_IPPROTO_IP
      );
      if ($Sockets === false) {
         throw new RuntimeException('Could not create the shutdown-hook probe channel.');
      }

      $ProbePID = pcntl_fork();
      if ($ProbePID === -1) {
         fclose($Sockets[0]);
         fclose($Sockets[1]);
         throw new RuntimeException('Could not fork the shutdown-hook probe.');
      }

      if ($ProbePID === 0) {
         fclose($Sockets[0]);
         $signals = 0;
         $status = 0;

         pcntl_async_signals(true);
         pcntl_signal(SIGINT, static function () use (&$signals): void {
            $signals++;
         });

         $Client = new UDP_Client_CLI;
         // ! Register this probe PID in Children so deleting the $owner guard
         //   while keeping `master: false` STILL delivers SIGINT to the parent
         //   when $ChildPID exits — making Probe 1 kill the $owner mutant.
         $probeSelf = posix_getpid();
         $Client->Process->Children->push($probeSelf);
         $ChildPID = pcntl_fork();
         if ($ChildPID === 0) {
            fclose($Sockets[1]);
            exit(0);
         }

         $waited = $ChildPID > 0
            ? pcntl_waitpid($ChildPID, $status)
            : -1;
         usleep(50_000);
         pcntl_signal_dispatch();
         $Client->Process->Children->remove($probeSelf);

         $Client->Process->State->clean();
         $result = [
            'signals' => $signals,
            'waited' => $waited,
            'child' => $ChildPID,
            'exited' => pcntl_wifexited($status),
            'status' => pcntl_wifexited($status)
               ? pcntl_wexitstatus($status)
               : -1,
         ];
         fwrite($Sockets[1], json_encode($result, JSON_THROW_ON_ERROR));
         fclose($Sockets[1]);

         pcntl_signal(SIGINT, SIG_IGN);
         exit(
            $signals === 0
            && $waited === $ChildPID
            && pcntl_wifexited($status)
            && pcntl_wexitstatus($status) === 0
               ? 0
               : 1
         );
      }

      fclose($Sockets[1]);
      $JSON = stream_get_contents($Sockets[0]);
      fclose($Sockets[0]);
      $probeStatus = 0;
      pcntl_waitpid($ProbePID, $probeStatus);
      $result = is_string($JSON)
         ? json_decode($JSON, true)
         : null;

      yield new Assertion(
         description: 'a child exit does not deliver SIGINT through an inherited UDP_Client_CLI shutdown hook',
         fallback: 'The inherited shutdown hook signalled its parent: ' . json_encode($result),
      )
         ->expect(
            pcntl_wifexited($probeStatus)
            && pcntl_wexitstatus($probeStatus) === 0
            && is_array($result)
            && ($result['signals'] ?? -1) === 0
            && ($result['waited'] ?? -1) === ($result['child'] ?? null)
            && ($result['exited'] ?? false) === true
            && ($result['status'] ?? -1) === 0
         )
         ->to->be(true)
         ->assert();

      // @ 2) Owner shutdown probe (`master: false` guard): the owning process
      //   exiting normally under default SIGINT disposition (SIG_DFL) must exit
      //   0 rather than killing itself with signal 2
      $OwnerPID = pcntl_fork();
      if ($OwnerPID === -1) {
         throw new RuntimeException('Could not fork the owner shutdown probe.');
      }

      if ($OwnerPID === 0) {
         pcntl_signal(SIGINT, SIG_DFL);
         $Client = new UDP_Client_CLI;
         $Client->Process->State->clean();
         exit(0);
      }

      $ownerStatus = 0;
      pcntl_waitpid($OwnerPID, $ownerStatus);

      yield new Assertion(
         description: 'owner shutdown with master: false exits cleanly under SIG_DFL instead of dying by SIGINT',
         fallback: 'Owner probe terminated abnormally (signaled='
            . (pcntl_wifsignaled($ownerStatus) ? (string) pcntl_wtermsig($ownerStatus) : 'no')
            . ', exit='
            . (pcntl_wifexited($ownerStatus) ? (string) pcntl_wexitstatus($ownerStatus) : '-1')
            . ')',
      )
         ->expect(
            pcntl_wifexited($ownerStatus)
            && pcntl_wexitstatus($ownerStatus) === 0
            && pcntl_wifsignaled($ownerStatus) === false
         )
         ->to->be(true)
         ->assert();
   })
);
