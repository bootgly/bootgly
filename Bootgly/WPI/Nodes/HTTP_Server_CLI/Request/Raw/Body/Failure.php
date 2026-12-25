<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body;


use Exception;
use Fiber;
use ReflectionProperty;
use RuntimeException;
use Throwable;


/**
 * Typed failure thrown by `$Request->Body->read()` when a streamed request
 * body cannot complete cleanly (short body, Content-Length mismatch, peer
 * RST_STREAM, transport disconnect, size limit breach, or stream timeout).
 */
class Failure extends RuntimeException
{
   // * Config
   public private(set) Causes $Cause;


   public function __construct (
      Causes $Cause,
      string $message = '',
      int $code = 0,
      null|Throwable $Previous = null
   )
   {
      $this->Cause = $Cause;

      parent::__construct(
         $message !== '' ? $message : "Streamed request body failed ({$Cause->value}).",
         $code,
         $Previous
      );

      // ! Trim frames from `Fiber::resume()` / `Fiber::throw()` upward AND
      //   strip `args`/`object` from every surviving frame so
      //   `zend.exception_ignore_args=0` never retains the resumed Fiber,
      //   Connection, Decoder_HTTP2, or raw TCP buffers inside `Exception::$trace`.
      /** @var null|ReflectionProperty $Trace */
      static $Trace = null;
      $Trace ??= new ReflectionProperty(Exception::class, 'trace');
      /** @var array<int,array<string,mixed>> $frames */
      $frames = $Trace->getValue($this);
      $sanitized = [];

      foreach ($frames as $frame) {
         if (($frame['class'] ?? null) === Fiber::class) {
            break;
         }
         unset($frame['args'], $frame['object']);
         $sanitized[] = $frame;
      }

      $Trace->setValue($this, $sanitized);
      unset($frames, $frame, $sanitized);
   }
}
