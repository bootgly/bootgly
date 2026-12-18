<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ACI\Queues\Drivers;


use const SOL_TCP;
use const STREAM_CLIENT_CONNECT;
use const STREAM_CLIENT_PERSISTENT;
use const TCP_NODELAY;
use function array_shift;
use function bin2hex;
use function count;
use function extension_loaded;
use function fclose;
use function fmod;
use function fread;
use function fwrite;
use function hash;
use function is_array;
use function is_int;
use function is_resource;
use function is_string;
use function preg_match;
use function random_bytes;
use function serialize;
use function socket_import_stream;
use function socket_set_option;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function substr;
use function unserialize;
use Redis as RedisClient;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use Bootgly\ABI\Data\RESP\Decoder;
use Bootgly\ABI\Data\RESP\Encoder;
use Bootgly\ACI\Queues\Driver;
use Bootgly\ACI\Queues\Job;


/**
 * Blocking Redis queue driver.
 *
 * Native by default: a blocking socket speaking RESP via the shared
 * ABI\Data\RESP codec — zero dependencies. When ext-redis is loaded it is used
 * as a faster C-path transport behind the same command() interface.
 *
 * Each queue uses atomic Lua scripts (`EVAL`) over five keys scoped by
 * `Config::$prefix` (`<project>:` by default when a project is mounted):
 * - `<prefix>queue:<q>` (ZSET, score = availability ts, member = `<20-digit-seq>:<id>` for strict same-second FIFO)
 * - `<prefix>queue:<q>:reserved` (ZSET, score = visibility deadline, member = `<20-digit-seq>:<id>` claim token)
 * - `<prefix>queue:<q>:payloads` (HASH, field = `<20-digit-seq>:<id>` claim token, value = serialized `Job`)
 * - `<prefix>queue:<q>:seq` (monotonic sequence counter)
 * - `<prefix>queue:<q>:failed` (LIST, dead-letter and quarantined corrupt payloads)
 *
 * Every state transition (`enqueue`, `reserve`, `complete`, `release`, `bury`,
 * `recover`) runs atomically inside one Lua script keyed by unique per-claim
 * `<seq>:<id>` token — zero crash windows between list/set moves, no stale-worker
 * claim theft, and no payload-byte reservation matching.
 *
 * Blocking by design: drive it from the `queue run` worker process, not the
 * async HTTP loop.
 */
class Redis extends Driver
{
   /**
    * Atomic enqueue: increment monotonic sequence, store payload under `<seq>:<id>`, add token to ready ZSET.
    * KEYS: [ready, payloads, seq] · ARGV: [available, id, payload]
    */
   private const string LUA_ENQUEUE = <<<'LUA'
local seq = redis.call('INCR', KEYS[3])
local token = string.format('%020.0f:%s', seq, ARGV[2])
redis.call('HSET', KEYS[2], token, ARGV[3])
redis.call('ZADD', KEYS[1], tonumber(ARGV[1]), token)
return 1
LUA;

   /**
    * Atomic reserve: pop earliest due member from ready ZSET, move to reserved ZSET, return `{member, payload, legacy}` (or `{}` when idle).
    * KEYS: [ready, reserved, payloads] · ARGV: [now, deadline]
    */
   private const string LUA_RESERVE = <<<'LUA'
local items = redis.call('ZRANGEBYSCORE', KEYS[1], '-inf', ARGV[1], 'LIMIT', 0, 1)
if #items == 0 then
   return {}
end
local member = items[1]
redis.call('ZREM', KEYS[1], member)
local id = string.match(member, '^%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d:(.+)$')
if id then
   local payload = redis.call('HGET', KEYS[3], member) or ''
   redis.call('ZADD', KEYS[2], tonumber(ARGV[2]), member)
   return {member, payload, 0}
end
redis.call('ZADD', KEYS[2], tonumber(ARGV[2]), member)
return {member, member, 1}
LUA;

   /**
    * Atomic migrate: upgrade a valid legacy raw-payload reserved member into a `<seq>:<id>` token in reserved+payloads.
    * KEYS: [reserved, payloads, seq] · ARGV: [rawMember, id, deadline, payload]
    */
   private const string LUA_MIGRATE = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
   return ''
end
local seq = redis.call('INCR', KEYS[3])
local token = string.format('%020.0f:%s', seq, ARGV[2])
redis.call('HSET', KEYS[2], token, ARGV[4])
redis.call('ZADD', KEYS[1], tonumber(ARGV[3]), token)
return token
LUA;

   /**
    * Atomic complete: remove claim token from reserved ZSET and delete its payload only if the claim was held.
    * KEYS: [reserved, payloads] · ARGV: [token]
    */
   private const string LUA_COMPLETE = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 1 then
   redis.call('HDEL', KEYS[2], ARGV[1])
   return 1
end
return 0
LUA;

   /**
    * Atomic release: verify claim token in reserved ZSET, rotate payload to a fresh monotonic `<seq>:<id>` in ready ZSET.
    * KEYS: [ready, reserved, payloads, seq] · ARGV: [token, id, available, payload]
    */
   private const string LUA_RELEASE = <<<'LUA'
if redis.call('ZREM', KEYS[2], ARGV[1]) == 0 then
   return 0
end
redis.call('HDEL', KEYS[3], ARGV[1])
local seq = redis.call('INCR', KEYS[4])
local nextToken = string.format('%020.0f:%s', seq, ARGV[2])
redis.call('HSET', KEYS[3], nextToken, ARGV[4])
redis.call('ZADD', KEYS[1], tonumber(ARGV[3]), nextToken)
return 1
LUA;

   /**
    * Atomic bury: verify claim token in reserved ZSET, remove it from reserved+payloads, and append payload to failed list.
    * KEYS: [reserved, payloads, failed] · ARGV: [token, payload]
    */
   private const string LUA_BURY = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 0 then
   return 0
end
redis.call('HDEL', KEYS[2], ARGV[1])
redis.call('RPUSH', KEYS[3], ARGV[2])
return 1
LUA;

   /**
    * Atomic quarantine: remove a corrupt reserved record from reserved+payloads and push raw bytes to failed list.
    * KEYS: [reserved, payloads, failed] · ARGV: [token, payload]
    */
   private const string LUA_QUARANTINE = <<<'LUA'
if redis.call('ZREM', KEYS[1], ARGV[1]) == 1 then
   redis.call('HDEL', KEYS[2], ARGV[1])
   redis.call('RPUSH', KEYS[3], ARGV[2])
   return 1
end
return 0
LUA;

   /**
    * Atomic recover: rotate expired claims from reserved ZSET back to ready ZSET under fresh `<seq>:<id>` tokens (preserving legacy serialized jobs and quarantining orphaned tokens).
    * KEYS: [ready, reserved, payloads, seq, failed] · ARGV: [now]
    */
   private const string LUA_RECOVER = <<<'LUA'
local expired = redis.call('ZRANGEBYSCORE', KEYS[2], '-inf', ARGV[1])
local recovered = 0
for _, member in ipairs(expired) do
   if redis.call('ZREM', KEYS[2], member) == 1 then
      local payload = redis.call('HGET', KEYS[3], member)
      if payload then
         redis.call('HDEL', KEYS[3], member)
         local id = string.match(member, '^%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d%d:(.+)$') or member
         local seq = redis.call('INCR', KEYS[4])
         local nextToken = string.format('%020.0f:%s', seq, id)
         redis.call('HSET', KEYS[3], nextToken, payload)
         redis.call('ZADD', KEYS[1], tonumber(ARGV[1]), nextToken)
         recovered = recovered + 1
      elseif string.match(member, '^O:%d+:"') then
         redis.call('ZADD', KEYS[1], tonumber(ARGV[1]), member)
         recovered = recovered + 1
      else
         redis.call('RPUSH', KEYS[5], member)
      end
   end
end
return recovered
LUA;


   // * Metadata
   private bool $ext = false;
   private bool $connected = false;
   private RedisClient $Client;
   /** @var resource|null */
   private $Socket = null;
   private Encoder $Encoder;
   private Decoder $Decoder;
   /**
    * Active claim tokens held by this driver instance, keyed by queue name and job id.
    *
    * @var array<string,array<string,string>>
    */
   private array $claims = [];

   /**
    * Current Unix timestamp, in whole seconds, from the Config Clock.
    */
   private int $now {
      get => $this->Config->Clock->time;
   }


   /**
    * Atomically store the job payload and add a monotonic `<seq>:<id>` entry to the ready set.
    *
    * @param string $queue Target queue name.
    * @param Job $Job Job to enqueue.
    */
   public function enqueue (string $queue, Job $Job): bool
   {
      // ! Stamp availability so delayed jobs sort after due ones
      if ($Job->available <= 0) {
         $Job->postpone($this->now);
      }

      $result = $this->command([
         'EVAL',
         self::LUA_ENQUEUE,
         3,
         $this->key($queue),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'seq'),
         $Job->available,
         $Job->id,
         serialize($Job),
      ]);

      // :
      return $result === 1;
   }

   /**
    * Atomically claim the earliest due job from the ready set into reserved (keyed by claim token).
    *
    * Legacy raw-payload entries are validated and migrated into `<seq>:<id>` claim tokens.
    * Corrupt or undecodable payloads are atomically quarantined into `<key>:failed`
    * and reported via `RuntimeException` instead of cycling `ready` ↔ `reserved`.
    *
    * @param string $queue Queue to claim from.
    */
   public function reserve (string $queue): null|Job
   {
      $now = $this->now;
      $deadline = $now + $this->Config->visibility;

      $claimed = $this->command([
         'EVAL',
         self::LUA_RESERVE,
         3,
         $this->key($queue),
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $now,
         $deadline,
      ]);

      // ? Idle queue
      if (is_array($claimed) === false || count($claimed) < 2) {
         return null;
      }

      $member = is_string($claimed[0] ?? null) ? $claimed[0] : '';
      $payload = is_string($claimed[1] ?? null) ? $claimed[1] : '';
      $flag = $claimed[2] ?? 0;
      $legacy = $flag === 1 || $flag === '1';

      // ?: Legacy raw serialized Job member in ready — validate and migrate atomically
      if ($legacy === true) {
         $Job = $payload !== '' ? $this->load($payload) : null;
         if ($Job === null || $Job->id === '') {
            $this->quarantine($queue, $member, $payload);
            $label = self::describe($member);

            throw new RuntimeException("Corrupt job record {$label} quarantined on queue {$queue}.");
         }

         $token = $this->command([
            'EVAL',
            self::LUA_MIGRATE,
            3,
            $this->key($queue, 'reserved'),
            $this->key($queue, 'payloads'),
            $this->key($queue, 'seq'),
            $member,
            $Job->id,
            $deadline,
            $payload,
         ]);
         if (is_string($token) === false || $token === '') {
            return null;
         }

         $this->claims[$queue][$Job->id] = $token;

         return $Job;
      }

      $expectedId = substr($member, 21);
      $Job = $payload !== '' ? $this->load($payload) : null;
      // ? Corrupt, missing or mismatched payload — quarantine atomically and throw
      if ($Job === null || $Job->id === '' || $Job->id !== $expectedId) {
         $this->quarantine($queue, $member, $payload);
         $label = self::describe($member);

         throw new RuntimeException("Corrupt job record {$label} quarantined on queue {$queue}.");
      }

      $this->claims[$queue][$Job->id] = $member;

      // :
      return $Job;
   }

   /**
    * Atomically acknowledge a reserved job by its claim token (returns false when not held).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to acknowledge.
    */
   public function complete (string $queue, Job $Job): bool
   {
      $token = $this->claims[$queue][$Job->id] ?? null;
      if ($token === null) {
         return false;
      }

      $removed = $this->command([
         'EVAL',
         self::LUA_COMPLETE,
         2,
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $token,
      ]);

      unset($this->claims[$queue][$Job->id]);

      // :
      return $removed === 1;
   }

   /**
    * Atomically requeue a reserved job back to ready with a later availability and one more attempt.
    *
    * Returns false (without mutating `$Job`) if the claim token is no longer in `reserved`.
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to requeue.
    * @param int $delay Seconds until the job becomes due again.
    */
   public function release (string $queue, Job $Job, int $delay = 0): bool
   {
      $token = $this->claims[$queue][$Job->id] ?? null;
      if ($token === null) {
         return false;
      }

      // ! Build an updated copy first so a missed reservation or error never mutates $Job in memory
      $Updated = clone $Job;
      $Updated->attempt();
      $Updated->postpone($this->now + $delay);

      $released = $this->command([
         'EVAL',
         self::LUA_RELEASE,
         4,
         $this->key($queue),
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'seq'),
         $token,
         $Job->id,
         $Updated->available,
         serialize($Updated),
      ]);

      unset($this->claims[$queue][$Job->id]);

      // ? Reservation already lost (reaped or never claimed)
      if ($released !== 1) {
         return false;
      }

      $Job->attempt();
      $Job->postpone($Updated->available);

      // :
      return true;
   }

   /**
    * Atomically dead-letter a reserved job onto `<key>:failed` (returns false when the claim was lost).
    *
    * @param string $queue Queue the job belongs to.
    * @param Job $Job Reserved job to dead-letter.
    */
   public function bury (string $queue, Job $Job): bool
   {
      $token = $this->claims[$queue][$Job->id] ?? null;
      if ($token === null) {
         return false;
      }

      $buried = $this->command([
         'EVAL',
         self::LUA_BURY,
         3,
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'failed'),
         $token,
         serialize($Job),
      ]);

      unset($this->claims[$queue][$Job->id]);

      // :
      return $buried === 1;
   }

   /**
    * Atomically re-ready reserved members whose visibility deadline has passed.
    *
    * @param string $queue Queue to recover stale claims for.
    */
   public function recover (string $queue): int
   {
      $count = $this->command([
         'EVAL',
         self::LUA_RECOVER,
         5,
         $this->key($queue),
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'seq'),
         $this->key($queue, 'failed'),
         $this->now,
      ]);

      // :
      return is_int($count) === true ? $count : 0;
   }

   /**
    * Number of jobs in the ready set (due or scheduled).
    *
    * @param string $queue Queue to count.
    */
   public function count (string $queue): int
   {
      $count = $this->command(['ZCARD', $this->key($queue)]);

      // :
      return is_int($count) === true ? $count : 0;
   }

   /**
    * Delete the ready, reserved, failed, payloads and sequence structures for a queue.
    *
    * @param string $queue Queue to clear.
    */
   public function clear (string $queue): bool
   {
      $this->command([
         'DEL',
         $this->key($queue),
         $this->key($queue, 'reserved'),
         $this->key($queue, 'failed'),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'seq'),
      ]);

      unset($this->claims[$queue]);

      // :
      return true;
   }

   // ---

   /**
    * Return a bounded, log-safe identifier for a member token without exposing raw payload bytes.
    */
   private static function describe (string $token): string
   {
      if (preg_match('/\A(?:\d{20}:)?[A-Za-z0-9_.-]{1,64}\z/', $token) === 1) {
         return $token;
      }

      // :
      return 'sha256:' . substr(hash('sha256', $token), 0, 16);
   }

   /**
    * Atomically move a corrupt reserved record into the dead-letter list.
    */
   private function quarantine (string $queue, string $token, string $payload): void
   {
      $this->command([
         'EVAL',
         self::LUA_QUARANTINE,
         3,
         $this->key($queue, 'reserved'),
         $this->key($queue, 'payloads'),
         $this->key($queue, 'failed'),
         $token,
         $payload,
      ]);
   }

   /**
    * Build a queue key (optionally a sub-structure), honouring the Config prefix.
    *
    * @param string $queue Queue name.
    * @param string $sub Sub-structure suffix (`reserved`, `failed`, `payloads`, `seq`) or empty for ready.
    */
   private function key (string $queue, string $sub = ''): string
   {
      $key = "{$this->Config->prefix}queue:{$queue}";

      // :
      return $sub === '' ? $key : "{$key}:{$sub}";
   }

   /**
    * Decode a stored job; null on a corrupt record.
    *
    * @param string $payload Serialized job bytes.
    */
   private function load (string $payload): null|Job
   {
      // ! Restrict deserialization to Job only — never run object-injection gadgets
      //   from a tampered store; payloads are scalars/arrays by contract
      $Job = @unserialize($payload, ['allowed_classes' => [Job::class]]);

      // :
      return $Job instanceof Job ? $Job : null;
   }

   /**
    * Run a command through the active transport (ext-redis or native socket).
    *
    * @param array<int,int|string> $arguments Command and its arguments.
    */
   private function command (array $arguments): mixed
   {
      $this->connect();

      // # ext-redis fast path
      if ($this->ext === true) {
         $command = (string) array_shift($arguments);

         $this->Client->clearLastError();

         try {
            $result = $this->Client->rawCommand($command, ...$arguments);
         }
         catch (Throwable $Throwable) {
            // ? A Redis server error leaves the stream aligned; a transport error does not
            $error = $this->Client->getLastError();
            $this->Client->clearLastError();
            if ($error === null || $error === '') {
               $this->drop();
            }

            throw $Throwable;
         }

         if ($result === false) {
            $error = $this->Client->getLastError();
            $this->Client->clearLastError();

            if ($error !== null && $error !== '') {
               throw new RuntimeException($error);
            }

            $this->drop();

            throw new RuntimeException("Redis command {$command} failed.");
         }

         return $result;
      }

      // # Native RESP path
      return $this->dispatch($arguments);
   }

   /**
    * Send one command over the native socket and read its single reply (no connect).
    *
    * @param array<int,int|string> $arguments Command and its arguments — `AUTH <password>` too, so never shown in a stack trace.
    */
   private function dispatch (#[SensitiveParameter] array $arguments): mixed
   {
      $this->write($this->Encoder->encode($arguments));

      // :
      return $this->read(1)[0];
   }

   /**
    * Write the full payload to the socket (fwrite may short-write).
    *
    * @param string $payload Encoded RESP bytes — an `AUTH <password>` too, so never shown in a stack trace.
    */
   private function write (#[SensitiveParameter] string $payload): void
   {
      $Socket = $this->Socket;
      if (is_resource($Socket) === false) {
         $this->drop();

         throw new RuntimeException('Redis socket is not connected.');
      }

      $length = strlen($payload);
      $offset = 0;

      while ($offset < $length) {
         $written = @fwrite($Socket, $offset === 0 ? $payload : substr($payload, $offset));
         if ($written === false || $written === 0) {
            $this->drop();

            throw new RuntimeException('Redis socket write failed.');
         }

         $offset += $written;
      }
   }

   /**
    * Abandon the connection so the next command reconnects on a known-clean stream.
    *
    * A command that fails mid-exchange leaves the socket holding replies nobody asked
    * for and the Decoder holding a half-parsed frame; reusing either offsets every
    * later reply from the command that asked for it — in `reserve()` that costs jobs,
    * because the ZREM reply is then read as the candidate list. Dropping the socket is
    * enough to clear both: `connect()` builds a fresh `Decoder` for every new socket.
    * The Decoder is deliberately not touched here — on the ext-redis path it is never
    * assigned.
    */
   private function drop (): void
   {
      if ($this->connected === true && $this->ext === true) {
         if ($this->Config->persistent === false) {
            try {
               @$this->Client->close();
            }
            catch (Throwable) {
               // ! Already abandoning this connection
            }
         }

         $this->connected = false;

         return;
      }

      $Socket = $this->Socket;

      if (is_resource($Socket) === true) {
         @fclose($Socket);
      }

      $this->Socket = null;
      $this->connected = false;
   }

   /**
    * Resynchronize a reused persistent stream against a token only this connection knows.
    *
    * A stream PHP hands back may still be carrying a reply its previous owner abandoned —
    * possibly one that has not arrived yet, which no amount of draining can see. `ECHO`
    * plants a landmark instead: everything read before our own token belongs to someone
    * else and is discarded, so the first real command is guaranteed to be aligned.
    */
   private function resync (): void
   {
      $Socket = $this->Socket;

      if (is_resource($Socket) === false) {
         $this->drop();

         throw new RuntimeException('Redis socket is not connected.');
      }

      $token = 'bootgly:' . bin2hex(random_bytes(8));

      $this->write($this->Encoder->encode(['ECHO', $token]));

      try {
         // @@ Read past whatever the previous owner left behind
         while (true) {
            $chunk = @fread($Socket, 16384);

            if ($chunk === false || $chunk === '') {
               throw new RuntimeException('Redis connection closed or timed out.');
            }

            foreach ($this->Decoder->decode($chunk) as $reply) {
               // ?:
               if ($reply === $token) {
                  return;
               }
            }
         }
      }
      catch (Throwable $Throwable) {
         $this->drop();

         throw $Throwable;
      }
   }

   /**
    * Read RESP replies from the socket until $count replies arrived.
    *
    * @param int $count Number of replies to read.
    *
    * @return array<int,mixed>
    */
   private function read (int $count): array
   {
      $Socket = $this->Socket;
      if (is_resource($Socket) === false) {
         $this->drop();

         throw new RuntimeException('Redis socket is not connected.');
      }

      try {
         // ! Drain any replies already buffered
         $replies = $this->Decoder->decode();

         while (count($replies) < $count) {
            $chunk = @fread($Socket, 16384);
            if ($chunk === false || $chunk === '') {
               throw new RuntimeException('Redis connection closed or timed out.');
            }

            foreach ($this->Decoder->decode($chunk) as $reply) {
               $replies[] = $reply;
            }
         }
      }
      catch (Throwable $Throwable) {
         // ! Whatever went wrong — a timeout, a closed peer, an undecodable byte — the
         //   stream is no longer known to be aligned with the commands sent on it
         $this->drop();

         throw $Throwable;
      }

      // ? More replies than commands means the stream was already offset
      if (count($replies) > $count) {
         $this->drop();

         throw new RuntimeException(
            'Redis protocol desync: ' . count($replies) . " replies for {$count} command(s)."
         );
      }

      // ? The Decoder hands `-`/`!` replies back as RuntimeException VALUES, never
      //   thrown, so an unexamined one turns a command Redis refused into a silent
      //   success — every mutating method here hard-codes `return true`. The frame is
      //   complete and the stream stays aligned, so this is raised without dropping the
      //   connection, unlike every throw above.
      foreach ($replies as $reply) {
         if ($reply instanceof Throwable) {
            throw $reply;
         }
      }

      // :
      return $replies;
   }

   /**
    * Lazily establish the connection (ext-redis when available, else a socket).
    */
   private function connect (): void
   {
      // ?
      if ($this->connected === true) {
         return;
      }

      $Config = $this->Config;

      if (extension_loaded('redis') === true) {
         $Client = new RedisClient();
         $host = $Config->secure === true ? "tls://{$Config->host}" : $Config->host;
         if ($Config->persistent === true) {
            $secure = $Config->secure === true ? '1' : '0';
            $passwordHash = hash('sha256', $Config->password);
            $persistentId = hash('sha256', "{$Config->host}:{$Config->port}:{$Config->database}:{$secure}:{$passwordHash}");
            $opened = $Client->pconnect($host, $Config->port, $Config->timeout, $persistentId);
         }
         else {
            $opened = $Client->connect($host, $Config->port, $Config->timeout);
         }
         if ($opened === false) {
            $error = $Client->getLastError();
            $Client->clearLastError();
            $detail = ($error !== null && $error !== '') ? $error : 'connection failed';

            throw new RuntimeException("Redis connect failed ({$Config->host}:{$Config->port}): {$detail}");
         }

         if ($Config->password !== '' && $Client->auth($Config->password) === false) {
            $error = $Client->getLastError();
            $Client->clearLastError();
            $detail = ($error !== null && $error !== '') ? $error : 'AUTH failed';

            throw new RuntimeException("Redis AUTH failed: {$detail}");
         }
         if (($Config->database !== 0 || $Config->persistent === true) && $Client->select($Config->database) === false) {
            $error = $Client->getLastError();
            $Client->clearLastError();
            $detail = ($error !== null && $error !== '') ? $error : 'SELECT failed';

            throw new RuntimeException("Redis SELECT failed: {$detail}");
         }

         $this->Client = $Client;
         $this->ext = true;
      }
      else {
         $scheme = $Config->secure === true ? 'tls' : 'tcp';

         // ? A persistent stream is pooled by target alone: PHP keys it on
         //   "tcp://host:port" and nothing else, so every client aimed at this
         //   endpoint is handed the same socket — the database, the password and
         //   the TLS context are all invisible to that key. A connection that
         //   needs a session of its own would then carry its state for strangers
         //   and theirs for us: one SELECT moves everybody, silently, because the
         //   reply counts stay aligned and no desync guard fires. Only a
         //   connection whose session IS the server default may share one.
         $poolable = $Config->persistent === true
            && $Config->database === 0
            && $Config->password === ''
            && $Config->secure === false;
         $flags = $poolable
            ? STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT
            : STREAM_CLIENT_CONNECT;
         $Socket = @stream_socket_client(
            "{$scheme}://{$Config->host}:{$Config->port}",
            $errno,
            $error,
            $Config->timeout,
            $flags
         );
         if ($Socket === false) {
            throw new RuntimeException("Redis connect failed ({$Config->host}:{$Config->port}): {$error}");
         }

         // ! The configured timeout is a float in seconds — pass the fractional part as
         //   microseconds, or any sub-second value collapses to "no wait at all"
         $timeout = $Config->timeout;
         stream_set_timeout($Socket, (int) $timeout, (int) (fmod($timeout, 1) * 1000000));

         // @ Disable Nagle: commands and replies are small — latency dominates.
         //   Raw TCP only: socket_import_stream() cannot represent a TLS stream —
         //   it warns and returns false, and the framework escalates that warning
         //   into an ErrorException above connect()'s own try
         if ($Config->secure === false && extension_loaded('sockets') === true) {
            $Raw = socket_import_stream($Socket);
            if ($Raw !== false) {
               @socket_set_option($Raw, SOL_TCP, TCP_NODELAY, 1);
            }
         }

         $this->Socket = $Socket;
         $this->Encoder = new Encoder();
         $this->Decoder = new Decoder();
         $this->ext = false;

         // @ Authenticate and select the database over the native protocol
         //   (dispatch, not command — connect() has not finished yet)
         try {
            // ? A stream handed over by a previous owner is not known to be
            //   aligned, and it must be realigned BEFORE anything else reads a
            //   reply: read() refuses debris — it rethrows a stranger's error
            //   frame and raises desync on a surplus one — while resync() is
            //   built to skip past exactly that. A stream this driver just
            //   opened is aligned by definition and owes no round trip here.
            if ($poolable) {
               $this->resync();
            }

            if ($Config->password !== '') {
               $this->dispatch(['AUTH', $Config->password]);
            }
            // ? Selecting only a non-zero index left a driver on db 0 — the
            //   default — trusting whatever the previous owner of a borrowed
            //   stream had selected. A pooled connect states its database.
            if ($Config->database !== 0 || $poolable) {
               $this->dispatch(['SELECT', $Config->database]);
            }
         }
         catch (Throwable $Throwable) {
            // ! A refused handshake leaves a socket that is perfectly aligned and
            //   perfectly useless — keeping it would let the next command run
            //   unauthenticated, or against the wrong database
            $this->drop();

            throw $Throwable;
         }
      }

      $this->connected = true;
   }
}
