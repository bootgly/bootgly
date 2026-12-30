<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Modules\HTTP2;


use function pack;
use function strlen;
use InvalidArgumentException;
use SensitiveParameter;


/**
 * HTTP/2 frame serializer (RFC 9113 §4.1).
 *
 * Only the packing direction lives here: frame-header *parsing* is inlined in
 * the server decoder loop on purpose — decoding allocates no per-frame object
 * on the hot path.
 */
final class Frame
{
   /**
    * Serialize one frame: 9-byte header + payload.
    *
    * Header layout: 24-bit payload length, 8-bit type, 8-bit flags,
    * 1 reserved bit + 31-bit stream identifier.
    *
    * @throws InvalidArgumentException When `$payload` exceeds the 24-bit wire maximum (16,777,215 octets).
    */
   public static function pack (int $type, int $flags, int $stream, #[SensitiveParameter] string $payload = ''): string
   {
      // ? RFC 9113 §4.1: Length is an unsigned 24-bit integer (max 2^24 - 1)
      $length = strlen($payload);
      if ($length > 16777215) {
         throw new InvalidArgumentException(
            "HTTP/2 frame payload exceeds RFC 9113 §4.1 maximum of 16777215 octets ({$length} given)."
         );
      }

      // : Length and type share the first uint32: (length << 8) | type;
      //   bit 31 of the stream identifier is reserved and MUST remain unset.
      return pack('NcN', ($length << 8) | $type, $flags, $stream & 0x7fffffff) . $payload;
   }
}
