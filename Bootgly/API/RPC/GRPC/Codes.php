<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC;


/**
 * All 17 canonical gRPC status codes (`0`–`16`) with strict wire parsing and
 * official HTTP-to-gRPC fallback mapping.
 */
enum Codes: int
{
   case Ok = 0;
   case Cancelled = 1;
   case Unknown = 2;
   case InvalidArgument = 3;
   case DeadlineExceeded = 4;
   case NotFound = 5;
   case AlreadyExists = 6;
   case PermissionDenied = 7;
   case ResourceExhausted = 8;
   case FailedPrecondition = 9;
   case Aborted = 10;
   case OutOfRange = 11;
   case Unimplemented = 12;
   case Internal = 13;
   case Unavailable = 14;
   case DataLoss = 15;
   case Unauthenticated = 16;


   /**
    * Parse a raw `grpc-status` wire value strictly (`'0'`–`'16'`).
    *
    * Rejects whitespace, signs, leading zeros, non-ASCII digits and out-of-range
    * integers.
    *
    * @param string $raw Raw `grpc-status` header value.
    *
    * @return null|self Matching gRPC status code, or `null` when invalid.
    */
   public static function parse (string $raw): null|self
   {
      // :
      return match ($raw) {
         '0' => self::Ok,
         '1' => self::Cancelled,
         '2' => self::Unknown,
         '3' => self::InvalidArgument,
         '4' => self::DeadlineExceeded,
         '5' => self::NotFound,
         '6' => self::AlreadyExists,
         '7' => self::PermissionDenied,
         '8' => self::ResourceExhausted,
         '9' => self::FailedPrecondition,
         '10' => self::Aborted,
         '11' => self::OutOfRange,
         '12' => self::Unimplemented,
         '13' => self::Internal,
         '14' => self::Unavailable,
         '15' => self::DataLoss,
         '16' => self::Unauthenticated,
         default => null,
      };
   }

   /**
    * Map an HTTP status code to a fallback gRPC status code when `grpc-status`
    * is absent, following the official gRPC HTTP-to-gRPC status mapping table.
    *
    * @param int $httpStatus HTTP response status code.
    *
    * @return self Fallback gRPC status code (`Codes::Unknown` for `200` and all unmapped codes).
    */
   public static function map (int $httpStatus): self
   {
      // :
      return match ($httpStatus) {
         400 => self::Internal,
         401 => self::Unauthenticated,
         403 => self::PermissionDenied,
         404 => self::Unimplemented,
         429, 502, 503, 504 => self::Unavailable,
         default => self::Unknown,
      };
   }
}
