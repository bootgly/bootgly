<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf\Proto;


use RuntimeException;
use Throwable;

use Bootgly\ABI\Data\Protobuf\Proto\Fault\Kinds;


/**
 * Structured exception thrown by the proto3 lexer, parser, resolver, and PHP
 * code generator with `.proto` source coordinates while keeping PHP's native
 * `Exception::$line` stack-trace intact.
 */
final class Fault extends RuntimeException
{
   // * Config
   /** Structured failure kind. */
   public readonly Kinds $Kind;
   /** Source `.proto` path or label where the fault occurred. */
   public readonly string $source;
   /** 1-based `.proto` source line number (`0` when not tied to a line). */
   public readonly int $sourceLine;
   /** 1-based `.proto` source column number (`0` when not tied to a column). */
   public readonly int $column;
   /** Raw unprefixed diagnostic message. */
   public readonly string $detail;


   /**
    * @param Kinds $Kind Structured classification of the fault.
    * @param string $message Human-readable diagnostic message.
    * @param string $source Source `.proto` file name.
    * @param int $sourceLine 1-based `.proto` line number (`0` if unavailable).
    * @param int $column 1-based `.proto` column number (`0` if unavailable).
    * @param null|Throwable $Previous Optional underlying exception.
    */
   public function __construct (
      Kinds $Kind,
      string $message,
      string $source = '',
      int $sourceLine = 0,
      int $column = 0,
      null|Throwable $Previous = null,
   )
   {
      $formatted = match (true) {
         $source !== '' && $sourceLine > 0 && $column > 0 => "{$source}:{$sourceLine}:{$column}: {$message}",
         $source !== '' && $sourceLine > 0 => "{$source}:{$sourceLine}: {$message}",
         $source !== '' => "{$source}: {$message}",
         default => $message,
      };

      parent::__construct($formatted, 0, $Previous);

      // * Config
      $this->Kind = $Kind;
      $this->source = $source;
      $this->sourceLine = $sourceLine;
      $this->column = $column;
      $this->detail = $message;
   }
}
