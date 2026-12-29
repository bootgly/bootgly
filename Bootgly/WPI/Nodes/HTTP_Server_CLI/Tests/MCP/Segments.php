<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\MCP;


use function crc32;


/**
 * Keys of the shared-memory segments the MCP specs store their sessions in.
 *
 * Each checkout has its own: two of them can run the suite on one host at once,
 * also when their segment formats differ. The suite removes what it derived at
 * its teardown.
 */
final class Segments
{
   /** The store of every spec that needs none of its own. */
   public const int COMMON = 0;
   /** Stores small enough to be filled, or to refuse. */
   public const int CAPACITY = 1;
   public const int STREAMS = 2;
   public const int REFUSAL = 3;
   /** The store of the MCP client specs. */
   public const int CLIENT = 4;


   /**
    * Derive the SysV key of one of the segments.
    */
   public static function derive (int $segment = self::COMMON): int
   {
      $directory = __DIR__;
      $key = crc32("bootgly.mcp.specs\0{$directory}\0{$segment}") & 0x7fffffff;

      // : 0 would ask for the segment of the project
      return $key > 0 ? $key : 1;
   }
}
