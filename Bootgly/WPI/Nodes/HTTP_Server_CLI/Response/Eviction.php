<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


use function array_slice;
use Error;
use Fiber;
use ReflectionProperty;
use Throwable;

use Bootgly\ACI\Events\Abandonment;


/**
 * Thrown once into deferred work whose request is over — its client left, or
 * the request was cancelled: from the wait it was in, or from its next one
 * (when eviction is enabled via `Response\Configs(deferredEviction: true)` or
 * `Response::defer(..., evict: true)`).
 *
 * It lets the work end by itself. Nobody is left to answer, but whatever its
 * `finally` and `catch` blocks await is still awaited without holding the
 * worker, for `Evictions::$grace` seconds (10 s by default). Past them the
 * Fiber is destroyed, and only its `finally` blocks run.
 *
 * An `Error` implementing `ACI\Events\Abandonment`: work that retries what
 * failed (`catch (RuntimeException)`) does not start again for a client that
 * left, and JSON-RPC / MCP dispatchers stop their batch instead of swallowing
 * it as an internal error.
 */
final class Eviction extends Error implements Abandonment
{
   public function __construct (null|Throwable $Previous = null)
   {
      parent::__construct(
         'The request this work serves is over: its client left, or it was cancelled.',
         0,
         $Previous
      );

      // ! Trim frames from `Fiber::resume()` / `Fiber::throw()` upward so
      //   `zend.exception_ignore_args=0` can never pin the resumed Fiber inside
      //   `Error::$trace` across a `finally` suspension (`FAST_CALL` slot, which
      //   even `gc_collect_cycles()` cannot collect).
      /** @var null|ReflectionProperty $Trace */
      static $Trace = null;
      $Trace ??= new ReflectionProperty(Error::class, 'trace');
      /** @var array<int,array<string,mixed>> $frames */
      $frames = $Trace->getValue($this);

      foreach ($frames as $index => $frame) {
         if (($frame['class'] ?? null) === Fiber::class) {
            $Trace->setValue($this, array_slice($frames, 0, $index));
            break;
         }
      }

      unset($frames, $frame);
   }
}
