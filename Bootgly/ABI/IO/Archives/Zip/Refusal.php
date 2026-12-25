<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\IO\Archives\Zip;


use RuntimeException;


/**
 * An archive (or one entry) refused by `Bootgly\ABI\IO\Archives\Zip`.
 *
 * `reason` is one of `zip64`, `multidisk`, `encrypted`, `symlink`, `traversal`,
 * `absolute`, `invalid`, `duplicate`, `overlap`, `entries`, `bytes`, `ratio`,
 * `method`, `crc`, `corrupt`, `deflate`, `extension`; messages for name
 * refusals never quote the untrusted entry name.
 */
final class Refusal extends RuntimeException
{
   // * Config
   /** Machine-readable refusal reason code. */
   public readonly string $reason;

   // * Data
   // ...

   // * Metadata
   // ...


   /**
    * @param string $reason Machine-readable refusal reason code.
    * @param string $message Diagnostic message (never quotes untrusted entry names).
    */
   public function __construct (string $reason, string $message)
   {
      parent::__construct($message);

      // * Config
      $this->reason = $reason;
   }
}
