<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Data\Protobuf;


use RuntimeException;
use Throwable;

use Bootgly\ABI\Data\Protobuf\Failure\Kinds;


/**
 * Exception thrown on Protobuf schema compilation, wire encoding or wire
 * decoding failures, carrying a structured `Kinds` classification.
 */
class Failure extends RuntimeException
{
   // * Config
   /** Structured failure kind. */
   public private(set) Kinds $Kind;


   /**
    * @param Kinds $Kind Structured classification of the failure.
    * @param string $message Human-readable diagnostic description.
    * @param int $code Optional numeric error code.
    * @param null|Throwable $Previous Optional underlying exception.
    */
   public function __construct (
      Kinds $Kind,
      string $message,
      int $code = 0,
      null|Throwable $Previous = null,
   )
   {
      // * Config
      $this->Kind = $Kind;

      parent::__construct($message, $code, $Previous);
   }
}
