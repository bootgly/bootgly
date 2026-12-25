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


use function count;
use function str_contains;
use function strcasecmp;
use function strlen;
use function strpos;
use function substr;
use function unserialize;
use ErrorException;
use RuntimeException;
use Throwable;
use TypeError;
use UnexpectedValueException;

use Bootgly\ABI\Data\Serialized;
use Bootgly\ACI\Queues\Config;


/**
 * Queue driver contract.
 *
 * Concrete drivers (File, Redis) implement one blocking backend each, scoped by
 * queue name. Delivery is at-least-once: reserve() atomically claims a job with
 * a visibility timeout; complete() acks it; release() requeues it (retry); bury()
 * dead-letters it; recover() returns claims left stale past the visibility timeout.
 */
abstract class Driver
{
   /**
    * Maximum nesting accepted when decoding a serialized job record.
    */
   protected const int DEPTH = 256;

   // * Config
   public Config $Config;


   /**
    * Bind the configuration shared by every driver operation.
    *
    * @param Config $Config Shared queue configuration.
    */
   public function __construct (Config $Config)
   {
      // * Config
      $this->Config = $Config;
   }

   /**
    * Enqueue a job onto a queue.
    *
    * @param string $queue Target queue name.
    * @param Job $Job Job to enqueue.
    */
   abstract public function enqueue (string $queue, Job $Job): bool;
   /**
    * Atomically claim the next due job (visibility timeout applies); null when idle.
    *
    * @param string $queue Queue to claim from.
    */
   abstract public function reserve (string $queue): null|Job;
   /**
    * Acknowledge a finished job (remove it).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to acknowledge.
    */
   abstract public function complete (string $queue, Job $Job): bool;
   /**
    * Requeue a job, becoming due again after $delay seconds (retry/backoff).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to requeue.
    * @param int $delay Seconds until the job becomes due again.
    */
   abstract public function release (string $queue, Job $Job, int $delay = 0): bool;
   /**
    * Move a job to the dead-letter store (terminal failure).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to dead-letter.
    */
   abstract public function bury (string $queue, Job $Job): bool;
   /**
    * Release claims left reserved past the visibility timeout; returns the count recovered.
    *
    * @param string $queue Queue to recover stale claims for.
    */
   abstract public function recover (string $queue): int;
   /**
    * Number of jobs ready (not counting reserved/failed).
    *
    * @param string $queue Queue to count.
    */
   abstract public function count (string $queue): int;
   /**
    * Remove every job (ready, reserved and failed) for a queue.
    *
    * @param string $queue Queue to clear.
    */
   abstract public function clear (string $queue): bool;

   /**
    * Extend the active reservation lease for a reserved job.
    *
    * `false` means only that the lease was lost. Drivers that do not support
    * lease renewal throw `RuntimeException`.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to renew.
    *
    * @throws RuntimeException When this driver does not support lease renewal.
    */
   public function renew (string $queue, Job $Job): bool
   {
      $driver = static::class;

      throw new RuntimeException("Queue driver {$driver} does not support lease renewal.");
   }

   /**
    * Enumerate known queue names managed by this driver, or `null` when the
    * backend cannot enumerate queues.
    *
    * @return null|list<string>
    */
   public function list (): null|array
   {
      // :
      return null;
   }

   // ---

   /**
    * Decode serialized job bytes under a strict pre-unserialize allow-list.
    *
    * Rejects any `E:` enum token (before `unserialize()` can invoke the
    * autoloader), any `C:` `Serializable` body, any `S:` escaped string, and
    * any object class other than `Job`, and confirms that the restored
    * `Job::$payload` contains only scalars, null and arrays.
    *
    * @param string $bytes Serialized job bytes.
    */
   protected function decode (string $bytes): null|Job
   {
      // ? Empty bytes or anything whose root token is not an object (`O:`)
      if ($bytes === '' || $bytes[0] !== 'O') {
         return null;
      }

      // @ Fast pre-unserialize scan via ABI\Data\Serialized; falls back to exact
      //   token enumeration when payload text mimics `O:`/`E:`/`C:`/`S:`/`R:`/`r:` markers
      $hasBody = str_contains($bytes, 'C:');
      $hasEscaped = str_contains($bytes, 'S:');
      $hasReference = str_contains($bytes, 'R:') || str_contains($bytes, 'r:');
      $enums = Serialized::guess($bytes, Serialized::ENUMS, $hasBody);
      $objects = Serialized::guess($bytes, Serialized::OBJECTS, $hasBody);

      $safe = $hasBody === false
         && $hasEscaped === false
         && $hasReference === false
         && $enums === []
         && $objects !== null
         && count($objects) === 1
         && strcasecmp($objects[0], Job::class) === 0;

      if ($safe === false) {
         $names = Serialized::enumerate($bytes);
         if (
            $names === null
            || $names[Serialized::ENUMS] !== []
            || count($names[Serialized::OBJECTS]) !== 1
            || strcasecmp($names[Serialized::OBJECTS][0], Job::class) !== 0
            || ($hasReference && self::detect($bytes))
         ) {
            return null;
         }
      }

      try {
         $Job = @unserialize($bytes, [
            'allowed_classes' => [Job::class],
            'max_depth' => self::DEPTH,
         ]);
      }
      // @phpstan-ignore catch.neverThrown (Job::__unserialize throws UnexpectedValueException; PHP internal errors and error handlers raise Throwable)
      catch (Throwable $Throwable) {
         if (
            $Throwable instanceof ErrorException
            || $Throwable instanceof TypeError
            || $Throwable instanceof UnexpectedValueException
            || $Throwable->getFile() === __FILE__
         ) {
            return null;
         }

         throw $Throwable;
      }

      if ($Job instanceof Job === false) {
         return null;
      }

      // :
      return $Job;
   }

   /**
    * Detect real PHP reference tokens (`R:` or `r:`) outside string literals.
    *
    * Wire job payloads never require PHP references; rejecting them before
    * `unserialize()` blocks reference-DAG payloads while preserving benign
    * string values containing literal `R:`/`r:` substrings.
    */
   private static function detect (string $bytes): bool
   {
      $size = strlen($bytes);
      $offset = 0;

      // @@ Step token-by-token over string lengths
      while ($offset < $size) {
         $type = $bytes[$offset];

         if ($type === 'R' || $type === 'r') {
            return true;
         }

         if ($type !== 's' && $type !== 'O' && $type !== 'E' && $type !== 'C') {
            $close = match ($type) {
               'i', 'N', 'b', 'd' => ';',
               'a' => '{',
               '}' => '}',
               default => null,
            };
            $end = $close === null ? false : strpos($bytes, $close, $offset);
            if ($end === false) {
               return true;
            }
            $offset = $end + 1;

            continue;
         }

         $start = $offset + 2 > $size ? false : strpos($bytes, ':"', $offset + 2);
         if ($start === false || $start === $offset + 2) {
            return true;
         }
         $length = (int) substr($bytes, $offset + 2, $start - $offset - 2);
         $start += 2;
         if ($length < 0 || $length > $size - $start) {
            return true;
         }

         if ($type === 's' || $type === 'E') {
            $offset = $start + $length + 2;

            continue;
         }

         $offset = strpos($bytes, '{', $start + $length);
         if ($offset === false) {
            return true;
         }
         $offset++;
      }

      // :
      return false;
   }
}
