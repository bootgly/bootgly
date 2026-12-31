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


use const PHP_INT_MAX;
use function array_is_list;
use function count;
use function enum_exists;
use function intdiv;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_string;
use function spl_object_id;
use function strlen;
use function substr;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionNamedType;

use Bootgly\ABI\Data\Protobuf;
use Bootgly\ABI\Data\Protobuf\Failure as ProtobufFailure;
use Bootgly\ABI\Data\Protobuf\Failure\Kinds as ProtobufKinds;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\ABI\Data\Protobuf\Message\Unknown;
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
   private Buffers $Retained;

   // * Metadata
   /**
    * Cached per-class property layout: `[objectBytes, measurablePublicProperties]`,
    * avoiding `get_object_vars()` HashTable materialization on every weighed message.
    *
    * @var array<class-string<Message>,array{0:int,1:list<string>}>
    */
   private static array $layouts = [];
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
      $this->Retained = new Buffers(Shares::Inbound);
   }
   public function __destruct ()
   {
      $this->Buffers->release();
      $this->Retained->release();
   }

   /**
    * Release any retained inbound LPM wire byte buffer and its `Shares::Inbound`
    * reservation without dropping the delivered decoded-message reservation
    * (which stays charged until `release()` at RPC teardown). Idempotent.
    */
   public function close (): void
   {
      $this->buffer = '';
      $this->offset = 0;
      $this->ended = true;
      $this->Buffers->release();
   }

   /**
    * Release the worker `Shares::Inbound` reservation held for the most
    * recently delivered decoded message. Idempotent.
    *
    * @internal
    */
   public function release (): void
   {
      $this->Retained->release();
   }

   /**
    * Re-weigh `$Message` and update the retained decoded-message `Shares::Inbound`
    * reservation (for example, shrinking after a subscription handler strips
    * captured `$Unknowns` before parking).
    *
    * @internal
    */
   public function retain (Message $Message): bool
   {
      // :
      return $this->Retained->reserve(self::weigh($Message));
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

            // @ Charge the decoded message footprint (properties, strings, arrays,
            //   submessages, and captured `$Unknowns`) against worker `Shares::Inbound`
            //   BEFORE returning it so Unary, ServerStream, ClientStream, and BidiStream
            //   calls cannot park uncompressed gzip bombs uncharged. Stop walking as
            //   soon as the footprint exceeds the remaining share capacity.
            $available = $this->Retained->available;
            $ceiling = $available < PHP_INT_MAX ? $available + 1 : PHP_INT_MAX;
            if ($this->Retained->reserve(self::weigh($Message, $ceiling)) === false) {
               $Message = null;
               $this->abort(new Status(
                  Codes::ResourceExhausted,
                  'gRPC decoded message exceeds worker inbound memory budget.'
               ));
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
    * Record a terminal read failure, drop buffered inbound wire bytes, and
    * throw the failure. Any previously delivered message's `$Retained`
    * reservation stays charged until `release()` at RPC teardown (or
    * `__destruct()`) so suspending `catch`/`finally` cleanup cannot park
    * already-delivered messages uncharged.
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
    * Estimate the in-memory Zend MM footprint (in bytes) retained by a decoded
    * Protobuf `Message` (object header + property slots, strings, arrays, nested
    * submessages, and captured `$Unknowns`) for `Shares::Inbound` accounting,
    * stopping early once `$ceiling` is reached.
    */
   private static function weigh (Message $Message, int $ceiling = PHP_INT_MAX): int
   {
      $class = $Message::class;
      if (isSet(self::$layouts[$class]) === false) {
         if (count(self::$layouts) >= 1_024) {
            self::$layouts = [];
         }
         self::$layouts[$class] = self::inspect($class);
      }
      [$objectBytes, $properties] = self::$layouts[$class];
      if ($properties === [] && $Message->Unknowns === []) {
         // : Fast path for scalar-only messages without unknowns (zero `$seen` allocation)
         return $objectBytes;
      }

      /** @var array<int,true> $seen */
      $seen = [];

      // :
      return self::measure($Message, $seen, $ceiling);
   }

   /**
    * Recursively measure a decoded Protobuf value with object-cycle protection,
    * Zend MM bin rounding on object property tables & HashTables, inline scalar
    * fast-skip, `$ceiling` early exit, and `PHP_INT_MAX` saturation.
    *
    * @param array<int,true> $seen
    */
   private static function measure (mixed $value, array &$seen, int $ceiling = PHP_INT_MAX): int
   {
      if (is_string($value)) {
         return $value === '' ? 0 : Buffers::weigh(strlen($value));
      }

      if (is_array($value)) {
         $count = count($value);
         if ($count === 0) {
            return 0;
         }

         // ! PHP allocates power-of-two HashTable capacity >= 8 slots:
         //   16 B/slot for packed lists, 40 B/slot for associative maps, plus 56 B header.
         $slots = 8;
         while ($slots < $count && $slots < 0x4000_0000) {
            $slots <<= 1;
         }
         $slotBytes = array_is_list($value) ? 16 : 40;
         $tableBytes = $slots > intdiv(PHP_INT_MAX - 56, $slotBytes)
            ? PHP_INT_MAX - 56
            : Buffers::weigh($slots * $slotBytes);
         $bytes = $tableBytes > PHP_INT_MAX - 56 ? PHP_INT_MAX : 56 + $tableBytes;
         if ($bytes >= $ceiling) {
            return $bytes;
         }

         foreach ($value as $key => $item) {
            if (is_string($key) && $key !== '') {
               $add = Buffers::weigh(strlen($key));
               $bytes = $add > PHP_INT_MAX - $bytes ? PHP_INT_MAX : $bytes + $add;
               if ($bytes >= $ceiling) {
                  return $bytes;
               }
            }
            if ($item === '' || $item === [] || is_int($item) || is_bool($item) || is_float($item) || $item === null) {
               continue;
            }
            $add = self::measure($item, $seen, $ceiling - $bytes);
            $bytes = $add > PHP_INT_MAX - $bytes ? PHP_INT_MAX : $bytes + $add;
            if ($bytes >= $ceiling) {
               return $bytes;
            }
         }

         return $bytes;
      }

      if ($value instanceof Unknown) {
         $bytes = 112;
         if (is_string($value->value) && $value->value !== '') {
            $add = Buffers::weigh(strlen($value->value));
            $bytes = $add > PHP_INT_MAX - $bytes ? PHP_INT_MAX : $bytes + $add;
         }

         return $bytes;
      }

      if ($value instanceof Message) {
         $id = spl_object_id($value);
         if (isSet($seen[$id])) {
            return 0;
         }
         $seen[$id] = true;

         // ! Use cached class layout instead of `get_object_vars()` so Zend Engine
         //   never materializes a permanent `zobj->properties` HashTable on the message.
         $class = $value::class;
         if (isSet(self::$layouts[$class]) === false) {
            if (count(self::$layouts) >= 1_024) {
               self::$layouts = [];
            }
            self::$layouts[$class] = self::inspect($class);
         }
         [$bytes, $properties] = self::$layouts[$class];
         if ($bytes >= $ceiling) {
            return $bytes;
         }

         if ($value->Unknowns !== []) {
            $add = self::measure($value->Unknowns, $seen, $ceiling - $bytes);
            $bytes = $add > PHP_INT_MAX - $bytes ? PHP_INT_MAX : $bytes + $add;
            if ($bytes >= $ceiling) {
               return $bytes;
            }
         }

         foreach ($properties as $name) {
            $property = $value->{$name} ?? null;
            if (
               $property === null
               || $property === ''
               || $property === []
               || is_int($property)
               || is_bool($property)
               || is_float($property)
            ) {
               continue;
            }
            $add = self::measure($property, $seen, $ceiling - $bytes);
            $bytes = $add > PHP_INT_MAX - $bytes ? PHP_INT_MAX : $bytes + $add;
            if ($bytes >= $ceiling) {
               return $bytes;
            }
         }

         return $bytes;
      }

      // : Scalar (`int`, `float`, `bool`, `null`, enum)
      return 0;
   }

   /**
    * Inspect a `Message` subclass once to cache its Zend MM object footprint
    * (`zend_object` header + 16 B per instance property slot) and the subset of
    * public instance properties that can retain variable-size heap allocations.
    *
    * @param class-string<Message> $class
    *
    * @return array{0:int,1:list<string>}
    */
   private static function inspect (string $class): array
   {
      $Reflection = new ReflectionClass($class);
      $slots = 0;
      $properties = [];

      foreach ($Reflection->getProperties() as $Property) {
         if ($Property->isStatic()) {
            continue;
         }
         $slots++;

         $name = $Property->getName();
         if ($name === 'Unknowns' || $Property->isPublic() === false) {
            continue;
         }

         $Type = $Property->getType();
         if ($Type instanceof ReflectionNamedType) {
            $typeName = $Type->getName();
            if (
               $typeName === 'int'
               || $typeName === 'float'
               || $typeName === 'bool'
               || $typeName === 'null'
               || enum_exists($typeName)
            ) {
               continue;
            }
         }

         $properties[] = $name;
      }

      // : `zend_object` header (~40 B) + 16 B per slot (`Buffers::weigh(n)` adds 24 B + bin rounding)
      return [Buffers::weigh(16 + $slots * 16), $properties];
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
