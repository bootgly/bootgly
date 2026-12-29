<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues;


use function bin2hex;
use function is_array;
use function is_int;
use function is_scalar;
use function is_string;
use function max;
use function preg_match;
use function random_bytes;
use Closure;
use InvalidArgumentException;
use ReflectionReference;
use RuntimeException;
use UnexpectedValueException;


/**
 * A queued message.
 *
 * Unlike a scheduled `Schedule\Job` (which may hold a live Closure), a queued
 * Job crosses process boundaries — so it carries only serializable state: a
 * handler class-string, a payload array, and bookkeeping (attempts, availability).
 * The handler object is built by the Worker at run time from `$Handler`.
 */
class Job
{
   /**
    * Maximum array nesting depth accepted for job payloads.
    *
    * Aligned with `Driver::DEPTH` (`256`) accounting for the outer `Job`
    * object container (`1 + 255 = 256`), so every accepted payload decodes
    * back through `Driver::decode()`.
    */
   public const int DEPTH = 255;

   // * Config
   /**
    * The handler to run.
    *
    * @var class-string<Handler>
    */
   public private(set) string $Handler;
   /**
    * Scalar-and-array payload passed to the handler via the job.
    *
    * @var array<string,mixed>
    */
   public private(set) array $payload;

   // * Data
   /**
    * Number of failed attempts so far.
    */
   public protected(set) int $attempts = 0;
   /**
    * Unix timestamp from which the job is due (0 = immediately, stamped on push).
    */
   public protected(set) int $available = 0;

   // * Metadata
   /**
    * Unique job identity.
    */
   public private(set) string $id;
   /**
    * Worker-bound cooperative lease renewer (never serialized).
    *
    * @var null|Closure():bool
    */
   private null|Closure $Renewer = null;


   /**
    * @param class-string<Handler> $Handler
    * @param array<string,mixed> $payload Scalar/null/array values only.
    *
    * @throws InvalidArgumentException When `$payload` holds an object, enum or resource.
    */
   public function __construct (string $Handler, array $payload = [])
   {
      // ? Payloads cross process boundaries and may hold only scalars, null and arrays
      if (self::verify($payload) === false) {
         throw new InvalidArgumentException('Job payload must contain only scalars, null, and arrays.');
      }

      // * Config
      $this->Handler = $Handler;
      $this->payload = $payload;

      // * Metadata
      $this->id = bin2hex(random_bytes(8));
   }

   /**
    * Clear any bound lease renewer when cloning a job for requeue.
    */
   public function __clone (): void
   {
      $this->Renewer = null;
   }

   /**
    * Serialize only transferable job state — never the live worker lease renewer.
    *
    * @return array{Handler:class-string<Handler>,payload:array<string,mixed>,attempts:int,available:int,id:string}
    */
   public function __serialize (): array
   {
      // :
      return [
         'Handler' => $this->Handler,
         'payload' => $this->payload,
         'attempts' => $this->attempts,
         'available' => $this->available,
         'id' => $this->id,
      ];
   }

   /**
    * Restore job state from serialized storage, validating every field and payload value.
    *
    * @param array<string,mixed> $data
    */
   public function __unserialize (array $data): void
   {
      $Handler = $data['Handler'] ?? $data["\0" . self::class . "\0Handler"] ?? null;
      $payload = $data['payload'] ?? $data["\0" . self::class . "\0payload"] ?? null;
      $attempts = $data['attempts'] ?? $data["\0*\0attempts"] ?? 0;
      $available = $data['available'] ?? $data["\0*\0available"] ?? 0;
      $id = $data['id'] ?? $data["\0" . self::class . "\0id"] ?? null;

      if (
         is_string($Handler) === false
         || $Handler === ''
         || is_array($payload) === false
         || is_int($attempts) === false
         || $attempts < 0
         || is_int($available) === false
         || $available < 0
         || is_string($id) === false
         || preg_match('/\A[A-Za-z0-9._-]{1,128}\z/', $id) !== 1
         || self::verify($payload) === false
      ) {
         throw new UnexpectedValueException('Invalid serialized Job payload.');
      }

      /** @var class-string<Handler> $Handler */
      /** @var array<string,mixed> $payload */
      $this->Handler = $Handler;
      $this->payload = $payload;
      $this->attempts = $attempts;
      $this->available = $available;
      $this->id = $id;
      $this->Renewer = null;
   }

   /**
    * Attach or detach the worker's cooperative lease renewal callback.
    *
    * @param null|Closure():bool $Renewer Renewal callback, or `null` to detach.
    */
   public function bind (null|Closure $Renewer): static
   {
      $this->Renewer = $Renewer;

      // :
      return $this;
   }

   /**
    * Cooperatively extend this job's active reservation lease.
    *
    * Returns `true` when the lease was extended and `false` only when the lease
    * has already been lost. Throws when called outside an active worker claim
    * or when the backing queue driver does not support lease renewal.
    *
    * @throws RuntimeException When not bound to a worker or when the driver cannot renew.
    */
   public function renew (): bool
   {
      if ($this->Renewer === null) {
         throw new RuntimeException("Job {$this->id} is not bound to an active worker lease.");
      }

      // :
      return ($this->Renewer)();
   }

   /**
    * Check that a payload contains only scalars, null and nested arrays within the depth bound.
    *
    * Tracks shared PHP array references via `ReflectionReference` to reject cycles
    * and memoize verified subtree heights in strict O(N) time on reference DAGs.
    *
    * @param array<int|string,mixed> $payload
    */
   public static function verify (array $payload, int $depth = 0): bool
   {
      $active = [];
      $heights = [];

      // :
      return self::scan($payload, $depth, $active, $heights) !== null;
   }

   /**
    * Walk one payload array node, returning its subtree height (`>= 1`) when valid
    * or `null` when a disallowed value, cycle, or depth violation is encountered.
    *
    * @param array<int|string,mixed> $payload
    * @param array<string,true> $active
    * @param array<string,int> $heights
    */
   private static function scan (array $payload, int $depth, array &$active, array &$heights): null|int
   {
      if ($depth >= self::DEPTH) {
         return null;
      }

      $height = 1;

      // @@
      foreach ($payload as $key => $value) {
         if ($value === null || is_scalar($value) === true) {
            continue;
         }

         if (is_array($value) === false) {
            return null;
         }

         $Ref = ReflectionReference::fromArrayElement($payload, $key);
         $refId = $Ref?->getId();

         if ($refId !== null) {
            // ? Cycle through a currently active reference
            if (isset($active[$refId])) {
               return null;
            }

            // ?: Shared reference already verified — check combined depth in O(1)
            if (isset($heights[$refId])) {
               $childHeight = $heights[$refId];
               if ($depth + $childHeight >= self::DEPTH) {
                  return null;
               }

               $height = max($height, 1 + $childHeight);

               continue;
            }

            $active[$refId] = true;
            $childHeight = self::scan($value, $depth + 1, $active, $heights);
            unset($active[$refId]);

            if ($childHeight === null) {
               return null;
            }

            $heights[$refId] = $childHeight;
            $height = max($height, 1 + $childHeight);

            continue;
         }

         $childHeight = self::scan($value, $depth + 1, $active, $heights);
         if ($childHeight === null) {
            return null;
         }

         $height = max($height, 1 + $childHeight);
      }

      // :
      return $height;
   }

   /**
    * Record one more failed attempt (used by the driver on release).
    */
   public function attempt (): static
   {
      $this->attempts++;

      // :
      return $this;
   }

   /**
    * Set the timestamp from which the job becomes due.
    *
    * @param int $timestamp Unix timestamp from which the job is due.
    */
   public function postpone (int $timestamp): static
   {
      $this->available = $timestamp;

      // :
      return $this;
   }
}
