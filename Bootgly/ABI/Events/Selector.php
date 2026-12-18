<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Events;


use const E_WARNING;
use function array_key_exists;
use function array_keys;
use function class_exists;
use function count;
use function error_clear_last;
use function error_get_last;
use function get_debug_type;
use function get_resource_type;
use function gettype;
use function intdiv;
use function is_array;
use function is_callable;
use function is_resource;
use function restore_error_handler;
use function set_error_handler;
use function str_contains;
use function str_ends_with;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_select;
use function time_nanosleep;
use ErrorException;
use StreamPollHandle;
use Throwable;
use TypeError;
use ValueError;

use Bootgly\ABI\Clock;
use Bootgly\ABI\Events\Selector\Interests;
use Bootgly\ABI\Events\Selector\Probe;
use Bootgly\ABI\Events\Selector\Reasons;
use Bootgly\ABI\Events\Selector\Refusal;
use Io\Poll\Context;
use Io\Poll\Event;
use Io\Poll\FailedHandleAddException;
use Io\Poll\FailedPollWaitException;
use Io\Poll\PollException;
use Time\Duration;


/**
 * Stream readiness with a deadline: watch streams for read and/or write
 * interest, then wait until one is ready, a deadline passes or a signal
 * arrives.
 *
 * The deadline is absolute and monotonic (`Clock::$tick`, nanoseconds), so a
 * wait that is interrupted and called again with the same deadline resumes
 * without extending it. One system call backs it: `stream_select()`.
 *
 * ```php
 * $Selector = new Selector;
 * $Selector->watch($socket, Interests::Read, payload: $Connection);
 *
 * $deadline = $Selector->Clock->tick + 5_000_000_000; // 5 s from now
 * while ($Selector->wait($deadline) === 0 && $Selector->interrupted) {
 *    pcntl_signal_dispatch();
 * }
 * foreach ($Selector->readable as $id => $Connection) {
 *    // ...
 * }
 * ```
 *
 * It only reports readiness: reading, writing, scheduling and Fibers belong
 * to the caller.
 */
final class Selector
{
   /**
    * The error number of an interrupted system call (`EINTR`) — the same on
    * Linux, macOS and the BSDs.
    */
   private const int EINTR = 4;
   /**
    * The longest single wait handed to the system, in seconds (about three
    * years): the largest timeout every supported kernel accepts.
    */
   private const int HORIZON = 100_000_000;

   // * Config
   /**
    * The clock deadlines are measured on (`$tick`); a system Clock unless one
    * is given.
    */
   public private(set) Clock $Clock;

   // * Data
   /**
    * The streams watched for read interest, by id (`(int) $stream`).
    *
    * @var array<int,resource>
    */
   public private(set) array $reads = [];
   /**
    * The streams watched for write interest, by id (`(int) $stream`).
    *
    * @var array<int,resource>
    */
   public private(set) array $writes = [];
   /**
    * The payload of each stream watched for read interest, by id.
    *
    * @var array<int,mixed>
    */
   private array $reading = [];
   /**
    * The payload of each stream watched for write interest, by id.
    *
    * @var array<int,mixed>
    */
   private array $writing = [];

   // * Metadata
   /**
    * The payloads of the streams the last `wait()` found ready to read, by
    * stream id. A snapshot: it changes only on the next `wait()`.
    *
    * @var array<int,mixed>
    */
   public private(set) array $readable = [];
   /**
    * The payloads of the streams the last `wait()` found ready to write, by
    * stream id. A snapshot: it changes only on the next `wait()`.
    *
    * @var array<int,mixed>
    */
   public private(set) array $writable = [];
   /**
    * Whether a signal cut the last `wait()` short. Dispatch the pending
    * signals and wait again with the same deadline to resume.
    */
   public private(set) bool $interrupted = false;
   // ! Cached availability of PHP 8.6's native `Io\Poll\Context`
   private static null|bool $pollable = null;


   /**
    * Create a Selector watching nothing.
    *
    * @param null|Clock $Clock The clock deadlines are measured on; a system Clock by default.
    */
   public function __construct (null|Clock $Clock = null)
   {
      // * Config
      $this->Clock = $Clock ?? new Clock;
   }

   /**
    * Watch a stream for one interest. Watching it again for the same
    * interest replaces its payload; call it once per interest to watch a
    * stream for both.
    *
    * The stream is checked once, when first watched: a stream the system
    * cannot wait on is refused here. One that stops being waitable later — a
    * filter attached after `watch()`, for one — is refused at `wait()`
    * (`Reasons::Failure`).
    *
    * @param resource $Stream An open stream with a descriptor (socket, pipe, file, terminal).
    * @param Interests $Interest What to watch the stream for.
    * @param mixed $payload What the ready sets carry for this stream; the stream itself by default.
    *
    * @throws Refusal `Reasons::Invalid` (not an open stream),
    *    `Reasons::Unselectable` (no descriptor to wait on),
    *    `Reasons::Overflow` (descriptor beyond the `select()` limit) or
    *    `Reasons::Failure`.
    */
   public function watch (mixed $Stream, Interests $Interest = Interests::Read, mixed $payload = null): void
   {
      // ? Not an open stream (a closed one is not a resource any more)
      if (is_resource($Stream) === false || str_ends_with(get_resource_type($Stream), 'stream') === false) {
         $type = get_debug_type($Stream);

         throw new Refusal(
            Reasons::Invalid,
            "Selector cannot watch a value of type `$type`: an open stream is required."
         );
      }

      $id = (int) $Stream;

      // ? Checked once, on its first admission
      if (isSet($this->reads[$id]) === false && isSet($this->writes[$id]) === false) {
         $this->probe($Stream, $id);
      }

      // @
      if ($Interest === Interests::Read) {
         $this->reads[$id] = $Stream;
         $this->reading[$id] = $payload ?? $Stream;
      }
      else {
         $this->writes[$id] = $Stream;
         $this->writing[$id] = $payload ?? $Stream;
      }
   }

   /**
    * Stop watching a stream — for one interest, or for both when none is
    * given. A stream already closed can still be forgotten.
    *
    * @param resource|closed-resource $Stream The stream given to `watch()`.
    * @param null|Interests $Interest The interest to drop; both by default.
    *
    * @return bool Whether the stream was watched for that interest.
    */
   public function forget (mixed $Stream, null|Interests $Interest = null): bool
   {
      // ?: Only a stream — open or already closed — has an id to look up
      if (str_starts_with(gettype($Stream), 'resource') === false) {
         return false;
      }

      $id = (int) $Stream;
      $forgotten = false;

      // @
      if ($Interest !== Interests::Write && isSet($this->reads[$id])) {
         unset($this->reads[$id], $this->reading[$id]);

         $forgotten = true;
      }
      if ($Interest !== Interests::Read && isSet($this->writes[$id])) {
         unset($this->writes[$id], $this->writing[$id]);

         $forgotten = true;
      }

      // :
      return $forgotten;
   }

   /**
    * Wait until a watched stream is ready, the deadline passes or a signal
    * arrives, and fill the ready sets (`$readable`, `$writable`).
    *
    * The answer tells the three apart: a positive count means streams are
    * ready; zero with `$interrupted` set means a signal arrived first; zero
    * without it means the deadline passed.
    *
    * With nothing watched, a deadline makes it a plain interruptible sleep.
    *
    * An exception thrown by an asynchronous signal handler
    * (`pcntl_async_signals(true)`) during the wait is not caught, whatever
    * its class: it reaches the caller.
    *
    * One wait lasts at most 100,000,000 seconds (about 3.17 years): with a
    * deadline further away than that the answer is zero, `$interrupted`
    * unset, before the deadline — wait again with the same deadline.
    *
    * @param null|int $deadline When to give up, on the monotonic clock
    *    (`$Selector->Clock->tick`, nanoseconds). `null` waits indefinitely; a
    *    deadline that is not in the future — `0`, for one — polls without
    *    waiting.
    *
    * @throws Refusal `Reasons::Closed` (watched streams were closed without
    *    `forget()`; they were dropped, so the next wait runs on the rest),
    *    `Reasons::Empty` (nothing watched and no deadline) or
    *    `Reasons::Failure`.
    *
    * @return int How many ready entries the two sets hold.
    */
   public function wait (null|int $deadline = null): int
   {
      // * Metadata
      $this->readable = [];
      $this->writable = [];
      $this->interrupted = false;

      // ! Timeout: what is left until the deadline, or null to block
      $seconds = null;
      $nanoseconds = 0;
      if ($deadline !== null) {
         $remaining = $deadline - $this->Clock->tick;

         $seconds = 0;
         if ($remaining > 0) {
            $seconds = intdiv($remaining, 1_000_000_000);
            $nanoseconds = $remaining % 1_000_000_000;

            // ? Beyond the horizon: the remainder is dropped with it, so
            //   rounding it up can never carry past what the system takes.
            if ($seconds >= self::HORIZON) {
               $seconds = self::HORIZON;
               $nanoseconds = 0;
            }
         }
      }

      // ! `stream_select()` rewrites each set with its ready subset, so it
      //   works on copies; an empty set is handed over as null.
      $read = $this->reads ?: null;
      $write = $this->writes ?: null;
      $except = null;

      // ? Nothing watched
      if ($read === null && $write === null) {
         if ($seconds === null) {
            throw new Refusal(
               Reasons::Empty,
               'Selector watches no stream and was given no deadline: the wait could never return.'
            );
         }

         // @ A plain sleep until the deadline, cut short by a signal
         if ($seconds > 0 || $nanoseconds > 0) {
            $this->interrupted = is_array(time_nanosleep($seconds, $nanoseconds));
         }

         // :
         return 0;
      }

      // ! Microseconds rounded up: a wait that times out never ends before
      //   the deadline, so a caller looping on it cannot spin.
      $microseconds = null;
      if ($seconds !== null) {
         $microseconds = intdiv($nanoseconds + 999, 1_000);

         if ($microseconds === 1_000_000) {
            $seconds++;
            $microseconds = 0;
         }
      }

      // ? A stream closed while still watched. PHP raises the error for it
      //   only after `select()` returns — it would sit out the whole wait
      //   first (forever, without a deadline) — so a wait that can block
      //   looks for closed streams before it starts.
      $closed = $seconds === 0 && $microseconds === 0
         ? []
         : $this->sweep();

      // @
      $selected = false;
      if ($closed === []) {
         try {
            $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
         }
         catch (TypeError | ValueError | ErrorException $Throwable) {
            // ? Only what the call itself raises is caught: an exception an
            //   asynchronous signal handler threw belongs to the caller,
            //   whatever its class
            if ($this->attribute($Throwable) === false) {
               throw $Throwable;
            }
            // ...a poll finds its closed streams below.
         }
      }

      if ($selected === false) {
         $closed = $closed ?: $this->sweep();
         if ($closed !== []) {
            $count = count($closed);

            throw new Refusal(
               Reasons::Closed,
               "Selector dropped $count stream(s) closed while still watched: forget a stream before closing it.",
               $closed
            );
         }

         // ! PHP reports an interrupted wait and a failed one as the same
         //   false. A retry without waiting tells them apart: the watched
         //   set is intact, so it only fails again when the set itself is
         //   refused.
         $this->interrupted = true;

         $read = $this->reads ?: null;
         $write = $this->writes ?: null;
         $except = null;
         $error = '';

         error_clear_last();
         try {
            $selected = @stream_select($read, $write, $except, 0, 0);
         }
         catch (TypeError | ValueError | ErrorException $Throwable) {
            // ? A signal handler's own exception, not the call's
            if ($this->attribute($Throwable) === false) {
               throw $Throwable;
            }

            $selected = false;
            $error = $Throwable->getMessage();
         }

         if ($selected === false) {
            $error = $error ?: (error_get_last()['message'] ?? 'no error reported');

            // ?: Another signal raced the retry
            if ($this->check($error)) {
               return 0;
            }

            throw new Refusal(
               Reasons::Failure,
               "Selector could not wait on the watched streams: $error."
            );
         }
      }

      // @ Ready streams → their payloads. With asynchronous signals a
      //   handler may run right after the system call returns and forget a
      //   stream that was ready: it is not reported.
      $ready = 0;
      if ($read) {
         foreach ($read as $id => $Stream) {
            if (isSet($this->reading[$id])) {
               $this->readable[$id] = $this->reading[$id];

               $ready++;
            }
         }
      }
      if ($write) {
         foreach ($write as $id => $Stream) {
            if (isSet($this->writing[$id])) {
               $this->writable[$id] = $this->writing[$id];

               $ready++;
            }
         }
      }

      // :
      return $ready;
   }

   /**
    * Check whether a `stream_select()` error message reports an interrupted
    * system call.
    */
   private function check (string $error): bool
   {
      $number = self::EINTR;

      // :
      return str_contains($error, "Unable to select [$number]");
   }

   /**
    * Probe one stream without waiting, so a stream the system cannot wait on
    * is refused at registration.
    *
    * PHP resource ids are not descriptor numbers, and counting the watched
    * streams cannot tell a descriptor at or above `FD_SETSIZE`: only the
    * system call itself can.
    *
    * @param resource $Stream
    *
    * @throws Refusal
    */
   private function probe (mixed $Stream, int $id): void
   {
      $error = '';

      // @@ A signal can race even a wait of zero: try twice
      for ($attempt = 0; $attempt < 2; $attempt++) {
         $read = [$Stream];
         $write = null;
         $except = null;

         error_clear_last();
         try {
            $selected = @stream_select($read, $write, $except, 0, 0);
         }
         catch (TypeError | ValueError | ErrorException $Throwable) {
            // ? A signal handler's own exception, not the call's
            if ($this->attribute($Throwable) === false) {
               throw $Throwable;
            }
            if ($Throwable instanceof ValueError) {
               throw new Refusal(
                  Reasons::Unselectable,
                  "Selector cannot watch stream #$id: it has no descriptor the system can wait on.",
                  [$id]
               );
            }

            $selected = false;
            $error = $Throwable->getMessage();
         }

         // ?:
         if ($selected !== false) {
            return;
         }

         $error = $error ?: (error_get_last()['message'] ?? 'no error reported');

         // ? Only an interruption is worth another attempt
         if ($this->check($error) === false) {
            break;
         }
      }

      // ? Descriptor at or above FD_SETSIZE
      if (str_contains($error, 'FD_SETSIZE')) {
         throw new Refusal(
            Reasons::Overflow,
            "Selector cannot watch stream #$id: its descriptor is beyond what select() takes in this PHP build (FD_SETSIZE) — the process holds too many open descriptors.",
            [$id]
         );
      }

      throw new Refusal(
         Reasons::Failure,
         "Selector could not probe stream #$id: $error.",
         [$id]
      );
   }

   /**
    * Tell whether `$Throwable` was raised by this class's own
    * `stream_select()` call — by the function itself, or by an error
    * handler that turned one of its warnings into an exception — and not by
    * an asynchronous signal handler that ran during the wait. Both run with
    * the call still on the stack, so its presence there tells nothing.
    */
   private function attribute (Throwable $Throwable): bool
   {
      // ?: Thrown by the function: it is the innermost frame, called here
      $frame = $Throwable->getTrace()[0] ?? null;
      if (
         $frame !== null
         && $frame['function'] === 'stream_select'
         && isSet($frame['class']) === false
         && ($frame['file'] ?? '') === __FILE__
      ) {
         return true;
      }

      // : A warning of the call, as an error handler reports it
      return $Throwable instanceof ErrorException
         && str_starts_with($Throwable->getMessage(), 'stream_select()');
   }
   /**
    * Drop every watched stream that was closed.
    *
    * @return array<int> The ids dropped.
    */
   private function sweep (): array
   {
      $closed = [];

      // @@
      foreach ($this->reads as $id => $Stream) {
         if (is_resource($Stream) === false) {
            unset($this->reads[$id], $this->reading[$id]);

            $closed[$id] = true;
         }
      }
      foreach ($this->writes as $id => $Stream) {
         if (is_resource($Stream) === false) {
            unset($this->writes[$id], $this->writing[$id]);

            $closed[$id] = true;
         }
      }

      // :
      return array_keys($closed);
   }

   /**
    * Wait for read and/or write readiness on `$reads` and `$writes` without an
    * `FD_SETSIZE` ceiling on PHP 8.6+ (`Io\Poll`), keeping array keys as
    * `stream_select()` does.
    *
    * Runs `stream_select()` on small sets below `FD_SETSIZE` (and everywhere
    * before PHP 8.6) so zero-time readiness probes keep `select()` cost and
    * still trigger OpenSSL `SSL_pending()` surfacing; switches to an `Io\Poll`
    * context automatically when the set has 1 024+ descriptors or when
    * `stream_select()` fails on `FD_SETSIZE`.
    *
    * @param array<int|string,resource> $reads
    * @param array<int|string,resource> $writes
    * @param null|int $seconds Maximum whole seconds to wait, or `null` to wait indefinitely.
    * @param int $microseconds Sub-second wait timeout.
    * @param bool $interrupted Set to true when a signal interrupted the wait.
    *
    * @return int|false Number of ready entries across `$reads` and `$writes` (`0` on timeout), or `false` on interruption/failure.
    */
   public static function poll (
      array &$reads,
      array &$writes = [],
      null|int $seconds = 0,
      int $microseconds = 0,
      bool &$interrupted = false,
   ): int|false
   {
      $interrupted = false;

      // ?: Nothing watched: no syscall needed (stream_select refuses empty sets)
      if ($reads === [] && $writes === []) {
         return 0;
      }
      // ?: Reject invalid timeouts uniformly across stream_select() and Io\Poll paths
      if (
         ($seconds !== null && ($seconds < 0 || $microseconds < 0))
         || ($seconds === null && $microseconds !== 0)
      ) {
         return false;
      }

      $canPoll = self::$pollable ??= class_exists(Context::class);
      if ($canPoll && (count($reads) >= 1024 || count($writes) >= 1024)) {
         return self::collect($reads, $writes, $seconds, $microseconds, $interrupted, false);
      }

      $read = $reads ?: null;
      $write = $writes ?: null;
      $except = null;
      $overflow = false;

      $Previous = set_error_handler(
         static function (
            int $level,
            string $message,
            string $file,
            int $line,
         ) use ($canPoll, &$interrupted, &$overflow, &$Previous): bool {
            if (
               $level === E_WARNING
               && str_contains($message, 'stream_select()')
            ) {
               if ($canPoll && str_contains($message, 'FD_SETSIZE')) {
                  $overflow = true;

                  return true;
               }
               if (
                  str_contains($message, 'Unable to select [4]')
                  || str_contains($message, 'Interrupted system call')
               ) {
                  $interrupted = true;

                  return true;
               }
            }

            if (is_callable($Previous)) {
               return $Previous($level, $message, $file, $line) !== false;
            }

            return false;
         }
      );
      try {
         $selected = @stream_select($read, $write, $except, $seconds, $microseconds);
      }
      catch (TypeError | ValueError $Throwable) {
         // ? Only failures raised solely by stream_select() itself (including
         //   PHP 8.6's closed-stream ValueError->TypeError chain) become false;
         //   async signal or `$Previous` error handler exceptions propagate
         if (Probe::attribute($Throwable, __FILE__, 'stream_select', chained: true)) {
            return false;
         }

         throw $Throwable;
      }
      finally {
         restore_error_handler();
      }

      if ($overflow) {
         return self::collect($reads, $writes, $seconds, $microseconds, $interrupted, true);
      }
      if ($selected === false) {
         return false;
      }

      $reads = $read ?? [];
      $writes = $write ?? [];

      return $selected;
   }
   /**
    * Execute one-shot readiness polling through `Io\Poll` when descriptors
    * meet or exceed `FD_SETSIZE`.
    *
    * @param array<int|string,resource> $reads
    * @param array<int|string,resource> $writes
    */
   private static function collect (
      array &$reads,
      array &$writes,
      null|int $seconds,
      int $microseconds,
      bool &$interrupted,
      bool $surfaced = false,
   ): int|false
   {
      try {
         $Context = new Context;
      }
      catch (PollException $Exception) {
         if (Probe::attribute($Exception, __FILE__, '__construct', Context::class) === false) {
            throw $Exception;
         }

         return false;
      }

      /** @var array<int,array{stream:resource,readKeys?:list<int|string>,writeKeys?:list<int|string>}> $entries */
      $entries = [];
      $readyReads = [];
      $readyWrites = [];
      $ready = 0;

      // @@ Deduplicate streams for Io\Poll while preserving every caller key per interest
      foreach ($reads as $key => $Stream) {
         if (
            is_resource($Stream) === false
            || str_ends_with(get_resource_type($Stream), 'stream') === false
         ) {
            return false;
         }
         $id = (int) $Stream;
         $entries[$id]['stream'] = $Stream;
         $entries[$id]['readKeys'][] = $key;
      }
      foreach ($writes as $key => $Stream) {
         if (
            is_resource($Stream) === false
            || str_ends_with(get_resource_type($Stream), 'stream') === false
         ) {
            return false;
         }
         $id = (int) $Stream;
         $entries[$id]['stream'] = $Stream;
         $entries[$id]['writeKeys'][] = $key;
      }

      // @ TLS: when `stream_select()` was bypassed (1 024+ descriptors in one
      //   set), OpenSSL decrypted bytes (`SSL_pending()`) are invisible to
      //   `Io\Poll`. Surface any crypto read stream whose PHP buffer is empty.
      if ($surfaced === false) {
         $crypto = [];
         foreach ($entries as $entry) {
            if (array_key_exists('readKeys', $entry) === false) {
               continue;
            }
            try {
               $meta = stream_get_meta_data($entry['stream']);
            }
            catch (TypeError $Throwable) {
               // ? Closed by an async signal handler between the loop above and here
               if (Probe::attribute($Throwable, __FILE__, 'stream_get_meta_data')) {
                  return false;
               }

               throw $Throwable;
            }
            if (isSet($meta['crypto']) && $meta['unread_bytes'] === 0) {
               $crypto[] = $entry['stream'];
            }
         }
         if ($crypto !== []) {
            Probe::surface($crypto);
         }
      }

      $watched = 0;
      foreach ($entries as $id => $entry) {
         $events = [];
         if (array_key_exists('readKeys', $entry)) {
            $events[] = Event::Read;
         }
         if (array_key_exists('writeKeys', $entry)) {
            $events[] = Event::Write;
         }

         try {
            @$Context->add(new StreamPollHandle($entry['stream']), $events, $id);
            $watched++;
         }
         catch (FailedHandleAddException $Exception) {
            if (
               Probe::attribute($Exception, __FILE__, 'add', Context::class) === false
               && Probe::attribute($Exception, __FILE__, '__construct', StreamPollHandle::class) === false
            ) {
               throw $Exception;
            }
            if ($Exception->getCode() !== FailedHandleAddException::ERROR_NOSUPPORT) {
               return false;
            }

            // ? Kernel EPERM (ERROR_NOSUPPORT): regular files and non-pollable
            //   character devices (e.g. /dev/null, STDIN </dev/null, php://temp)
            //   are always ready under select(); reject directories and others.
            if (Probe::classify($entry['stream']) === false) {
               return false;
            }

            if (array_key_exists('readKeys', $entry)) {
               foreach ($entry['readKeys'] as $key) {
                  $readyReads[$key] = $entry['stream'];
               }
               $ready++;
            }
            if (array_key_exists('writeKeys', $entry)) {
               foreach ($entry['writeKeys'] as $key) {
                  $readyWrites[$key] = $entry['stream'];
               }
               $ready++;
            }
         }
         catch (PollException $Exception) {
            if (
               Probe::attribute($Exception, __FILE__, 'add', Context::class) === false
               && Probe::attribute($Exception, __FILE__, '__construct', StreamPollHandle::class) === false
            ) {
               throw $Exception;
            }

            return false;
         }
         catch (TypeError | ValueError $Throwable) {
            if (
               Probe::attribute($Throwable, __FILE__, '__construct', StreamPollHandle::class) === false
               && Probe::attribute($Throwable, __FILE__, 'add', Context::class) === false
            ) {
               throw $Throwable;
            }

            return false;
         }
      }

      if ($watched > 0) {
         $Timeout = null;
         if ($ready > 0) {
            $Timeout = Duration::fromNanoseconds(0);
         }
         else if ($seconds !== null) {
            $secs = $seconds + intdiv($microseconds, 1_000_000);
            $Timeout = $secs >= self::HORIZON
               ? Duration::fromNanoseconds(self::HORIZON * 1_000_000_000)
               : Duration::fromNanoseconds($secs * 1_000_000_000 + ($microseconds % 1_000_000) * 1_000);
         }

         try {
            $Ready = $Context->wait($Timeout);
         }
         catch (FailedPollWaitException $Exception) {
            if (Probe::attribute($Exception, __FILE__, 'wait', Context::class) === false) {
               throw $Exception;
            }
            if ($Exception->getCode() === FailedPollWaitException::ERROR_INTERRUPTED) {
               $interrupted = true;
            }

            return false;
         }

         foreach ($Ready as $Watcher) {
            /** @var int $id */
            $id = $Watcher->getData();
            $entry = $entries[$id];
            $hangup = $Watcher->hasTriggered(Event::HangUp) || $Watcher->hasTriggered(Event::Error);

            if (
               array_key_exists('readKeys', $entry)
               && ($hangup || $Watcher->hasTriggered(Event::Read))
            ) {
               foreach ($entry['readKeys'] as $key) {
                  $readyReads[$key] = $entry['stream'];
               }
               $ready++;
            }
            if (
               array_key_exists('writeKeys', $entry)
               && ($hangup || $Watcher->hasTriggered(Event::Write))
            ) {
               foreach ($entry['writeKeys'] as $key) {
                  $readyWrites[$key] = $entry['stream'];
               }
               $ready++;
            }
         }
      }

      $reads = $readyReads;
      $writes = $readyWrites;

      return $ready;
   }
}
