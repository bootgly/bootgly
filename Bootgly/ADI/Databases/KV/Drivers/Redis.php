<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\KV\Drivers;


use const SOL_TCP;
use const TCP_NODELAY;
use function array_shift;
use function count;
use function ctype_digit;
use function extension_loaded;
use function feof;
use function fread;
use function fwrite;
use function is_array;
use function is_int;
use function is_resource;
use function is_scalar;
use function is_string;
use function microtime;
use function min;
use function socket_import_stream;
use function socket_set_option;
use function str_starts_with;
use function stream_get_meta_data;
use function strtolower;
use function substr;
use RuntimeException;
use Throwable;
use WeakMap;

use Bootgly\ABI\Data\RESP\Decoder;
use Bootgly\ABI\Data\RESP\Decoder\Push;
use Bootgly\ABI\Data\RESP\Encoder;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ADI\Database\Config;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Database\Operation as DatabaseOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Operation\Result;
use Bootgly\ADI\Databases\KV\Driver;
use Bootgly\ADI\Databases\KV\Operation;


/**
 * Async, event-loop Redis driver (RESP over the DBAL connection pool).
 *
 * The non-blocking counterpart to the blocking cache driver: it drives one
 * RESP command per Operation through the same `Connection`/`Pool` state machine
 * the PostgreSQL driver uses, reusing the shared `ABI\Data\RESP` codec. Use this
 * inside the async HTTP worker, where a blocking Redis call would stall the loop.
 *
 * Commands are pipelined per connection: co-located operations write their
 * frames back-to-back on the same socket and replies resolve them FIFO (Redis
 * answers in order), so N in-flight commands share round-trips. AUTH/SELECT
 * are sent once as a preamble when a connection is first opened. Strict TLS
 * modes complete the non-blocking handshake before that preamble exists.
 * `prefer` attempts the same handshake first and reconnects in plaintext only
 * after the PEER refuses it — it reset or closed the connection during the
 * handshake, or answered it with non-TLS bytes — so credentials never share
 * the failed TLS generation; the refusal it downgraded on is kept in
 * `$downgrade`, and nowhere else: this layer has no logger. Silence
 * is not a refusal: under `prefer` a peer that has not answered within
 * `HANDSHAKE_BUDGET` fails the operation, because a TLS peer whose
 * ServerHello is late looks exactly like a plaintext Redis parking the
 * ClientHello in its query buffer, and a plaintext Redis is declared with
 * `disable`, never inferred; the strict modes, where silence can never
 * downgrade, wait for the ServerHello until the operation's own deadline.
 * It never downgrades on a local error — a CA store that cannot be
 * read or loaded, whose diagnostic the Connection keeps whatever
 * `error_reporting()` masks — an untrusted certificate, a peer name mismatch
 * or a TLS alert: those abort.
 * Only `verify-ca` (the chain) and `verify-full` (the chain and the peer
 * name) verify the server certificate. `prefer` and `require` encrypt
 * without verification unless the config opts in with `verify => true` (and
 * `name`), so they stop passive observers only: an active on-path attacker
 * can answer the handshake with any certificate and receive `AUTH`.
 */
class Redis extends Driver
{
   // ! The RESP3 push kinds that ARE a command's reply: SUBSCRIBE and its
   //   relatives are confirmed with a push frame, so those consume their FIFO
   //   slot like any other answer. Every other push is out-of-band traffic.
   private const array CONFIRMATIONS = [
      'psubscribe' => true,
      'punsubscribe' => true,
      'ssubscribe' => true,
      'subscribe' => true,
      'sunsubscribe' => true,
      'unsubscribe' => true,
   ];
   /**
    * How the errors a server hangs up after begin.
    */
   private const array ENDINGS = [
      'DENIED KeyDB is running in protected mode',
      'DENIED Redis is running in protected mode',
      'DENIED Running in protected mode', // Valkey
      'ERR Protocol error',
      'ERR max number of clients',
      'UNBLOCKED force unblock', // A failover; CLIENT UNBLOCK leaves the session
   ];
   /**
    * Seconds a peer gets to answer the ClientHello under `prefer`, capped at
    * half the operation timeout. A TLS peer answers within one round trip; a
    * plaintext Redis never answers at all, and without this bound every
    * operation against one burned the whole timeout before failing. Past it
    * the operation fails — silence is not a refusal `prefer` may downgrade on
    * — naming `disable` as the way to declare a plaintext Redis. The strict
    * modes never consult it: silence cannot downgrade there, so a budget
    * shorter than the timeout only failed a genuine TLS peer that answered
    * late, and they wait for the ServerHello until the operation's deadline.
    */
   public const float HANDSHAKE_BUDGET = 1.0;
   /**
    * Reads one probe of an idle session takes at most (8 KiB each), so a push
    * backlog never holds the worker.
    */
   private const int DRAIN = 8;

   // * Config
   public Encoder $Encoder;
   public Decoder $Decoder;

   // * Metadata
   /**
    * The TLS refusal this connection downgraded to plaintext on under
    * `prefer` — what the peer did to the TLS handshake. Empty while the
    * transport is TLS, `disable`, or not yet open. The only record of the
    * downgrade: nothing is logged.
    */
   public private(set) string $downgrade = '';
   // @ Number of preamble replies (AUTH/SELECT) still to discard before the command reply.
   private int $skip = 0;
   /** @var array<int,Operation> In-flight commands awaiting replies (FIFO — Redis answers in order). */
   private array $Pipeline = [];
   /** @var array<int,Operation> Operations resolved while another operation was advancing. */
   private array $Completed = [];
   // @ This driver tore its own transport down and the pool has moved on.
   private bool $aborted = false;
   // @ Stand-in slots owed a reply nobody waits for. Keyed by the object, not by
   //   spl_object_id: an id is recycled as soon as its stand-in is collected, and
   //   a live command landing on one reads as abandoned — which drops it out of
   //   abandon()'s reader count and kills a healthy session.
   /** @var WeakMap<Operation,true> */
   private WeakMap $Abandoned;
   /**
    * Whether this session still owes replies to detached stand-ins.
    */
   public bool $detached {
      get => count($this->Abandoned) > 0;
   }
   /**
    * The unfinished operation that holds the write stream, if any.
    */
   public null|Operation $Writer {
      get => $this->Writing?->finished === false ? $this->Writing : null;
   }
   /** Operation currently holding the write stream (partial writes must not interleave). */
   private null|Operation $Writing = null;
   private null|Readiness $ReadReadiness = null;
   private null|Readiness $WriteReadiness = null;
   /** @var resource|null */
   private mixed $cachedSocket = null;
   /** @var resource|null Socket generation on which this driver completed TLS. */
   private mixed $SecureSocket = null;
   /** @var resource|null Socket generation that owns the current Redis wire state. */
   private mixed $WireSocket = null;
   /** Whether the next connection is the plaintext retry of `prefer`. */
   private bool $plaintext = false;
   /** When this socket generation's ClientHello went out (`0.0`: no handshake pending). */
   private float $handshake = 0.0;


   public function __construct (Config $Config, Connection $Connection)
   {
      $this->Abandoned = new WeakMap();

      parent::__construct($Config, $Connection);

      // ! An explicitly attached connection may already be TLS-protected. The
      //   normal pool path starts disconnected and sets this only after its own
      //   handshake; inspecting once keeps reused commands syscall-free.
      $Socket = $Connection->socket;
      if (is_resource($Socket)) {
         $this->WireSocket = $Socket;
         $metadata = stream_get_meta_data($Socket);
         $this->SecureSocket = is_array($metadata['crypto'] ?? null)
            ? $Socket
            : null;
      }

      // * Config
      $this->Encoder = new Encoder;
      $this->Decoder = new Decoder;
   }

   /**
    * Create a Redis command operation.
    *
    * @param array<int,mixed> $arguments
    */
   public function command (string $command, array $arguments = []): Operation
   {
      $Operation = new Operation($this->Connection, $command, $arguments, $this->Config->timeout);
      $this->prepare($Operation);

      return $Operation;
   }

   /**
    * Prepare an operation for Redis execution.
    */
   public function prepare (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('Redis requires a KV operation.');
      }

      /** @var Operation $Operation */

      $Operation->Connection = $this->Connection;
      $Operation->Protocol = $this;
      $Operation->state = OperationStates::Queued;
      $Operation->write = $this->Encoder->encode($this->frame($Operation));

      return $Operation;
   }

   /**
    * Advance a Redis operation through the connection state machine.
    */
   public function advance (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('Redis requires a KV operation.');
      }

      /** @var Operation $Operation */

      // ?
      if ($Operation->finished) {
         return $Operation;
      }

      // ? This driver dropped its transport and the Connection no longer binds
      //   it, so the pool has built a fresh driver on the same Connection. An
      //   operation still pointing here — assigned before the teardown and not
      //   advanced since — would reconnect that shared Connection through this
      //   object and pipeline on it behind a FIFO the live driver cannot see:
      //   two decoders on one wire, each taking replies meant for the other.
      if ($this->aborted) {
         $Operation->quarantine = true;

         return $Operation->fail('Redis connection was torn down before the command was sent.');
      }

      if ($Operation->state === OperationStates::Queued) {
         if ($this->Connection->connected === false || is_resource($this->Connection->socket) === false) {
            $Operation->state = OperationStates::Connecting;

            try {
               return $Operation->await($this->Connection->connect($Operation->deadline));
            }
            catch (Throwable $Throwable) {
               $Operation->quarantine = true;

               return $Operation->fail($Throwable->getMessage());
            }
         }

         $Operation->state = OperationStates::Querying;
      }

      if ($Operation->state === OperationStates::Connecting) {
         // ? A co-located sibling can abort between this operation's connect()
         //   and its transition — the teardown drops the shared socket, and
         //   transition() rejects a connection without one.
         if (is_resource($this->Connection->socket) === false) {
            return $this->abort($Operation, 'Redis socket is not available.');
         }

         // ? The dial may still be in flight, or may have FAILED — a closed
         //   port, an unreachable host or network. Read at the handshake
         //   instead, a failed dial was `SSL: Connection refused`, the
         //   transport shape of a peer resetting the ClientHello: `prefer`
         //   recorded a refusal that never happened and spent a plaintext
         //   retry on a port nobody listens on.
         $established = $this->Connection->establish();

         if ($established === null) {
            return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
         }

         if ($established === false) {
            return $this->abort($Operation, "Redis connection failed: {$this->Connection->failure}.");
         }

         // @ Socket tuning belongs to the raw TCP generation. After TLS,
         //   socket_import_stream() cannot represent tcp_socket/ssl.
         $this->tune();

         $this->SecureSocket = null;
         $mode = $this->Config->secure['mode'];
         if ($mode !== Config::SECURE_DISABLE && $this->plaintext === false) {
            // ! Redis TLS is implicit: unlike PostgreSQL there is no protocol
            //   SSLRequest. The first transport byte must be a ClientHello.
            $Operation->state = OperationStates::SSLHandshake;
            $this->handshake = microtime(true);
            $this->downgrade = '';
         }
         else {
            $this->plaintext = false;
            $this->boot($Operation);
         }
      }

      if ($Operation->state === OperationStates::SSLHandshake) {
         try {
            $encrypted = $this->Connection->encrypt();
         }
         catch (Throwable $Throwable) {
            // ? An EXCEPTION here is local — a context this process built
            //   wrong — never the peer refusing TLS. `prefer` downgrades only
            //   on a refused handshake (`false` below); reading a local error
            //   as a refusal is how the default config used to send AUTH in
            //   plaintext to a server that spoke TLS all along.
            return $this->abort(
               $Operation,
               "Redis TLS handshake failed: {$Throwable->getMessage()}",
            );
         }

         if ($encrypted === true) {
            $this->SecureSocket = $this->Connection->socket;
            $this->plaintext = false;
            $this->boot($Operation);
         }
         else if ($encrypted === null) {
            // @ The ClientHello is already queued; further progress needs the
            //   peer's ServerHello. WRITE stays perpetually ready here and
            //   would spin Pool::wait() against a silent endpoint, so READ is
            //   what every mode parks on. The handshake never wants WRITE
            //   from here: with no `local_cert` the client's flights are the
            //   ClientHello and, once the server's flight is in, a Finished
            //   with no certificate — each one segment written into an empty
            //   send buffer — so a READ park strands no pending write, and it
            //   is bounded by the operation's deadline in every mode.
            if ($this->Config->secure['mode'] !== Config::SECURE_PREFER) {
               // ?: A strict mode waits the whole operation timeout: silence
               //    can never downgrade there, so a budget shorter than the
               //    timeout bought nothing — it failed a genuine TLS peer
               //    whose ServerHello came 1.2s late under `timeout => 5`.
               //    Past the deadline the operation times out like any other.
               return $this->await($Operation, Scheduler::SCHEDULE_READ);
            }

            // ! Half the timeout at most: a budget that outlives the operation
            //   decides nothing. A timeout of zero is no deadline, not a zero
            //   budget — that would downgrade before the ServerHello could land.
            $timeout = $this->Config->timeout;
            $budget = $timeout > 0.0
               ? min(self::HANDSHAKE_BUDGET, $timeout / 2)
               : self::HANDSHAKE_BUDGET;

            if (microtime(true) - $this->handshake < $budget) {
               // @ READ wakes at the budget even if no byte ever arrives:
               //   Pool::wait() re-enters every second regardless, and the
               //   event loop resumes the Fiber at the Readiness deadline.
               return $this->await($Operation, Scheduler::SCHEDULE_READ, $this->handshake + $budget);
            }

            // ? Silent past the budget. Silence is not a refusal: a TLS peer
            //   whose ServerHello is late — one retransmission, a loaded
            //   terminator, an on-path delay — is indistinguishable from a
            //   plaintext Redis parking the ClientHello in its query buffer,
            //   and downgrading here sent AUTH in plaintext to a server that
            //   spoke TLS all along, then pooled that connection. `prefer`
            //   fails naming the budget — not the operation's timeout: the
            //   handshake is what never happened — and the way out, since a
            //   plaintext Redis is a declared deployment fact.
            return $this->abort(
               $Operation,
               "Redis TLS handshake timed out: the peer did not answer the TLS handshake within {$budget}s — set secure.mode => 'disable' for a plaintext Redis.",
            );
         }
         else {
            // ? `false` is the peer refusing TLS — it reset or closed the
            //   connection during the handshake, or answered it with non-TLS
            //   bytes; the Connection throws for every other handshake
            //   failure, and that is caught above. The only refusal `prefer`
            //   downgrades on.
            $refusal = $this->Connection->refusal !== ''
               ? $this->Connection->refusal
               : 'the peer refused the TLS handshake';

            if ($this->Config->secure['mode'] === Config::SECURE_PREFER) {
               return $this->fallback($Operation, $refusal);
            }

            return $this->abort($Operation, "Redis TLS handshake failed: {$refusal}.");
         }
      }

      if ($Operation->state === OperationStates::Querying) {
         // ? A co-located sibling holds the write stream — wait so the
         //   pipelined commands are not interleaved on the socket.
         $Holder = $this->Writing;

         if ($Holder !== null && $Holder !== $Operation && $Holder->finished === false) {
            // ? A holder inside its own deadline is a live writer: its caller
            //   still advances it. Past it, nobody does any more, so this
            //   operation writes the rest of that frame: the server reads
            //   nothing else before it.
            if (
               $Holder->deadline <= 0.0
               || microtime(true) < $Holder->deadline
               || ($this->flush($Holder) === false && $Holder->write !== '')
            ) {
               return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
            }

            // ? The transport failed under it
            if ($this->aborted) {
               return $this->advance($Operation);
            }

            // ! Whole on the wire, so the server runs it and answers: a
            //   stand-in takes that reply, and the outcome its caller never
            //   sees is not to be run again by a fallback.
            $Stand = new Operation(null, $Holder->command);
            $Stand->state = OperationStates::Reading;

            $this->Pipeline[] = $Stand;
            $this->Abandoned[$Stand] = true;

            $Holder->revoked = true;
            $Holder->expire();
            $this->Completed[] = $Holder;
         }

         $this->Writing = $Operation;

         if ($this->flush($Operation) === false) {
            // @ A partial write keeps the stream held; on a hard failure the
            //   operation is finished and the guard above treats it as free.
            return $Operation;
         }

         $this->Writing = null;

         $Operation->state = OperationStates::Reading;
         $this->queue($Operation);

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Reading) {
         $this->read($Operation);

         if ($Operation->finished) {
            return $Operation;
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      return $Operation;
   }

   /**
    * Initialize one fresh Redis wire generation after its transport is safe.
    */
   private function boot (Operation $Operation): void
   {
      $this->Connection->transition(ConnectionStates::Ready);
      $this->WireSocket = $this->Connection->socket;
      $this->handshake = 0.0;

      // ! Fresh wire state — a new socket must not inherit a stale partial frame
      $this->Decoder->reset();

      // ! A fresh socket orphans any commands in flight on the previous one
      foreach ($this->Pipeline as $Stale) {
         if ($Stale === $Operation) {
            continue;
         }

         if ($Stale->finished === false) {
            $Stale->fail('Redis connection was lost before the reply arrived.');
         }

         $this->Completed[] = $Stale;
      }
      $this->Pipeline = [];

      // ! The command that held the write stream owns bytes of the socket
      //   that just died. Its buffer must not be flushed onto this one.
      $Stale = $this->Writing;
      $this->Writing = null;

      if ($Stale !== null && $Stale !== $Operation) {
         $Stale->write = '';

         if ($Stale->finished === false) {
            $Stale->fail('Redis connection was lost before the command was sent.');
            $this->Completed[] = $Stale;
         }
      }

      // ! One preamble per fresh connection, after the transport is safe.
      $preamble = '';
      $this->skip = 0;
      if ($this->Config->password !== '') {
         $preamble .= $this->Encoder->encode(['AUTH', $this->Config->password]);
         $this->skip++;
      }
      // ? Database\Config->database is a name string; SELECT only a numeric, non-zero index
      $database = $this->Config->database;
      if ($database !== '' && $database !== '0' && ctype_digit($database) === true) {
         $preamble .= $this->Encoder->encode(['SELECT', $database]);
         $this->skip++;
      }

      $Operation->write = $preamble . $Operation->write;
      $Operation->state = OperationStates::Querying;
   }

   /** Disable Nagle on the raw TCP stream before any optional TLS handshake. */
   private function tune (): void
   {
      $socket = $this->Connection->socket;
      if (is_resource($socket) === false || extension_loaded('sockets') === false) {
         return;
      }

      try {
         $Raw = socket_import_stream($socket);
      }
      catch (Throwable) {
         return;
      }

      if ($Raw !== false) {
         @socket_set_option($Raw, SOL_TCP, TCP_NODELAY, 1);
      }
   }

   /**
    * Reconnect once in plaintext after the peer refused the preferred TLS.
    *
    * `$cause` is what the peer did to the TLS handshake; it stays readable in
    * `$downgrade` for the life of the plaintext generation, so an operator
    * can see that — and why — this connection is not encrypted.
    */
   private function fallback (Operation $Operation, string $cause): Operation
   {
      $this->Connection->disconnect();
      $this->SecureSocket = null;
      $this->WireSocket = null;
      $this->handshake = 0.0;
      $this->plaintext = true;
      $this->downgrade = $cause;
      $Operation->state = OperationStates::Connecting;

      try {
         $Readiness = $this->Connection->connect($Operation->deadline);
         $this->Connection->bind($this);

         $Operation->await($Readiness);

         return $Operation;
      }
      catch (Throwable $Throwable) {
         $this->plaintext = false;

         return $this->abort(
            $Operation,
            "Redis plaintext fallback failed after the TLS refusal `{$cause}`: {$Throwable->getMessage()}",
         );
      }
   }

   /**
    * Reconcile the wire when the pool takes one operation away.
    */
   public function abandon (DatabaseOperation $Operation): void
   {
      $index = null;

      foreach ($this->Pipeline as $id => $Queued) {
         if ($Queued === $Operation) {
            $index = $id;

            break;
         }
      }

      // ? Not pipelined here — a command joins the FIFO only once its frame is
      //   whole on the wire, so nothing is owed to this one.
      if ($index === null) {
         // ? Unless it holds the write stream: a half-written frame leaves the
         //   server reading a bulk string that never ends, so the next command
         //   handed this connection is consumed as the payload of this one.
         if ($this->Writing === $Operation) {
            $this->abort($Operation, 'Redis operation was abandoned while writing its command.');
         }

         return;
      }

      /** @var Operation $Operation */

      // ? Draining needs a reader: the pool has already released this operation,
      //   so only a sibling advance still pumps this socket. A finished entry is
      //   no reader — it only waits for the reply that consumes its slot.
      $readers = 0;

      foreach ($this->Pipeline as $Queued) {
         if ($Queued !== $Operation && $Queued->finished === false && isset($this->Abandoned[$Queued]) === false) {
            $readers++;
         }
      }

      // @ The command still being written is a reader too — it is the operation
      //   its caller is actively advancing, and it joins the FIFO behind this
      //   slot as soon as its bytes are whole on the wire.
      $Writing = $this->Writing;

      if ($Writing !== null && $Writing !== $Operation && $Writing->finished === false) {
         $readers++;
      }

      if ($readers === 0) {
         $this->abort($Operation, 'Redis abandoned command has no reader left to drain its reply.');

         return;
      }

      // @ Detach the operation from the slot it still owns. Redis answers in
      //   order, so the slot cannot simply be dropped — the reply is applied to
      //   a stand-in nobody waits for, and the object the pool took back is
      //   never resolved by this driver again.
      $Stand = new Operation(null, $Operation->command, $Operation->arguments);
      $Stand->state = OperationStates::Reading;

      $this->Pipeline[$index] = $Stand;
      $this->Abandoned[$Stand] = true;
   }

   /**
    * Check whether this connection still owes work to a caller: a command
    * still being written, or a pipelined command somebody waits for.
    */
   public function check (): bool
   {
      // ? A frame mid-flush belongs to a caller still advancing it. Lending the
      //   connection now would queue the next caller's command behind a stream
      //   another caller owns.
      $Writing = $this->Writing;

      if ($Writing !== null && $Writing->finished === false) {
         return true;
      }

      // @@ A finished entry is not work in flight: the read loop keeps it only
      //    until the message that terminates it arrives, and it stays at its
      //    slot to absorb that message whoever reads next. Reading a non-empty
      //    FIFO as "still busy" gates release() off for the connection's life
      //    when the command that failed was answered in two reads. A stand-in
      //    is not work in flight either: nobody waits for its reply, and the
      //    next command handed this connection queues behind it and drains it.
      foreach ($this->Pipeline as $Queued) {
         if ($Queued->finished === false && isset($this->Abandoned[$Queued]) === false) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Probe an idle session before the pool lends it (see `Driver::probe()`).
    * RESP3 pushes are out of band and dropped, as read() does; anything else ends it.
    */
   public function probe (): bool
   {
      // ?: Answers are still owed here — the next reader takes them; only a
      //    hang-up with nothing left to read ends the session now
      $socket = $this->Connection->socket;
      $owed = $this->Pipeline !== [];

      if ($owed && is_resource($socket) && feof($socket) === false) {
         return true;
      }

      // @@
      for ($reads = 0; $owed === false; $reads++) {
         // ?: It has said this much, so it is alive — read() takes the rest,
         //    within the deadline of the operation handed this connection
         if ($reads === self::DRAIN) {
            return true;
         }

         $bytes = $this->Connection->listen();

         // ?
         if ($bytes === null) {
            break;
         }

         // ?:
         if ($bytes === '') {
            return true;
         }

         try {
            $replies = $this->Decoder->decode($bytes);
         }
         catch (Throwable) {
            break;
         }

         foreach ($replies as $reply) {
            if ($reply instanceof Push === false) {
               break 2;
            }
         }
      }

      $Idle = new Operation(null, '');
      $this->abort($Idle, 'Redis socket closed.');

      // :
      return false;
   }

   /**
    * Drain operations completed while reading pipelined replies.
    *
    * @return array<int,Operation>
    */
   public function drain (): array
   {
      $Completed = $this->Completed;
      $this->Completed = [];

      return $Completed;
   }

   // ---

   /**
    * Build the command frame (verb + arguments) for the RESP encoder.
    *
    * @return array<int,int|string>
    */
   private function frame (Operation $Operation): array
   {
      $frame = [$Operation->command];

      foreach ($Operation->arguments as $argument) {
         if (is_int($argument) === true) {
            $frame[] = $argument;
         }
         else {
            $frame[] = is_scalar($argument) === true ? (string) $argument : '';
         }
      }

      return $frame;
   }

   /**
    * Fail closed when Redis wire state no longer belongs to this socket.
    */
   private function protect (Operation $Operation): bool
   {
      $Socket = $this->Connection->socket;
      if (is_resource($Socket) === false) {
         $this->abort($Operation, 'Redis socket is not available.');

         return false;
      }

      $mode = $this->Config->secure['mode'];
      $strict = $mode === Config::SECURE_REQUIRE
         || $mode === Config::SECURE_VERIFY_CA
         || $mode === Config::SECURE_VERIFY_FULL;

      if ($Socket !== $this->WireSocket) {
         $error = $strict
            ? 'Redis strict TLS mode rejected a changed connection generation.'
            : 'Redis connection generation changed during command I/O.';
         $this->abort($Operation, $error);

         return false;
      }

      if ($strict === false) {
         return true;
      }

      $metadata = stream_get_meta_data($Socket);
      if ($Socket !== $this->SecureSocket || is_array($metadata['crypto'] ?? null) === false) {
         $this->abort($Operation, 'Redis strict TLS mode requires an encrypted connection.');

         return false;
      }

      return true;
   }

   /**
    * Flush the operation write buffer to the socket.
    */
   private function flush (Operation $Operation): bool
   {
      if ($this->protect($Operation) === false) {
         return false;
      }

      if ($Operation->write === '') {
         return true;
      }

      $socket = $this->Connection->socket;
      /** @var resource $socket */

      $written = @fwrite($socket, $Operation->write);

      if ($written === false) {
         $this->abort($Operation, 'Redis socket write failed.');

         return false;
      }

      if ($written === 0) {
         if (feof($socket)) {
            $this->abort($Operation, 'Redis socket closed during write.');

            return false;
         }

         $this->await($Operation, Scheduler::SCHEDULE_WRITE);

         return false;
      }

      $Operation->write = substr($Operation->write, $written);

      if ($Operation->write !== '') {
         $this->await($Operation, Scheduler::SCHEDULE_WRITE);

         return false;
      }

      return true;
   }

   /**
    * Read available bytes and resolve the operation once its reply arrives.
    */
   private function read (Operation $Operation): void
   {
      if ($this->protect($Operation) === false) {
         return;
      }

      $socket = $this->Connection->socket;
      /** @var resource $socket */

      $bytes = @fread($socket, 16384);

      if ($bytes === false) {
         $this->abort($Operation, 'Redis socket read failed.');

         return;
      }

      if ($bytes === '') {
         if (feof($socket)) {
            $this->abort($Operation, 'Redis socket closed.');
         }

         return;
      }

      try {
         $replies = $this->Decoder->decode($bytes);
      }
      catch (Throwable $Throwable) {
         // @ A malformed frame desynchronises the RESP stream: every later reply
         //   would be attributed to the wrong command, and nothing can resync it.
         $this->abort($Operation, $Throwable->getMessage());

         return;
      }

      foreach ($replies as $reply) {
         // ? An unsolicited push answers no command. Matching it to the FIFO
         //   head positionally hands one command another's reply and keeps
         //   every later one shifted for the connection's life — measured on
         //   live Redis with client-side caching on, where an ECHO resolved to
         //   an `invalidate` frame and its successor took the ECHO's answer.
         //   This sits above the preamble counter for the same reason: a push
         //   arriving mid-handshake must not spend an AUTH/SELECT slot either.
         if ($reply instanceof Push) {
            $kind = $reply->items[0] ?? null;

            // ?: Out of band — nothing here consumes pub/sub or invalidation,
            //    and a frame nobody asked for owes no slot.
            if (is_string($kind) === false || isset(self::CONFIRMATIONS[strtolower($kind)]) === false) {
               continue;
            }

            // @ A subscribe-family confirmation IS the answer to the command
            //   that asked for it, and resolves it as a plain array.
            $reply = $reply->items;
         }

         // @ Discard AUTH/SELECT preamble replies first
         if ($this->skip > 0) {
            $this->skip--;

            if ($reply instanceof RuntimeException) {
               // @ AUTH or SELECT was refused, so the session is unusable — and
               //   the replies this loop has already consumed cannot be put back.
               //   Returning here left the FIFO shifted by one for the rest of
               //   the connection's life, resolving every later command with its
               //   predecessor's reply: a GET answered with another key's value,
               //   reported as success.
               $this->abort($Operation, $reply->getMessage());

               return;
            }

            continue;
         }

         // @ Replies resolve in-flight commands FIFO (Redis answers in order)
         $Active = $this->Pipeline[0] ?? null;
         if ($Active !== null) {
            array_shift($this->Pipeline);
         }
         elseif ($Operation->finished === false) {
            // ? Safety net: an unqueued operation owns the reply
            $Active = $Operation;
         }
         else {
            // ? Stray reply with no in-flight owner
            continue;
         }

         // ? Expired/failed command: its reply slot is consumed, the response discarded
         if ($Active->finished) {
            continue;
         }

         if ($reply instanceof RuntimeException) {
            $error = $reply->getMessage();
            $Active->fail($error);

            // ? The server hangs up after it: the session ends here, not on the
            //   next command it is lent to
            foreach (self::ENDINGS as $ending) {
               if (str_starts_with($error, $ending)) {
                  if ($Active !== $Operation) {
                     $this->Completed[] = $Active;
                  }

                  $this->abort($Operation, 'Redis socket closed.');

                  return;
               }
            }
         }
         else {
            $Active->response = $reply;
            $Active->resolve(new Result($Active->command));
         }

         // ? A stand-in is not an operation the pool ever assigned: draining it
         //   must not hand a connection back a second time.
         if (isset($this->Abandoned[$Active])) {
            continue;
         }

         $this->Completed[] = $Active;
      }
   }

   /**
    * Queue one operation as in-flight for ordered replies.
    */
   private function queue (Operation $Operation): void
   {
      foreach ($this->Pipeline as $Queued) {
         if ($Queued === $Operation) {
            return;
         }
      }

      $this->Pipeline[] = $Operation;
   }

   /**
    * Attach event-loop readiness for the next I/O step.
    *
    * `$wake` asks to be re-entered at that wall-clock time even if no byte
    * arrived, when it comes before the operation's own deadline.
    */
   private function await (Operation $Operation, int $flag, float $wake = 0.0): Operation
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         return $this->abort($Operation, 'Redis socket is not available.');
      }

      // @ Invalidate cached Readiness when the socket changes.
      if ($this->cachedSocket !== $socket) {
         $this->cachedSocket = $socket;
         $this->ReadReadiness = null;
         $this->WriteReadiness = null;
      }

      if ($flag === Scheduler::SCHEDULE_WRITE) {
         $Readiness = $this->WriteReadiness
            ?? ($this->WriteReadiness = Readiness::write($socket, $Operation->deadline));
      }
      else {
         $Readiness = $this->ReadReadiness
            ?? ($this->ReadReadiness = Readiness::read($socket, $Operation->deadline));
      }

      $deadline = $Operation->deadline;
      if ($wake > 0.0 && ($deadline <= 0.0 || $wake < $deadline)) {
         $deadline = $wake;
      }

      $Readiness->renew($deadline);
      $Operation->await($Readiness);

      return $Operation;
   }

   /**
    * Sever this session, failing everything it still owes.
    */
   public function sever (DatabaseOperation $Operation, string $error): void
   {
      // ? Not this driver's own operation — the base contract still ends the
      //   session, it just has no pipeline of its own to hand back.
      if ($Operation instanceof Operation === false) {
         parent::sever($Operation, $error);

         return;
      }

      $this->abort($Operation, $error);
   }

   /**
    * Tear the session down after an unrecoverable transport failure.
    */
   private function abort (Operation $Operation, string $error): Operation
   {
      // ! Wire state — a partial frame and a preamble count belong to the dead
      //   socket, and the next connection must not inherit either.
      $this->Decoder->reset();
      $this->skip = 0;
      $this->SecureSocket = null;
      $this->WireSocket = null;
      $this->handshake = 0.0;
      $this->plaintext = false;
      $this->downgrade = '';
      $this->Abandoned = new WeakMap();

      // ! So does the half-written command. A command joins the FIFO only once
      //   its frame is whole, so this one is nowhere else — and nulling the
      //   stream pointer without discarding its buffer left it holding the tail
      //   of a frame. Its next advance flushed those bytes onto the NEW socket,
      //   where Redis reads a truncated value as inline commands and runs them.
      $Writer = $this->Writing;
      $this->Writing = null;

      if ($Writer !== null) {
         $Writer->write = '';

         if ($Writer->finished === false) {
            $Writer->quarantine = true;
            $Writer->fail($error);

            if ($Writer !== $Operation) {
               $this->Completed[] = $Writer;
            }
         }
      }

      $Pipeline = $this->Pipeline;
      $this->Pipeline = [];

      // @@ Pipelined commands — completed[] hands the siblings to Pool::drain()
      foreach ($Pipeline as $Queued) {
         if ($Queued->finished === false) {
            $Queued->quarantine = true;
            $Queued->fail($error);
         }

         if ($Queued !== $Operation) {
            $this->Completed[] = $Queued;
         }
      }

      if ($Operation->finished === false) {
         $Operation->quarantine = true;
         $Operation->fail($error);
      }

      // @ Drop the transport. Only the peer closed, so the socket still reports
      //   `connected`, `Ready` and `is_resource()` — without this the pool keeps
      //   the connection in `busy` behind its check() gate for the worker's life,
      //   and advance()'s reconnect branch, the only code that clears the
      //   pipeline, is never reachable again.
      $this->Connection->disconnect();
      $this->aborted = true;

      // :
      return $Operation;
   }
}
