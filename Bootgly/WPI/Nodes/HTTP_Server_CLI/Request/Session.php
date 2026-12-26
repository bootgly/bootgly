<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


use function array_key_exists;
use function bin2hex;
use function ctype_digit;
use function hash;
use function ini_get;
use function is_array;
use function is_scalar;
use function is_string;
use function random_bytes;
use function random_int;
use function serialize;
use function session_get_cookie_params;
use function strlen;
use function strpos;
use function substr;
use function unserialize;
use ErrorException;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionReference;
use RuntimeException;
use SensitiveParameter;

use Bootgly\ABI\Context;
use Bootgly\ABI\Data\Serialized;
use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\WPI\Modules\HTTP\Server\Response\Raw\Header\Cookie;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Committing;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Events;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Handler;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Session\Regenerators;


class Session
{
   use Redactable;


   // * Config
   public static string $name = 'PHPSID';
   public static bool $autoUpdateTimestamp = false;
   public static int $lifetime = 1440;
   // # Cookie
   public static int $cookieLifetime = 1440;
   public static string $cookiePath = '/';
   public static string $domain = '';
   /**
    * Transmit session cookie only over HTTPS.
    * ⚠️ Set to false in local HTTP-only development environments.
    */
   public static bool $secure = true;
   public static bool $httpOnly = true;
   /**
    * SameSite attribute for the session cookie.
    * 'Lax' protects against CSRF while allowing top-level navigations.
    * Set to 'Strict' for maximum CSRF protection.
    */
   public static string $sameSite = 'Lax';
   // # GC
   /** @var array{int,int} */
   public static array $gcProbability = [1, 20000];

   // * Data
   // ...

   private const int MAX_DEPTH = 64;
   private const int MAX_NODES = 10_000;

   // * Metadata
   private static bool $initialized = false;

   /** @var array<array-key,mixed> */
   protected array $data = [];
   protected bool $needSave = false;
   /** Whether this object loaded or successfully created its current ID. */
   protected bool $persisted = false;
   /** Opaque revision of the exact persisted snapshot loaded by this object. */
   protected null|string $revision = null;
   /** The session ID — the bearer credential of the session, masked in a debug dump. */
   #[Secret]
   public protected(set) string $id;
   /**
    * True when the supplied ID matched an existing server-issued session
    * record and its data was successfully read. Used by `Request->Session`
    * to enforce strict mode: unknown client-supplied IDs are rotated to
    * a fresh server-generated ID before any first write.
    */
   public protected(set) bool $loaded = false;
   protected bool $isSafe = true;

   // ! Tracks whether `Set-Cookie: <name>=<id>` has already been appended
   //   to the current response. Cookie issuance is deferred until the
   //   session is actually mutated (see `emit()`).
   protected bool $cookieEmitted = false;


   public function __construct (#[SensitiveParameter] string $id)
   {
      // ? Init
      if (self::$initialized === false) {
         static::init();
      }

      // ! Handler
      if (Handler::$instance === null) {
         Handler::init();
      }

      // @ Read
      $this->id = $id;

      $Handler = Handler::$instance;
      $revision = null;
      $data = $Handler instanceof Committing
         ? $Handler->fetch($id, $revision)
         : $Handler?->read($id);
      if (is_string($data)) {
         if ($Handler instanceof Committing && is_string($revision) === false) {
            throw new RuntimeException(
               'Atomic Session handlers must return a revision for every fetched record.'
            );
         }

         $decoded = self::decode($data);
         if ($decoded !== null) {
            $this->data = $decoded;
            $this->loaded = true;
            $this->persisted = true;
            $this->revision = $revision;
         }
      }

      // @ Events — session established (guarded: zero-alloc when no listeners)
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Start) && $Emitter->emit(Events::Start, $id);
   }

   /**
    * Get session data by name.
    *
    * @param string $name
    * @param mixed $default
    *
    * @return mixed
    */
   public function get (string $name, mixed $default = null): mixed
   {
      // :
      return $this->data[$name] ?? $default;
   }

   /**
    * Store data in the session.
    *
    * @param string $name
    * @param mixed $value
    */
   public function set (string $name, mixed $value): void
   {
      // @
      $this->emit();
      $this->data[$name] = $value;
      $this->needSave = true;
   }

   /**
    * Delete an item from the session.
    *
    * @param string $name
    */
   public function delete (string $name): void
   {
      // @
      $this->emit();
      unset($this->data[$name]);
      $this->needSave = true;
   }

   /**
    * Retrieve and delete an item from the session.
    *
    * @param string $name
    * @param mixed $default
    *
    * @return mixed
    */
   public function pull (string $name, mixed $default = null): mixed
   {
      // @
      $value = $this->get($name, $default);
      $this->delete($name);

      // :
      return $value;
   }

   /**
    * Store data in the session (bulk).
    *
    * @param array<array-key, mixed>|string $key
    * @param mixed $value
    */
   public function put (array|string $key, mixed $value = null): void
   {
      // ?
      if (!is_array($key)) {
         $this->set($key, $value);
         return;
      }

      // @
      $this->emit();
      foreach ($key as $k => $v) {
         $this->data[$k] = $v;
      }

      $this->needSave = true;
   }

   /**
    * Remove data from the session (bulk).
    *
    * @param array<int, array-key>|string $name
    */
   public function forget (array|string $name): void
   {
      // ?
      if (is_scalar($name)) {
         $this->delete($name);
         return;
      }

      // @
      $this->emit();
      foreach ($name as $key) {
         unset($this->data[$key]);
      }

      $this->needSave = true;
   }

   /**
    * List all the data in the session.
    *
    * @return array<array-key, mixed>
    */
   public function list (): array
   {
      // :
      return $this->data;
   }

   /**
    * Remove all data from the session.
    *
    * @return void
    */
   public function flush (): void
   {
      // @
      $this->emit();
      $this->needSave = true;
      $this->data = [];
   }

   /**
    * Regenerate the session ID to prevent session fixation attacks.
    *
    * Must be called immediately after authenticating a user or elevating privileges.
    * Destroys the old session, generates a new cryptographically random ID,
    * migrates session data and updates the Set-Cookie header on the current response.
    *
    * @return void
    */
   public function regenerate (): void
   {
      // ? Headers already flushed (e.g. after Response::open() or SSE::open()):
      //   cannot deliver the rotated Set-Cookie — refuse BEFORE revoking the old session.
      if (self::guard()) {
         throw new LogicException(
            'Cannot regenerate the session after the response headers have been committed.'
         );
      }

      // @ Destroy old session data
      $oldId = $this->id;
      $Handler = Handler::$instance;
      if ($this->persisted) {
         if (
            $Handler instanceof Committing === false
            || is_string($this->revision) === false
         ) {
            throw new RuntimeException(
               'Loaded Session handlers must implement atomic commit/revoke semantics.'
            );
         }

         $revoked = $Handler->revoke($oldId, $this->revision);
         if ($revoked === false) {
            // ! Another request already changed or revoked this authenticated snapshot.
            //   Never migrate its stale data into a fresh session ID.
            $this->invalidate();

            return;
         }
      }
      elseif ($Handler !== null) {
         $Handler->destroy($oldId);
      }

      // @ Generate new session ID
      $newId = bin2hex(random_bytes(16));
      $this->id = $newId;
      $this->needSave = true;
      $this->persisted = false;
      $this->revision = null;

      // @ Update Set-Cookie header on current response
      $name = static::resolve();
      $Cookie = new Cookie($name, $newId);
      // ? Lifetime 0 = browser-session cookie (omit Max-Age) — PHP setcookie semantics
      $Cookie->expiration = static::$cookieLifetime > 0 ? static::$cookieLifetime : null;
      $Cookie->path = static::$cookiePath;
      $Cookie->domain = static::$domain;
      $Cookie->secure = static::$secure;
      $Cookie->HTTP_only = static::$httpOnly;
      $Cookie->same_site = static::$sameSite;

      HTTP_Server_CLI::$Response->Header->Cookies->append($Cookie);
      $this->cookieEmitted = true;

      // ! Security invariants run synchronously outside the replaceable,
      //   stoppable application event bus. Ordinary observers still receive
      //   the Regenerate event below after privilege-bound state is safe.
      Regenerators::execute($this);

      // @ Events — session id rotated (guarded). Include this Session so
      //   security middleware can rotate state bound to the old privilege
      //   context without coupling Session to middleware-specific keys.
      $Emitter = Emitter::$Instance;
      $Emitter->check(Events::Regenerate)
         && $Emitter->emit(Events::Regenerate, $oldId, $newId, $this);
   }

   /**
    * Emit `Set-Cookie: <name>=<id>` on the current response exactly once.
    *
    * Called from every mutator (`set`, `put`, `delete`, `forget`, `flush`)
    * so that cookie issuance is tied to actual session usage rather than
    * mere instantiation. Read-only access to the session therefore never
    * emits `Set-Cookie`, closing the fixation + DoS surface described in
    * the Security_Audit_Report §3.
    *
    * @return void
    */
   protected function emit (): void
   {
      if ($this->cookieEmitted === true) {
         return;
      }
      if (self::guard()) {
         // ? A loaded session's ID is already held by the client cookie — allow
         //   in-place mutations without appending a futile Set-Cookie header.
         if ($this->loaded === true) {
            return;
         }

         throw new LogicException(
            'Cannot start a new session after the response headers have been committed.'
         );
      }

      $Cookie = new Cookie(static::resolve(), $this->id);
      // ? Lifetime 0 = browser-session cookie (omit Max-Age) — PHP setcookie semantics
      $Cookie->expiration = static::$cookieLifetime > 0 ? static::$cookieLifetime : null;
      $Cookie->path = static::$cookiePath;
      $Cookie->domain = static::$domain;
      $Cookie->secure = static::$secure;
      $Cookie->HTTP_only = static::$httpOnly;
      $Cookie->same_site = static::$sameSite;

      HTTP_Server_CLI::$Response->Header->Cookies->append($Cookie);
      $this->cookieEmitted = true;
   }

   /**
    * Whether the active response or its underlying exchange has already
    * committed HTTP headers onto the wire (`Response::open()`, `Stream::open()`,
    * `SSE::stream()`, or `SSE::open()`).
    */
   private static function guard (): bool
   {
      if (isSet(HTTP_Server_CLI::$Response) === false) {
         return false;
      }

      $Response = HTTP_Server_CLI::$Response;
      if ($Response->committed) {
         return true;
      }

      if (Exchange::fetch($Response)?->committed === true) {
         return true;
      }

      return isSet(HTTP_Server_CLI::$Request)
         && Exchange::fetch(HTTP_Server_CLI::$Request)?->committed === true;
   }

   /**
    * Replace the session ID without touching the storage backend or
    * emitting a Set-Cookie. Used by `Request->Session` strict mode to
    * discard an unknown client-supplied ID before any persistence.
    *
    * Cookie issuance is still deferred to `emit()` and only fires on the
    * next mutation, preserving the read-only no-Set-Cookie invariant.
    */
   public function rotate (#[SensitiveParameter] string $newId): void
   {
      // ! rotate() is the strict-mode path for an unknown, unloaded ID. If a
      //   caller applies it to persisted state, discard that state so this
      //   helper cannot migrate a stale authenticated snapshot.
      if ($this->persisted) {
         $this->data = [];
         $this->needSave = false;
      }

      $this->id = $newId;
      $this->loaded = false;
      $this->persisted = false;
      $this->revision = null;
      $this->cookieEmitted = false;
   }

   /**
    * Determine if an item exists in the session (null = false).
    *
    * @param string $name
    *
    * @return bool
    */
   public function has (string $name): bool
   {
      // :
      return isset($this->data[$name]);
   }

   /**
    * Check if an item is present, even if its value is null.
    *
    * @param string $name
    *
    * @return bool
    */
   public function check (string $name): bool
   {
      // :
      return array_key_exists($name, $this->data);
   }

   /**
    * Persist the session to the handler (or destroy it when emptied).
    *
    * Called by the server right before the response is encoded so that
    * persistence is deterministic — `__destruct` timing is GC-bound
    * (reference cycles can defer it past subsequent requests) and remains
    * only as a safety net.
    *
    * @return void
    */
   public function save (): void
   {
      // ?
      if ($this->needSave === false || Handler::$instance === null) {
         return;
      }

      try {
         // @
         if (empty($this->data)) {
            $Handler = Handler::$instance;
            if ($this->persisted) {
               if (
                  $Handler instanceof Committing === false
                  || is_string($this->revision) === false
               ) {
                  throw new RuntimeException(
                     'Loaded Session handlers must implement atomic commit/revoke semantics.'
                  );
               }

               if ($Handler->revoke($this->id, $this->revision) === false) {
                  $this->invalidate();

                  return;
               }
            }
            elseif ($Handler->destroy($this->id) === false) {
               throw new RuntimeException('Failed to destroy the Session record.');
            }
            $this->persisted = false;
            $this->revision = null;

            // @ Events — session destroyed (emptied on save) (guarded)
            $Emitter = Emitter::$Instance;
            $Emitter->check(Events::Destroy) && $Emitter->emit(Events::Destroy, $this->id);
         }
         else {
            if (self::verify($this->data) === false) {
               throw new InvalidArgumentException(
                  'Session data must contain only scalars, null, and arrays within depth and size limits.'
               );
            }

            $Handler = Handler::$instance;
            $payload = serialize($this->data);

            // ! Loaded sessions must never fall back to unconditional write().
            //   The opaque revision binds this save to the exact snapshot read,
            //   so in-place logout/downgrade and revocation both win over stale data.
            if ($Handler instanceof Committing) {
               $revision = $this->revision;
               $saved = $Handler->commit($this->id, $payload, $revision);
            }
            elseif ($this->persisted === false) {
               $saved = $Handler->write($this->id, $payload);
               if ($saved === false) {
                  throw new RuntimeException('Failed to persist the new Session record.');
               }
               $revision = null;
            }
            else {
               throw new RuntimeException(
                  'Loaded Session handlers must implement atomic commit/revoke semantics.'
               );
            }

            if ($saved === false) {
               // ! A conditional conflict means another request revoked or
               //   claimed this ID. Drop the stale snapshot and move to a new,
               //   empty ID so later application code cannot retry as create.
               $this->invalidate();

               return;
            }

            $this->persisted = true;
            $this->revision = $revision;
         }
      }
      finally {
         // ! Neither a stale conflict nor a backend exception may be retried
         //   later from __destruct() against changed global handler state.
         $this->needSave = false;
      }
   }

   /** Discard one stale snapshot and select a fresh, empty local ID. */
   private function invalidate (): void
   {
      $this->data = [];
      $this->id = bin2hex(random_bytes(16));
      $this->loaded = false;
      $this->persisted = false;
      $this->revision = null;
      $this->needSave = false;
      $this->cookieEmitted = false;
   }

   // ---

   /**
    * Resolve the active session cookie name.
    *
    * Unmounted processes and explicit `Session::$name` overrides keep their
    * configured name unchanged; mounted projects using the default `'PHPSID'`
    * receive a deterministic suffix derived from `Context::identify()` so
    * sibling projects on the same host never overwrite each other's cookie.
    */
   public static function resolve (): string
   {
      // ?: Custom name override or unmounted process
      if (static::$name !== 'PHPSID' || Context::$project === '') {
         return static::$name;
      }

      // : Mounted project with default name — deterministic 8-hex-char suffix
      $suffix = substr(hash('sha256', Context::identify()), 0, 8);

      return "PHPSID_{$suffix}";
   }

   /**
    * Init session defaults from PHP config.
    *
    * A static assigned before the first Session wins: `php.ini` fills only
    * the statics still holding their declared default, so a policy written
    * at boot (`Session::$lifetime = 604800;`) is never silently replaced by
    * `session.gc_maxlifetime` when the first session of the process starts.
    *
    * @return void
    */
   protected static function init (): void
   {
      // ! An untouched static still holds its declared default.
      $Class = new ReflectionClass(self::class);
      $untouched = static function (string $property) use ($Class): bool {
         return $Class->getStaticPropertyValue($property)
            === $Class->getProperty($property)->getDefaultValue();
      };

      // @ GC
      if (
         $untouched('gcProbability')
         && ($gcProbability = (int) ini_get('session.gc_probability'))
         && ($gcDivisor = (int) ini_get('session.gc_divisor'))
      ) {
         static::$gcProbability = [$gcProbability, $gcDivisor];
      }

      if (
         $untouched('lifetime')
         && ($gcMaxLifeTime = (int) ini_get('session.gc_maxlifetime')) > 0
      ) {
         self::$lifetime = $gcMaxLifeTime;
      }

      // @ Cookie
      $sessionCookieParams = session_get_cookie_params();
      if ($untouched('cookieLifetime')) {
         static::$cookieLifetime = $sessionCookieParams['lifetime'];
      }
      if ($untouched('cookiePath')) {
         static::$cookiePath = $sessionCookieParams['path'];
      }
      if ($untouched('domain')) {
         static::$domain = $sessionCookieParams['domain'];
      }
      // ! `secure`/`httpOnly`/`sameSite` are framework-owned (audit F-9): they
      //   are NOT sourced from `php.ini`. Stock PHP ships
      //   `session.cookie_secure` and `session.cookie_httponly` OFF, which
      //   would silently downgrade the safe class defaults (`true`/`true`),
      //   sending the session cookie over plain HTTP and exposing it to JS.
      //   HTTP-only development relaxes explicitly via `Session::$secure = false`.

      // * Metadata
      self::$initialized = true;
   }

   /**
    * Decode scalar/array-only session state without instantiating PHP classes.
    *
    * Rejects `E:` enum tokens (before `unserialize()` can invoke PHP's
    * autoloader), `O:`/`C:` objects, `S:` escaped strings, and `R:`/`r:`
    * reference tokens prior to decoding while preserving benign string values
    * containing literal marker substrings. Accepts integer root keys coerced
    * from numeric-string session keys.
    *
    * @return null|array<array-key,mixed>
    */
   private static function decode (#[SensitiveParameter] string $payload): null|array
   {
      // ? Session state is always a serialized PHP array
      if ($payload === '' || $payload[0] !== 'a') {
         return null;
      }

      // @ Fast pre-unserialize scan via ABI\Data\Serialized — only falls back
      //   to exact token stepping when marker substrings appear in the bytes
      $hasObject = strpos($payload, 'O:') !== false || strpos($payload, 'C:') !== false;
      $hasEnum = strpos($payload, 'E:') !== false;
      $hasEscaped = strpos($payload, 'S:') !== false;
      $hasReference = strpos($payload, 'R:') !== false || strpos($payload, 'r:') !== false;

      if ($hasObject || $hasEnum || $hasEscaped || $hasReference) {
         $names = Serialized::enumerate($payload);
         if (
            $names === null
            || $names[Serialized::OBJECTS] !== []
            || $names[Serialized::ENUMS] !== []
            || ($hasReference && self::refer($payload))
         ) {
            return null;
         }
      }

      try {
         $data = @unserialize($payload, [
            'allowed_classes' => false,
            'max_depth' => self::MAX_DEPTH,
         ]);
      }
      // @phpstan-ignore catch.neverThrown (an application error handler may promote warnings to ErrorException)
      catch (ErrorException) {
         return null;
      }

      if (is_array($data) === false || self::verify($data) === false) {
         return null;
      }

      // :
      return $data;
   }

   /**
    * Verify that session state contains only scalars, null, and non-cyclic
    * arrays within depth (`MAX_DEPTH`) and element (`MAX_NODES`) bounds.
    *
    * @param array<array-key,mixed> $data
    * @param array<string,true> $seen
    */
   private static function verify (
      #[SensitiveParameter] array $data,
      int $depth = 1,
      int &$nodes = 0,
      array &$seen = [],
   ): bool
   {
      if ($depth > self::MAX_DEPTH) {
         return false;
      }

      foreach ($data as $key => $value) {
         if (++$nodes > self::MAX_NODES) {
            return false;
         }

         $Reference = ReflectionReference::fromArrayElement($data, $key);
         if ($Reference !== null) {
            $id = $Reference->getId();
            if (isset($seen[$id])) {
               return false;
            }
            $seen[$id] = true;
         }

         if ($value === null || is_scalar($value)) {
            continue;
         }

         if (is_array($value) === false) {
            return false;
         }

         if (self::verify($value, $depth + 1, $nodes, $seen) === false) {
            return false;
         }
      }

      // :
      return true;
   }

   /**
    * Detect real PHP reference tokens (`R:` or `r:`) outside string literals
    * by stepping over each `s:<len>:"..."` string by its exact declared length.
    */
   private static function refer (#[SensitiveParameter] string $bytes): bool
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
         $digits = substr($bytes, $offset + 2, $start - $offset - 2);
         if (ctype_digit($digits) === false) {
            return true;
         }
         $length = (int) $digits;
         $start += 2;
         if ($length < 0 || $length > $size - $start) {
            return true;
         }

         if ($type === 's' || $type === 'E') {
            if (
               $start + $length + 2 > $size
               || $bytes[$start + $length] !== '"'
               || $bytes[$start + $length + 1] !== ';'
            ) {
               return true;
            }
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

   // ---

   /** @param array<array-key,mixed> $data */
   public function __unserialize (array $data): void
   {
      $this->isSafe = false;
   }

   public function __destruct ()
   {
      // ?
      if (!$this->isSafe) {
         return;
      }

      // @ Safety net — the server normally persists via save() pre-response
      if ($this->needSave && Handler::$instance) {
         $this->save();
      } elseif (static::$autoUpdateTimestamp && $this->persisted) {
         // ?
         if (Handler::$instance !== null) {
            Handler::$instance->touch($this->id);
         }
      }

      $this->needSave = false;

      if (random_int(1, static::$gcProbability[1]) <= static::$gcProbability[0]) {
         Handler::$instance?->purge(static::$lifetime);
      }
   }
}
