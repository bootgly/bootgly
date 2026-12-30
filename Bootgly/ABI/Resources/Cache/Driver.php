<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Cache;


use function array_change_key_case;
use function array_fill_keys;
use function enum_exists;
use function strcspn;
use function strlen;
use function strpos;
use function strtolower;
use function substr;
use function substr_count;
use function unserialize;
use ErrorException;
use RuntimeException;
use SensitiveParameter;
use Throwable;
use TypeError;

use Bootgly\ABI\Data\Serialized;
use Bootgly\ABI\Resources\Cache\Config;


/**
 * Cache driver contract.
 *
 * Concrete drivers (APCu, Database, File, Memory, Redis, Shared-memory)
 * implement one blocking backend each. Keys arriving here are already
 * namespaced by the Cache facade.
 */
abstract class Driver
{
   /**
    * Maximum nesting accepted from a stored record.
    *
    * Bounds the recursion a tampered blob can force independently of the
    * `unserialize_max_depth` ini an application is free to raise. 256 sits far
    * past any real cached graph and far below the depth that exhausts the
    * stack, so it never turns a legitimate value into a miss.
    */
   protected const int DEPTH = 256;
   /** How bytes that name no class are decoded. */
   private const array NAMELESS = ['allowed_classes' => false, 'max_depth' => self::DEPTH];
   /** Bytes from which a few tokens are read before the bytes are scanned. */
   private const int LONG = 8192;
   /** How many tokens those are: a few long texts, in a record, have no more. */
   private const int TOKENS = 10;
   /** Bytes of a sample, and how many texts end in one of a list of short ones. */
   private const int SAMPLE = 512;
   private const int SHORT = 8;
   /** Places a class may be named at that are looked at one by one. */
   private const int PLACES = 3;
   /** Bytes up to which what is only text is passed over at once. */
   private const int BRIEF = 2048;
   /**
    * Classes this driver's own record format requires — always permitted.
    *
    * A driver that wraps values in a record of its own declares that wrapper
    * here; one that stores the bare value declares nothing and so reconstructs
    * nothing the application did not ask for.
    *
    * @var array<int,string>
    */
   protected const array WRAPPERS = [];
   /**
    * Whether an enum `Config::$classes` does not name still decodes when its
    * class is already loaded.
    *
    * True keeps what the stores of 1.x always answered; a driver whose format
    * is newer sets it to false, and an enum obeys the allow-list there. In both
    * cases the name of an undeclared enum never reaches the autoloader.
    */
   protected const bool ENUMS = true;

   // * Config
   public Config $Config;

   // * Metadata
   /** @var array{allowed_classes: array<int,string>, max_depth: int} */
   private array $options;
   /** @var array<string,true> The classes of that allow-list, as keys. */
   private array $names;
   /** @var null|array<string,true> The same in lower case, built for the first name that needs it. */
   private null|array $folded = null;


   public function __construct (Config $Config)
   {
      // * Config
      $this->Config = $Config;

      // * Metadata
      // ! Deserialization is fail-closed: this driver's own record wrapper plus
      //   whatever the application declared, and nothing else — so a tampered
      //   store can never run an object-injection gadget. Built once here
      //   because decode() sits on every read path.
      $this->options = [
         'allowed_classes' => [...static::WRAPPERS, ...$Config->classes],
         'max_depth' => self::DEPTH,
      ];
      $this->names = array_fill_keys($this->options['allowed_classes'], true);
   }

   /**
    * Read a value; null on miss or expiry.
    */
   abstract public function fetch (string $key): mixed;
   /**
    * Write a value with an optional TTL (seconds, 0 = forever) and tags.
    *
    * @param array<int,string> $tags
    */
   abstract public function store (string $key, mixed $value, int $TTL = 0, array $tags = []): bool;
   /**
    * Atomically create a value only when no live key exists.
    *
    * Custom drivers fail closed until they provide a backend-native override.
    *
    * @param array<int,string> $tags
    */
   public function create (string $key, mixed $value, int $TTL = 0, array $tags = []): bool
   {
      return false;
   }
   /**
    * Atomically replace a live value only when it exactly matches the expected value.
    *
    * Custom drivers fail closed until they provide a backend-native override.
    *
    * @param array<int,string> $tags
    */
   public function swap (
      string $key,
      mixed $expected,
      mixed $value,
      int $TTL = 0,
      array $tags = [],
   ): bool
   {
      return false;
   }
   /**
    * Atomically remove a live key only when it exactly matches the expected value.
    * Custom drivers fail closed until they provide a backend-native override.
    */
   public function evict (string $key, mixed $expected): bool
   {
      return false;
   }
   /**
    * Atomically renew a live key's TTL without rewriting its value.
    * Custom drivers fail closed until they provide a backend-native override.
    */
   public function renew (string $key, int $TTL = 0): bool
   {
      return false;
   }
   /**
    * Remove one key.
    */
   abstract public function delete (string $key): bool;
   /**
    * Flush every key owned by this driver.
    */
   abstract public function clear (): bool;
   /**
    * Whether a key exists and is not expired.
    */
   abstract public function check (string $key): bool;
   /**
    * Atomically increase an integer counter, creating it at 0 when absent.
    *
    * A positive $TTL sets the entry's expiry in the same atomic step that
    * creates the counter; existing counters keep their expiry — including
    * having none (fixed-window friendly: a live window is never re-armed).
    *
    * @throws RuntimeException When the backend refuses the increment (a value
    *   that is not a counter, a TTL it cannot store, a command it does not
    *   allow) — on the drivers that can tell.
    */
   abstract public function increment (string $key, int $by = 1, int $TTL = 0): int;
   /**
    * Remaining time-to-live in seconds.
    *
    * Mirrors Redis: -2 when the key is missing or expired, -1 when it exists
    * without expiry, otherwise the seconds left.
    */
   abstract public function remain (string $key): int;
   /**
    * Drop every key carrying the given tag.
    */
   abstract public function invalidate (string $tag): bool;
   /**
    * Evict expired entries; returns the number removed.
    */
   abstract public function purge (): int;

   /**
    * Atomically decrease an integer counter.
    *
    * A positive TTL is applied when the counter is created, like `increment()`.
    */
   public function decrement (string $key, int $by = 1, int $TTL = 0): int
   {
      return $this->increment($key, -$by, $TTL);
   }

   // ---

   /**
    * Decode a stored record under this driver's deserialization allow-list.
    *
    * Answers `false` — `unserialize()`'s own failure signal — for any blob that
    * cannot be decoded, including one naming a class the allow-list refused
    * anywhere in its graph, so a tampered store reads as a miss instead of
    * raising or handing back a half-built object.
    *
    * **When it runs differs by driver, and the difference is the guarantee.**
    * `Database`, `File`, `Redis` and `Shared` hand this method the stored bytes, so nothing
    * is built until the allow-list has decided. `APCu` cannot: `apcu_fetch()`
    * deserializes inside the extension, which takes no options, so a record
    * planted as a live value has already been reconstructed by the time this
    * runs. There the allow-list decides what is handed BACK — it keeps a hostile
    * record out of the application, but it cannot stop a planted
    * `__wakeup`/`__destruct` from firing first.
    *
    * Both kinds of name are read out of the bytes, and a record that names a
    * class the allow-list refuses is a miss before anything is built. PHP alone
    * is not enough: it resolves the class of an enum through the autoloader
    * whatever `allowed_classes` says (see `ENUMS`), and where it refuses an
    * object it leaves a placeholder in the value — also inside a private
    * property or an `SplObjectStorage`, where nobody would find it.
    *
    * @param string $bytes The serialized record bytes.
    */
   protected function decode (#[SensitiveParameter] string $bytes): mixed
   {
      $options = self::NAMELESS;
      // ? A lone text is read as text, whatever it holds
      if ($bytes === '' || $bytes[0] === 's') {
         // Nothing is named
      }
      // ? A few long texts are stepped over, for less than any scan of them
      else if (
         strlen($bytes) >= self::LONG
         && substr_count($bytes, '";', self::SAMPLE, self::SAMPLE) < self::SHORT
         && ($names = Serialized::enumerate($bytes, self::TOKENS)) !== null
      ) {
         if ($names !== [[], []]) {
            if (
               $this->permit($names[Serialized::OBJECTS], Serialized::OBJECTS) === false
               || $this->permit($names[Serialized::ENUMS], Serialized::ENUMS) === false
            ) {
               return false;
            }
            $options = $this->options;
         }
      }
      // ! Three scans that cost far less than the decode they guard
      else {
         $object = strpos($bytes, 'O:');
         $enum = strpos($bytes, 'E:');
         $body = strpos($bytes, 'C:') !== false;
         if ($object !== false || $enum !== false || $body) {
            if (
               (($object !== false || $body) && $this->admit($bytes, Serialized::OBJECTS, $object, $body) === false)
               || ($enum !== false && $this->admit($bytes, Serialized::ENUMS, $enum, $body) === false)
            ) {
               return false;
            }
            $options = $this->options;
         }
      }

      try {
         $decoded = @unserialize($bytes, $options);
      }
      // @phpstan-ignore catch.neverThrown (an application error handler may promote the warning, even under `@`)
      catch (ErrorException | TypeError) {
         // ! `@` hides the warning malformed or over-deep bytes raise, but not
         //   the TypeError a forged record throws when it assigns a value a
         //   declared property cannot hold — nor a warning an application error
         //   handler already promoted into an exception. Deliberately narrow:
         //   a ParseError in a declared class's own file, an autoloader that
         //   throws, or a `__wakeup()` that raises are the application's bugs,
         //   and swallowing those would turn them into a cache that silently
         //   never hits.
         return false;
      }
      catch (Throwable $Throwable) {
         // ? Raised with no code of the application on the way: PHP itself refused
         //   what the bytes ask of a class (an enum written as an object, bytes
         //   an internal class rejects)
         if ($Throwable->getFile() === __FILE__) {
            return false;
         }

         throw $Throwable;
      }

      // :
      return $decoded;
   }

   /**
    * Whether everything of one kind a payload names may be built.
    *
    * @param string $bytes The serialized record bytes.
    * @param int $kind `Serialized::OBJECTS` or `Serialized::ENUMS`.
    * @param false|int $first Where the first `O:`, or `E:`, is.
    * @param bool $body Whether there is a `C:` in the bytes, where the body of a
    *    `Serializable` object may be.
    */
   private function admit (string $bytes, int $kind, false|int $first, bool $body): bool
   {
      // @@ Most have one or two places: this driver's own record, and a value
      $token = $kind === Serialized::ENUMS ? 'E:' : 'O:';
      for ($place = 0; $body === false && $place < self::PLACES; $place++) {
         // ?:
         if ($first === false) {
            return true;
         }
         // ? Text, as in `INFO: …`: on to the next value, where they are few
         if ($first !== 0 && $bytes[$first - 1] !== ';' && strlen($bytes) <= self::BRIEF) {
            $first = strpos($bytes, ";{$token}", $first);
            // ?:
            if ($first === false) {
               return true;
            }
            $first++;
         }
         // ? A value starts right after a `;`: anywhere else it is text
         if ($first === 0 || $bytes[$first - 1] === ';') {
            $quote = strpos($bytes, '"', $first);
            // ? Not declared, or in another case
            if (
               $quote === false
               || isSet($this->names[substr($bytes, $quote + 1, strcspn($bytes, '":', $quote + 1))]) === false
            ) {
               break;
            }
         }

         $first = strpos($bytes, $token, $first + 2);
      }

      // ?: Whatever may be a name is allowed: no need to tell which are text
      $classes = Serialized::guess($bytes, $kind, $body);
      if ($classes !== null && $this->permit($classes, $kind)) {
         return true;
      }

      // : Null is something that cannot be placed
      $names = Serialized::enumerate($bytes);

      return $names !== null && $this->permit($names[$kind], $kind);
   }

   /**
    * Whether every one of these classes may be built.
    *
    * @param array<int,string> $classes
    * @param int $kind `Serialized::OBJECTS` or `Serialized::ENUMS`.
    */
   private function permit (array $classes, int $kind): bool
   {
      $last = null;

      // @@
      foreach ($classes as $class) {
         // ? As the one before, in a list of the same
         if ($class === $last) {
            continue;
         }
         $last = $class;

         // ? Declared. Never one by one: a record may name as many as it likes
         if (isSet($this->names[$class])) {
            continue;
         }
         // ! PHP folds class-name case when it matches the allow-list
         $this->folded ??= array_change_key_case($this->names);
         if (isSet($this->folded[strtolower($class)])) {
            continue;
         }

         // ? Undeclared: only an enum already loaded, and only where it always was
         if (
            $kind === Serialized::OBJECTS
            || static::ENUMS === false
            || enum_exists($class, false) === false
         ) {
            return false;
         }
      }

      // :
      return true;
   }
}
