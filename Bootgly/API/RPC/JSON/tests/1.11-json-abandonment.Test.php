<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\JSON;


use function assert;
use function json_encode;
use Error;
use JsonSerializable;
use Throwable;

use Bootgly\ACI\Events\Abandonment;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\JSON;


/**
 * A method whose caller left — it throws an `Abandonment` — unwinds straight
 * out of `JSON::handle()` and `JSON::execute()`: remaining calls in a batch
 * never start, no `-32603 Internal error` is synthesized, and the `Reporter`
 * is not invoked. The same holds when `Abandonment` is raised during result
 * encoding (`JsonSerializable::jsonSerialize()`).
 */
return new Test(
   description: 'JSON: an Abandonment unwinds out of handle()/execute(), stops a batch and skips the Reporter',
   test: function () {
      $Abandonment = new class ('caller left') extends Error implements Abandonment {};
      $ran = [];
      $reported = [];

      $JSON = new JSON(
         [
            'first' => static function (array $params) use (&$ran): string {
               $ran[] = 'first';

               return 'ok';
            },
            'leave' => static function (array $params) use ($Abandonment, &$ran): never {
               $ran[] = 'leave';

               throw $Abandonment;
            },
            'after' => static function (array $params) use (&$ran): string {
               $ran[] = 'after';

               return 'should-not-run';
            },
            'serialize' => static function (array $params) use ($Abandonment): JsonSerializable {
               return new class ($Abandonment) implements JsonSerializable {
                  private readonly Throwable $Thrown;

                  public function __construct (Throwable $Thrown)
                  {
                     $this->Thrown = $Thrown;
                  }

                  public function jsonSerialize (): mixed
                  {
                     throw $this->Thrown;
                  }
               };
            },
         ],
         Reporter: static function (Throwable $Throwable, array $request, mixed $context) use (&$reported): void {
            $reported[] = $Throwable::class;
         }
      );

      // @ Batch: first runs, second abandons, third never starts
      $caught = null;
      try {
         $JSON->handle(
            '[{"jsonrpc":"2.0","id":1,"method":"first"},{"jsonrpc":"2.0","id":2,"method":"leave"},{"jsonrpc":"2.0","id":3,"method":"after"}]'
         );
      }
      catch (Throwable $Throwable) {
         $caught = $Throwable;
      }
      yield assert(
         assertion: $caught === $Abandonment && $ran === ['first', 'leave'] && $reported === [],
         description: 'A batch stops on Abandonment without starting later calls or calling Reporter: '
            . json_encode([$caught === $Abandonment, $ran, $reported])
      );

      // @ Single request and notification both propagate without reporting
      $ran = [];
      $single = null;
      try {
         $JSON->handle('{"jsonrpc":"2.0","id":4,"method":"leave"}');
      }
      catch (Throwable $Throwable) {
         $single = $Throwable;
      }
      $notify = null;
      try {
         $JSON->handle('{"jsonrpc":"2.0","method":"leave"}');
      }
      catch (Throwable $Throwable) {
         $notify = $Throwable;
      }
      yield assert(
         assertion: $single === $Abandonment && $notify === $Abandonment && $reported === [],
         description: 'Single calls and notifications propagate Abandonment without calling Reporter: '
            . json_encode([$single === $Abandonment, $notify === $Abandonment, $reported])
      );

      // @ Abandonment during JSON serialization propagates too
      $encoded = null;
      try {
         $JSON->handle('{"jsonrpc":"2.0","id":5,"method":"serialize"}');
      }
      catch (Throwable $Throwable) {
         $encoded = $Throwable;
      }
      yield assert(
         assertion: $encoded === $Abandonment && $reported === [],
         description: 'An Abandonment raised during jsonSerialize() propagates without calling Reporter: '
            . json_encode([$encoded === $Abandonment, $reported])
      );

      // @ Abandonment raised by the Reporter itself propagates and stops the batch (F-CS-4)
      $batchRan = [];
      $ThrowingReporterJSON = new JSON(
         [
            'boom' => static function (array $params) use (&$batchRan): never {
               $batchRan[] = 'boom';

               throw new Error('internal boom');
            },
            'second' => static function (array $params) use (&$batchRan): string {
               $batchRan[] = 'second';

               return 'must-not-run';
            },
         ],
         Reporter: static function (Throwable $Throwable) use ($Abandonment): never {
            throw $Abandonment;
         }
      );
      $fromReporter = null;
      try {
         $ThrowingReporterJSON->handle(
            '[{"jsonrpc":"2.0","id":1,"method":"boom"},{"jsonrpc":"2.0","id":2,"method":"second"}]'
         );
      }
      catch (Throwable $Throwable) {
         $fromReporter = $Throwable;
      }
      yield assert(
         assertion: $fromReporter === $Abandonment && $batchRan === ['boom'],
         description: 'An Abandonment raised inside Reporter propagates and prevents later batch calls: '
            . json_encode([$fromReporter === $Abandonment, $batchRan])
      );
   }
);
