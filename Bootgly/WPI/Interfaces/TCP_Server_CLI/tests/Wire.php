<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI\tests;


use function array_shift;
use function fopen;
use function in_array;
use function is_resource;
use function min;
use function stream_get_wrappers;
use function stream_set_chunk_size;
use function stream_wrapper_register;
use function strlen;
use function substr;
use RuntimeException;


/**
 * Shared socket fixture of the gathered-write specs: a user-space stream
 * that serves one input and accepts each write call as scripted, recording
 * what every call took.
 *
 * Required (not autoloaded) by each spec that uses it, so the class is
 * declared once across the suite run.
 */
final class Wire
{
   public const string SCHEME = 'bootgly-tcp-gather';

   /** The bytes the reads serve. */
   public static string $input = '';
   /** How far the reads went. */
   public static int $offset = 0;
   /**
    * The bytes each next write call accepts, in order: `0` refuses the
    * call; `null`, or an exhausted script, accepts it whole.
    *
    * @var array<int,null|int>
    */
   public static array $script = [];
   /**
    * What each write call accepted, in order — `''` for a refused one.
    *
    * @var array<int,string>
    */
   public static array $calls = [];
   /** Every byte accepted, in order. */
   public static string $written = '';

   /** Set by PHP on each opened stream. */
   public mixed $context;


   /**
    * Open a fresh socket over `$input` and a new write script. Each write
    * reaches the script whole: the chunk size is past any response the
    * specs send.
    *
    * @param array<int,null|int> $script
    *
    * @return resource
    */
   public static function open (string $input, array $script = [])
   {
      if (in_array(self::SCHEME, stream_get_wrappers(), true) === false) {
         stream_wrapper_register(self::SCHEME, self::class);
      }

      self::$input = $input;
      self::$offset = 0;
      self::$script = $script;
      self::$calls = [];
      self::$written = '';

      $scheme = self::SCHEME;
      $Socket = fopen("{$scheme}://socket", 'w+');
      if (is_resource($Socket) === false) {
         throw new RuntimeException('The gathered-write socket fixture did not open.');
      }
      stream_set_chunk_size($Socket, 1 << 20);

      return $Socket;
   }

   public function stream_open (string $path, string $mode, int $options, null|string &$opened): bool
   {
      return true;
   }

   public function stream_read (int $count): string
   {
      $chunk = substr(self::$input, self::$offset, $count);
      self::$offset += strlen($chunk);

      return $chunk;
   }

   public function stream_write (string $data): int
   {
      $accepted = array_shift(self::$script);
      $length = $accepted === null ? strlen($data) : min($accepted, strlen($data));

      $chunk = substr($data, 0, $length);
      self::$calls[] = $chunk;
      self::$written .= $chunk;

      return $length;
   }

   public function stream_eof (): bool
   {
      return self::$offset >= strlen(self::$input);
   }

   /** @return array<string,mixed> */
   public function stream_stat (): array
   {
      return [];
   }
}
