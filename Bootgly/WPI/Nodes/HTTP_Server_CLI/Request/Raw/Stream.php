<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw;


use const E_USER_WARNING;
use function trigger_error;
use LogicException;

use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Reader;


/**
 * Streamed HTTP/2 request body specialization.
 *
 * Keeps magic `__get()` strictly off the hot base `Request\Raw\Body` class
 * so PHP 8.6 Tracing JIT never pays `ce->__get != NULL` property-fetch guards
 * on buffered HTTP/1.1 or HTTP/2 requests, while trapping `$Request->Body->raw`
 * reads on opt-in streamed HTTP/2 routes (even after `Body::close()`).
 */
final class Stream extends Body
{
   public function __construct ()
   {
      parent::$specialized++;
   }

   public function __clone ()
   {
      parent::$specialized++;
   }

   public function __destruct ()
   {
      if (parent::$specialized > 0) {
         parent::$specialized--;
      }
   }

   /**
    * Trap reads of `$raw` while a streamed HTTP/2 `Reader` is attached.
    */
   public function __get (string $name): mixed
   {
      if ($name === 'raw') {
         if ($this->streamed) {
            throw new LogicException(
               'Cannot read Request\Raw\Body::$raw on a streamed HTTP/2 request; use $Request->Body->read() inside Response::defer().'
            );
         }

         return '';
      }

      trigger_error(
         'Undefined property: ' . static::class . "::\${$name}",
         E_USER_WARNING
      );

      return null;
   }

   /**
    * Attach an active streamed HTTP/2 request body reader and arm the `$raw`
    * read trap via `unset($this->raw)`.
    *
    * @internal
    */
   public function attach (Reader $Reader): void
   {
      parent::attach($Reader);
      unset($this->raw); // @phpstan-ignore unset.possiblyHookedProperty
   }

   /**
    * Share this Stream's active reader with a captured deferred snapshot Body
    * and arm its `$raw` read trap.
    *
    * @internal
    */
   public function share (Body $Target): void
   {
      parent::share($Target);
      if ($Target instanceof self) {
         unset($Target->raw); // @phpstan-ignore unset.possiblyHookedProperty
      }
   }
}
