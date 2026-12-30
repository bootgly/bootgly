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


use InvalidArgumentException;
use LogicException;
use SensitiveParameter;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds as ProtobufKinds;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies\Refusal;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Response;


/**
 * Server-side streaming gRPC response message writer for server-streaming,
 * bidirectional-streaming, client-streaming and deferred unary RPCs.
 *
 * Encodes and packs each message BEFORE lazily committing the HTTP/2 streaming
 * response head via `$Response->Stream->open()`, so encoding errors before the
 * first emitted message still allow a clean single-frame Trailers-Only status.
 * Respects per-stream HTTP/2 flow-control backpressure via `$watermark`.
 *
 * @template TMessage of Message
 */
final class Writer
{
   // * Config
   /**
    * Concrete proto3 response message class.
    *
    * @var class-string<TMessage>
    */
   public readonly string $response;
   /** Maximum permitted outbound wire and uncompressed message size in bytes. */
   public readonly int $maxSize;
   /** Per-stream pending-output byte watermark before `Stream::write()` parks the Fiber. */
   public readonly int $watermark;
   /** Whether the client advertised `grpc-accept-encoding: gzip` and `gzencode()` is available. */
   public readonly bool $gzipAccepted;

   // * Data
   private Response $Response;
   private Context $Context;

   // * Metadata
   /** Whether the HTTP/2 streaming response head has been committed. */
   public private(set) bool $opened = false;
   /** Whether the writer can no longer emit messages (closed, stalled or cancelled). */
   public private(set) bool $closed = false;
   /** Total response messages written to the stream so far. */
   public private(set) int $sent = 0;
   /** Whether `grpc-encoding: gzip` was advertised on the committed response head. */
   private bool $responseGzip = false;


   /**
    * @param Response $Response Active deferred HTTP/2 response clone.
    * @param Context $Context Active per-call gRPC context.
    * @param class-string<TMessage> $response Concrete proto3 response message class.
    * @param int $maxSize Maximum permitted outbound message size in bytes (`>= 0`).
    * @param int $watermark Per-stream pending-output backpressure threshold in bytes (`>= 1`).
    * @param bool $gzipAccepted Whether gzip response compression is negotiated and available.
    *
    * @throws InvalidArgumentException When `$maxSize < 0` or `$watermark < 1`.
    */
   public function __construct (
      Response $Response,
      Context $Context,
      string $response,
      int $maxSize = Wire::DEFAULT_MAX_SIZE,
      int $watermark = 65_536,
      bool $gzipAccepted = false,
   )
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException("gRPC Writer maxSize cannot be negative ({$maxSize}).");
      }
      if ($watermark < 1) {
         throw new InvalidArgumentException("gRPC Writer watermark must be positive ({$watermark}).");
      }

      // * Config
      $this->response = $response;
      $this->maxSize = $maxSize;
      $this->watermark = $watermark;
      $this->gzipAccepted = $gzipAccepted;

      // * Data
      $this->Response = $Response;
      $this->Context = $Context;
   }

   /**
    * Encode, frame and write one response message to the HTTP/2 stream.
    *
    * Returns `false` when the stream has closed, stalled or been cancelled by
    * the peer; throws `Status` on deadline expiry, type mismatch or size cap breach.
    *
    * @param TMessage $Message Response message matching `$this->response`.
    * @param null|bool $compress Optional per-message gzip override (`null` inherits `$Context->compress`).
    *
    * @return bool `true` when accepted by the stream, `false` when closed/cancelled.
    *
    * @throws Status With `DeadlineExceeded`, `ResourceExhausted`, `Unavailable` or `Internal`.
    */
   public function send (
      #[SensitiveParameter]
      Message $Message,
      null|bool $compress = null
   ): bool
   {
      // ? Validate concrete response message class before touching the wire
      if (($Message instanceof $this->response) === false) {
         throw new Status(
            Codes::Internal,
            'gRPC handler produced an unexpected response message type.'
         );
      }

      // ? Enforce deadline before writing
      if ($this->Context->expired) {
         throw new Status(Codes::DeadlineExceeded, 'Deadline exceeded.');
      }

      // ? Closed or peer-cancelled stream
      if ($this->closed || $this->Context->Cancellation?->cancelled === true) {
         $this->closed = true;

         return false;
      }

      // ! Decide per-message compression before committing head or packing frame.
      //   Once the head is committed without `grpc-encoding: gzip`, later frames
      //   must remain uncompressed (`flag = 0`) per the gRPC over HTTP/2 spec.
      $wantGzip = $compress ?? $this->Context->compress;
      if ($this->opened === false) {
         $announceGzip = $this->gzipAccepted && ($wantGzip || $this->Context->compress);
         $useGzip = $announceGzip && $wantGzip;
      }
      else {
         $announceGzip = $this->responseGzip;
         $useGzip = $this->responseGzip && $wantGzip;
      }

      // @ Encode and pack BEFORE opening the HTTP/2 head so pre-send errors
      //   still emit a single-frame Trailers-Only gRPC status
      try {
         $payload = Protobuf::encode($Message, maxSize: $this->maxSize);
      }
      catch (ProtobufFailure $Failure) {
         throw self::convert($Failure);
      }

      $frame = Wire::pack(
         $payload,
         compressed: $useGzip,
         maxSize: $this->maxSize,
         encoding: $useGzip ? Wire::ENCODING_GZIP : null,
      );

      // @ Lazily commit HTTP/2 streaming head on the first emitted message
      if ($this->opened === false) {
         $initialHeaders = Context::prepare($this->Context->Headers, $announceGzip);

         try {
            $this->Response->Stream->open(
               type: Wire::CONTENT_TYPE,
               code: 200,
               headers: $initialHeaders,
               watermark: $this->watermark,
            );
         }
         catch (Refusal $Refusal) {
            throw new Status(
               Codes::Unavailable,
               'Server stream capacity reached.',
               Previous: $Refusal,
            );
         }
         catch (LogicException $Exception) {
            // ? Peer reset or closed the transport before head commit
            if ($this->Context->Cancellation?->settled === true || $this->Response->Stream->closed) {
               $this->closed = true;

               return false;
            }

            throw new Status(
               Codes::Internal,
               'Failed to commit gRPC response stream.',
               Previous: $Exception,
            );
         }

         $this->responseGzip = $announceGzip;
         $this->opened = true;
      }

      $accepted = $this->Response->Stream->write($frame);
      if ($accepted === false) {
         $this->closed = true;

         return false;
      }

      $this->sent++;

      // :
      return true;
   }

   /**
    * Invokable shorthand delegating directly to `send()`.
    *
    * @param TMessage $Message Response message matching `$this->response`.
    * @param null|bool $compress Optional per-message gzip override.
    *
    * @return bool
    */
   public function __invoke (
      #[SensitiveParameter]
      Message $Message,
      null|bool $compress = null
   ): bool
   {
      // :
      return $this->send($Message, $compress);
   }

   /**
    * Translate a `Protobuf\Failure` encountered during response encoding into a
    * canonical gRPC `Status` without leaking internal schema details.
    */
   private static function convert (ProtobufFailure $Failure): Status
   {
      // :
      return match ($Failure->Kind) {
         ProtobufKinds::SizeExceeded,
         ProtobufKinds::DepthExceeded,
         ProtobufKinds::ElementsExceeded => new Status(
            Codes::ResourceExhausted,
            'gRPC response message exceeds configured limit.',
            Previous: $Failure,
         ),
         default => new Status(
            Codes::Internal,
            'Failed to encode gRPC response message.',
            Previous: $Failure,
         ),
      };
   }
}
