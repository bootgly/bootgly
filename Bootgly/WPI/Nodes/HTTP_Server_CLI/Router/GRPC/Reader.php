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


use function strlen;
use function substr;
use InvalidArgumentException;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds as ProtobufKinds;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Status;
use Bootgly\API\RPC\GRPC\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Buffers\Shares;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Causes as BodyCauses;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Raw\Body\Failure as BodyFailure;


/**
 * Server-side incremental gRPC request message reader for client-streaming,
 * bidirectional-streaming and streamed unary RPCs.
 *
 * Drains length-prefixed Protobuf messages in amortized O(N) time using
 * `Wire::extract()` cursor mode, pulling chunks from `$Request->Body->read()`
 * (or reading `$Request->Body->raw` directly when mounted without `stream: true`),
 * checking deadlines and client cancellation around every read, and translating
 * transport/codec faults into canonical gRPC `Status` exceptions.
 *
 * @template TMessage of Message
 */
final class Reader
{
   use Redactable;


   // * Config
   /**
    * Concrete proto3 request message class.
    *
    * @var class-string<TMessage>
    */
   public readonly string $request;
   /** Maximum permitted inbound wire and decompressed message size in bytes. */
   public readonly int $maxSize;
   /** Negotiated inbound `grpc-encoding` (`'gzip'` or `null`). */
   public readonly null|string $encoding;

   // * Data
   private Request $Request;
   private Context $Context;
   private Buffers $Buffers;

   // * Metadata
   /** Whether clean EOF or a terminal read failure has been reached. */
   public private(set) bool $ended = false;
   /** Total decoded request messages delivered so far. */
   public private(set) int $received = 0;
   /** Unconsumed inbound LPM byte buffer (masked on debug dumps). */
   #[Secret]
   private string $buffer = '';
   /** Current read cursor inside `$buffer` for amortized O(N) `Wire::extract()`. */
   private int $offset = 0;
   /** Whether buffered `$Request->Body->raw` was already consumed on non-streamed routes. */
   private bool $consumed = false;
   /** Recorded terminal read failure re-thrown on subsequent `receive()` calls (fail-closed). */
   private null|Status $Failure = null;


   /**
    * @param Request $Request Originating HTTP/2 request (or captured snapshot).
    * @param Context $Context Active per-call gRPC context.
    * @param class-string<TMessage> $request Concrete proto3 request message class.
    * @param int $maxSize Maximum permitted inbound message size in bytes (`>= 0`).
    * @param null|string $encoding Negotiated inbound `grpc-encoding` (`'gzip'` or `null`).
    *
    * @throws InvalidArgumentException When `$maxSize` is negative.
    */
   public function __construct (
      Request $Request,
      Context $Context,
      string $request,
      int $maxSize = Wire::DEFAULT_MAX_SIZE,
      null|string $encoding = null,
   )
   {
      if ($maxSize < 0) {
         throw new InvalidArgumentException("gRPC Reader maxSize cannot be negative ({$maxSize}).");
      }

      // * Config
      $this->request = $request;
      $this->maxSize = $maxSize;
      $this->encoding = $encoding;

      // * Data
      $this->Request = $Request;
      $this->Context = $Context;
      $this->Buffers = new Buffers(Shares::Inbound);
   }
   public function __destruct ()
   {
      $this->Buffers->release();
   }

   /**
    * Release any retained inbound LPM byte buffer and worker `Shares::Inbound`
    * ledger reservation. Idempotent.
    */
   public function close (): void
   {
      $this->buffer = '';
      $this->offset = 0;
      $this->ended = true;
      $this->Buffers->release();
   }

   /**
    * Receive and decode the next request message from the client stream.
    *
    * Returns `null` once the client closes its half-stream cleanly (`END_STREAM`)
    * with no trailing partial frame bytes. Repeated calls after a terminal
    * failure re-throw that `Status` fail-closed instead of returning `null`.
    *
    * @return null|TMessage
    *
    * @throws Status With `DeadlineExceeded`, `Cancelled`, `ResourceExhausted`, `Unimplemented` or `Internal`.
    */
   public function receive (): null|Message
   {
      // ? Terminal failure is sticky (fail-closed on repeated calls)
      if ($this->Failure !== null) {
         throw $this->Failure;
      }

      // ? Clean EOF already observed
      if ($this->ended) {
         return null;
      }

      // ? Enforce deadline and cancellation before reading
      $this->check();

      // @@ Extract buffered complete LPM frames; pull transport chunks when incomplete
      while (true) {
         $offset = $this->offset;
         try {
            $payload = Wire::extract(
               $this->buffer,
               $this->maxSize,
               $this->encoding,
               $offset,
            );
         }
         catch (Status $Status) {
            $this->abort($Status);
         }
         $this->offset = $offset ?? 0;

         // @ Shrink or release worker `Shares::Inbound` budget after draining/compacting `$buffer`
         if ($this->buffer !== '' && $this->offset >= strlen($this->buffer)) {
            $this->buffer = '';
            $this->offset = 0;
            $this->Buffers->release();
         }
         else {
            $this->Buffers->reserve(
               $this->buffer === '' ? 0 : Buffers::weigh(strlen($this->buffer))
            );
         }

         if ($payload !== null) {
            $this->check();

            try {
               $Message = Protobuf::decode(
                  $payload,
                  $this->request,
                  maxSize: $this->maxSize,
               );
            }
            catch (ProtobufFailure $Failure) {
               $this->abort(self::convert($Failure));
            }

            $this->received++;

            // :
            return $Message;
         }

         // @ Pull next transport chunk
         $chunk = $this->pull();
         $this->check();

         if ($chunk === null) {
            $incomplete = $this->offset < strlen($this->buffer);
            $this->close();

            if ($incomplete) {
               $this->abort(new Status(
                  Codes::Internal,
                  'Incomplete gRPC frame at end of stream.'
               ));
            }

            // :
            return null;
         }

         // @ Charge projected buffered bytes against worker `Shares::Inbound` budget BEFORE growing `$buffer`
         $bufferLength = strlen($this->buffer);
         $chunkLength = strlen($chunk);
         if ($this->offset > 0 && $this->offset >= $bufferLength) {
            if ($this->Buffers->reserve(Buffers::weigh($chunkLength)) === false) {
               $this->abort(new Status(
                  Codes::ResourceExhausted,
                  'gRPC inbound buffer budget exhausted.'
               ));
            }
            $this->buffer = $chunk;
            $this->offset = 0;
         }
         else {
            $projected = $bufferLength + $chunkLength;
            if ($this->Buffers->reserve(Buffers::weigh($projected)) === false) {
               // ? Reclaim already-consumed prefix before rejecting under budget pressure
               if ($this->offset > 0) {
                  $this->buffer = substr($this->buffer, $this->offset);
                  $this->offset = 0;
                  $projected = strlen($this->buffer) + $chunkLength;
               }
               if ($this->Buffers->reserve(Buffers::weigh($projected)) === false) {
                  $this->abort(new Status(
                     Codes::ResourceExhausted,
                     'gRPC inbound buffer budget exhausted.'
                  ));
               }
            }
            $this->buffer .= $chunk;
         }
      }
   }

   /**
    * Translate an HTTP/2 streamed request body `Failure` into a canonical gRPC `Status`.
    *
    * @internal
    */
   public static function translate (BodyFailure $Failure, bool $expired = false): Status
   {
      if ($expired) {
         return new Status(Codes::DeadlineExceeded, 'Deadline exceeded.', Previous: $Failure);
      }

      // :
      return match ($Failure->Cause) {
         BodyCauses::TooLarge, BodyCauses::Budget => new Status(
            Codes::ResourceExhausted,
            'gRPC request body exceeded server limit.',
            Previous: $Failure,
         ),
         BodyCauses::Reset, BodyCauses::Disconnected, BodyCauses::Closed => new Status(
            Codes::Cancelled,
            'Client cancelled the gRPC request stream.',
            Previous: $Failure,
         ),
         BodyCauses::IdleTimeout, BodyCauses::WallTimeout => new Status(
            Codes::DeadlineExceeded,
            'gRPC request stream timed out.',
            Previous: $Failure,
         ),
         BodyCauses::LengthMismatch => new Status(
            Codes::Internal,
            'gRPC request body length mismatch.',
            Previous: $Failure,
         ),
      };
   }

   /**
    * Pull the next raw byte chunk from streamed or buffered `Request\Raw\Body`.
    *
    * @throws Status On transport read failure.
    */
   private function pull (): null|string
   {
      // ?: Buffered route fallback (full request body already resident in `$Body->raw`)
      if ($this->Request->Body->streamed === false) {
         if ($this->consumed) {
            return null;
         }
         $this->consumed = true;
         $raw = $this->Request->Body->raw;

         return $raw === '' ? null : $raw;
      }

      // @ Streamed HTTP/2 pull read (parks Fiber until peer DATA or END_STREAM arrives)
      try {
         return $this->Request->Body->read();
      }
      catch (BodyFailure $Failure) {
         $this->abort(self::translate($Failure, $this->Context->expired));
      }
   }

   /**
    * Enforce per-call deadline and client cancellation invariants.
    *
    * @throws Status With `Codes::DeadlineExceeded` or `Codes::Cancelled`.
    */
   private function check (): void
   {
      if ($this->Context->expired) {
         $this->abort(new Status(Codes::DeadlineExceeded, 'Deadline exceeded.'));
      }

      if ($this->Context->Cancellation?->cancelled === true) {
         $this->abort(new Status(Codes::Cancelled, 'Client cancelled the RPC.'));
      }
   }

   /**
    * Record a terminal read failure, drop buffered bytes and worker budget
    * reservation, and throw the failure.
    *
    * @throws Status
    */
   private function abort (Status $Status): never
   {
      $this->Failure = $Status;
      $this->close();

      throw $Status;
   }

   /**
    * Translate a `Protobuf\Failure` encountered during request decoding into a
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
            'gRPC request message exceeds configured limit.',
            Previous: $Failure,
         ),
         default => new Status(
            Codes::Internal,
            'Failed to decode gRPC request message.',
            Previous: $Failure,
         ),
      };
   }
}
