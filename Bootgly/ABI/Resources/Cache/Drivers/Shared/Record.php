<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache\Drivers\Shared;


use const PHP_INT_MAX;
use function strlen;
use function unpack;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;


/**
 * The checked header of one record of a `Segment`, and where it is linked.
 *
 * Only `Segment` fills one, after every number passed its bounds, and it fills
 * the same object again. So it describes a record under the lock it was read
 * with, until the next one is read, and never after.
 */
final class Record
{
   use Redactable;


   // * Data
   /** First block of the record; 0 before the first one is read. */
   public int $block = 0;
   /** The 4 bytes of the link that led to it; empty when that was not the bucket. */
   public string $link = '';
   /** The first bytes of the record, header included: all of them when few. */
   #[Secret]
   public string $head = '';
   /** The 4 bytes of the key's digest the index compares, as a number. */
   public int $check = 0;
   /** Block of the next record of the bucket; 0 ends the chain. */
   public int $next = 0;
   /** Contiguous blocks the record starts with. */
   public int $span = 0;
   /** Unix timestamp when the record expires; the largest integer when never. */
   public int $deadline = PHP_INT_MAX;
   /** The integer value itself, or how many bytes the serialized value has. */
   public int $value = 0;
   /** Bytes of the key. */
   public int $key = 0;
   /** Bytes of the tag list. */
   public int $tags = 0;
   /** Whether `$value` is the value, with no serialized bytes. */
   public bool $integer = false;
   /** Bytes of the whole record, header included. */
   public int $length = 0;
   /** Bucket the record was reached from. */
   public int $bucket = 0;
   /** Block of the record that links to this one; 0 when the bucket does. */
   public int $previous = 0;

   // * Metadata
   /** First block of the next extent; 0 when the record has only one. */
   public int $more {
      get => $this->parse(12);
   }
   /** How many of the key's first bytes are the prefix of the cache that wrote it. */
   public int $prefix {
      get => $this->parse(40);
   }


   /** Read a number few operations ask for out of the header. */
   private function parse (int $offset): int
   {
      // ? None was read yet: an export of the object asks all the same
      if (strlen($this->head) < $offset + 4) {
         return 0;
      }

      /** @var array{1:int} $numbers */
      $numbers = unpack('V', $this->head, $offset);

      return $numbers[1];
   }
}
