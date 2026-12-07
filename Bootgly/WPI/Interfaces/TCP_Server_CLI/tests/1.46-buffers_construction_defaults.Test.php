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
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;


/**
 * A `Buffers` token starts empty, in the Transport share unless told
 * otherwise, and stamped with the ledger generation it was built in.
 *
 * Every retention owner builds its token with `new Buffers` — an HTTP/2
 * stream builds two per request — so the defaults are the contract: no Share
 * argument means `Shares::Transport`, and the token's generation stamp is
 * the ledger's `epoch` at construction, also after `Buffers::reset()` opened
 * a newer one. A token built before a reset keeps its old stamp until its
 * next `reserve()` adopts the current generation. Pinned on a private
 * ledger, restored exactly afterwards (1.17 pins the share limits and the
 * reset semantics of a token reserved before it).
 */
return new Test(
   description: 'Buffers: a new token is empty, Transport by default and stamped with the current ledger generation',
   test: new Assertions(Case: function (): Generator {
      // ! Run on a private ledger: save the worker statics, start from zero,
      //   restore them exactly afterwards.
      $Total = new ReflectionProperty(Buffers::class, 'total');
      $Held = new ReflectionProperty(Buffers::class, 'held');
      $Epoch = new ReflectionProperty(Buffers::class, 'epoch');
      $Stamp = new ReflectionProperty(Buffers::class, 'stamp');
      $saved = [
         $Total->getValue(),
         $Held->getValue(),
         $Epoch->getValue(),
         TCP_Server_CLI::$pendingBytes,
         TCP_Server_CLI::$maxWorkerPendingBytes,
      ];
      $Total->setValue(null, 0);
      $Held->setValue(null, [0, 0, 0]);
      $Epoch->setValue(null, $saved[2] + 1);
      TCP_Server_CLI::$pendingBytes = 0;
      TCP_Server_CLI::$maxWorkerPendingBytes = 8_388_608;

      /** @var array<int,Buffers> $Tokens */
      $Tokens = [];

      try {
         // ! A token's state, its stamp read against the live generation
         $Read = static fn (Buffers $Buffers): array => [
            'share' => $Buffers->Share,
            'retained' => $Buffers->retained,
            'stamp' => $Stamp->getValue($Buffers) - $Epoch->getValue(),
         ];

         // # (a) Built in this generation
         $first = $Epoch->getValue();
         $Default = $Tokens[] = new Buffers;
         $Inbound = $Tokens[] = new Buffers(Shares::Inbound);
         $Resident = $Tokens[] = new Buffers(Shares::Resident);

         yield new Assertion(
            description: '(a) no Share argument is Transport; every new token is empty and stamped with the current epoch'
         )
            ->expect(
               [$Read($Default), $Read($Inbound), $Read($Resident), TCP_Server_CLI::$pendingBytes],
               Op::Identical,
               [
                  ['share' => Shares::Transport, 'retained' => 0, 'stamp' => 0],
                  ['share' => Shares::Inbound, 'retained' => 0, 'stamp' => 0],
                  ['share' => Shares::Resident, 'retained' => 0, 'stamp' => 0],
                  0,
               ]
            )
            ->assert();

         // # (b) Built after reset() opened a newer generation
         Buffers::reset();
         $Later = $Tokens[] = new Buffers;
         Buffers::reset();
         $Latest = $Tokens[] = new Buffers;
         $built = [
            'epoch' => $Epoch->getValue() - $first,
            'before' => $Read($Default),
            'later' => $Read($Later),
            'latest' => $Read($Latest),
         ];

         yield new Assertion(
            description: '(b) a token built after reset() carries the epoch of its own construction; an older one keeps its own'
         )
            ->expect($built, Op::Identical, [
               'epoch' => 2,
               'before' => ['share' => Shares::Transport, 'retained' => 0, 'stamp' => -2],
               'later' => ['share' => Shares::Transport, 'retained' => 0, 'stamp' => -1],
               'latest' => ['share' => Shares::Transport, 'retained' => 0, 'stamp' => 0],
            ])
            ->assert();

         // # (c) A reservation adopts the current generation and charges in full
         $charged = [
            $Default->reserve(1_000),
            $Latest->reserve(500),
            TCP_Server_CLI::$pendingBytes,
            $Read($Default),
            $Latest->available,
         ];
         $Default->release();
         $Latest->release();
         $charged[] = TCP_Server_CLI::$pendingBytes;

         yield new Assertion(
            description: '(c) a reservation stamps the current epoch, charges in full and releases exactly'
         )
            ->expect($charged, Op::Identical, [
               true,
               true,
               1_500,
               ['share' => Shares::Transport, 'retained' => 1_000, 'stamp' => 0],
               8_388_608 - 1_000,
               0,
            ])
            ->assert();
      }
      finally {
         foreach ($Tokens as $Token) {
            $Token->release();
         }
         [$total, $held, $epoch, $pending, $budget] = $saved;
         $Total->setValue(null, $total);
         $Held->setValue(null, $held);
         $Epoch->setValue(null, $epoch);
         TCP_Server_CLI::$pendingBytes = $pending;
         TCP_Server_CLI::$maxWorkerPendingBytes = $budget;
      }
   }),
);
