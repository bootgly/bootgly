<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC;


use function hrtime;
use function is_int;
use function is_string;
use function max;
use function str_starts_with;
use function strlen;
use function strspn;
use InvalidArgumentException;
use SensitiveParameter;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Events\Cancellation;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * Per-call server RPC context passed to gRPC handlers.
 *
 * Exposes the originating HTTP/2 `Request`, decoded inbound application
 * `Metadata`, mutable outbound initial `Headers` and trailing `Trailers`,
 * monotonic deadline tracking (`grpc-timeout`), live `Cancellation` state,
 * and per-call response gzip compression opt-in.
 *
 * All metadata containers (`Metadata`, `Headers`, `Trailers`) and `Request`
 * redact credentials and `-bin` values on `var_dump()` / `Dumper`.
 */
final class Context
{
   use Redactable;


   /** Allowed gRPC metadata key characters (`[0-9a-z_.-]`). */
   private const string KEY_CHARS = '0123456789abcdefghijklmnopqrstuvwxyz_.-';
   /**
    * HTTP transport headers excluded from inbound application gRPC `Metadata`.
    *
    * @var array<string,true>
    */
   private const array EXCLUDED_INBOUND = [
      'accept-encoding' => true,
      'connection' => true,
      'content-encoding' => true,
      'content-length' => true,
      'content-type' => true,
      'host' => true,
      'keep-alive' => true,
      'te' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
      'user-agent' => true,
   ];
   /**
    * Transport-owned HTTP/2 response headers that outbound initial metadata
    * cannot overwrite.
    *
    * @var array<string,true>
    */
   private const array RESERVED_OUTBOUND = [
      'connection' => true,
      'content-encoding' => true,
      'content-length' => true,
      'content-type' => true,
      'keep-alive' => true,
      'te' => true,
      'trailer' => true,
      'transfer-encoding' => true,
      'upgrade' => true,
   ];

   // * Config
   /** Originating HTTP/2 server request (or captured deferred snapshot). */
   public private(set) Request $Request;
   /** Decoded inbound application metadata (ASCII and `-bin` entries). */
   public private(set) Metadata $Metadata;
   /** Monotonic `hrtime(true)` deadline in nanoseconds when `grpc-timeout` was present, else `null`. */
   public private(set) null|int $deadline;
   /** Live cancellation token inside deferred RPC calls, or `null` on synchronous unary calls. */
   public private(set) null|Cancellation $Cancellation;
   /** Per-call response gzip compression opt-in (honored when client advertised `grpc-accept-encoding: gzip`). */
   public bool $compress;

   // * Data
   /** Mutable outbound initial metadata emitted with the response `HEADERS` frame. */
   public private(set) Metadata $Headers;
   /** Mutable outbound trailing metadata merged with `grpc-status` and `grpc-message`. */
   public private(set) Metadata $Trailers;

   // * Metadata
   /** Whether the call's `grpc-timeout` deadline has expired. */
   public bool $expired {
      get => $this->deadline !== null && (int) hrtime(true) >= $this->deadline;
   }
   /** Whether the call was cancelled by client `RST_STREAM`/disconnect or deadline expiry. */
   public bool $cancelled {
      get => ($this->Cancellation !== null && $this->Cancellation->cancelled) || $this->expired;
   }
   /** Remaining time before `$deadline` in nanoseconds (`>= 0`), or `null` when unbounded. */
   public null|int $remaining {
      get => $this->deadline === null ? null : max(0, $this->deadline - (int) hrtime(true));
   }


   /**
    * @param Request $Request Originating HTTP/2 request.
    * @param null|Metadata $Metadata Decoded inbound application metadata.
    * @param null|int $deadline Monotonic `hrtime(true)` deadline in nanoseconds, or `null`.
    * @param null|Cancellation $Cancellation Live cancellation token, or `null`.
    * @param bool $compress Initial per-call response gzip compression opt-in.
    */
   public function __construct (
      Request $Request,
      #[SensitiveParameter] null|Metadata $Metadata = null,
      null|int $deadline = null,
      null|Cancellation $Cancellation = null,
      bool $compress = false,
   )
   {
      // * Config
      $this->Request = $Request;
      $this->Metadata = $Metadata ?? new Metadata;
      $this->deadline = $deadline;
      $this->Cancellation = $Cancellation;
      $this->compress = $compress;

      // * Data
      $this->Headers = new Metadata;
      $this->Trailers = new Metadata;
   }

   /**
    * Extract and decode application gRPC metadata from an HTTP/2 `Request`.
    *
    * Excludes pseudo-headers (`:*`), reserved `grpc-*` protocol headers, and
    * HTTP transport headers (`content-type`, `te`, `host`, `user-agent`, etc.)
    * while decoding valid ASCII and `-bin` application entries.
    *
    * @param Request $Request Inbound HTTP/2 request.
    *
    * @return Metadata
    *
    * @throws Status With `Codes::InvalidArgument` when a client sends malformed gRPC metadata (e.g. corrupt `-bin` base64).
    */
   public static function extract (Request $Request): Metadata
   {
      $raw = $Request->headers;
      if ($raw === []) {
         return new Metadata;
      }

      /** @var array<string,string|array<int,string>> $filtered */
      $filtered = [];
      // @@ Filter HTTP transport and reserved protocol headers
      foreach ($raw as $name => $value) {
         $key = is_int($name) ? (string) $name : $name;
         if ($key === '' || $key[0] === ':') {
            continue;
         }
         if (isSet(self::EXCLUDED_INBOUND[$key]) || str_starts_with($key, 'grpc-')) {
            continue;
         }
         // ? Skip non-gRPC HTTP proxy header names outside `[0-9a-z_.-]+`
         if (strspn($key, self::KEY_CHARS) !== strlen($key)) {
            continue;
         }

         if (is_string($value)) {
            $filtered[$key] = $value;
         }
         else if ($value !== []) {
            $filtered[$key] = $value;
         }
      }

      if ($filtered === []) {
         return new Metadata;
      }

      try {
         return Metadata::import($filtered, reserved: false);
      }
      catch (InvalidArgumentException) {
         throw new Status(
            Codes::InvalidArgument,
            'Invalid gRPC request metadata header.'
         );
      }
   }

   /**
    * Prepare outbound initial `Metadata` as wire-ready HTTP/2 response headers,
    * preserving repeated multi-value entries without comma flattening,
    * stripping transport-owned framing headers, and optionally attaching
    * `grpc-encoding: gzip`.
    *
    * @internal
    *
    * @param Metadata $Metadata Outbound initial metadata container.
    * @param bool $gzip Whether to emit `grpc-encoding: gzip`.
    *
    * @return array<string,string|array<int,string>>
    */
   public static function prepare (
      #[SensitiveParameter] Metadata $Metadata,
      bool $gzip = false,
   ): array
   {
      /** @var array<string,string|array<int,string>> $headers */
      $headers = [];
      if ($Metadata->empty === false) {
         // @@ Preserve each metadata value as its own HTTP/2 header field
         foreach ($Metadata->export() as $key => $value) {
            $name = (string) $key;
            if (isSet(self::RESERVED_OUTBOUND[$name])) {
               continue;
            }

            $headers[$name] = $value;
         }
      }

      if ($gzip) {
         $headers['grpc-encoding'] = Wire::ENCODING_GZIP;
      }

      // :
      return $headers;
   }
}
