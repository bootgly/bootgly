<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ADI\Databases\SQL\Drivers;


use const FILTER_VALIDATE_IP;
use function array_key_first;
use function array_key_last;
use function array_shift;
use function count;
use function explode;
use function fclose;
use function feof;
use function filter_var;
use function fread;
use function fwrite;
use function hex2bin;
use function implode;
use function inet_pton;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_resource;
use function is_scalar;
use function is_string;
use function ltrim;
use function microtime;
use function ord;
use function preg_match;
use function sha1;
use function spl_object_id;
use function str_contains;
use function str_starts_with;
use function stream_get_meta_data;
use function stream_socket_client;
use function stripcslashes;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use DateTimeImmutable;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ADI\Database\Announcements;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Database\Operation as DatabaseOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Operation\Result;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Driver;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Authentication;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Decoder;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Encoder;
use Bootgly\ADI\Databases\SQL\Drivers\PostgreSQL\Message;
use Bootgly\ADI\Databases\SQL\Events;
use Bootgly\ADI\Databases\SQL\Operation;


/**
 * PostgreSQL Protocol 3.0 implementation.
 *
 * Debug dumps mask the backend's cancellation key.
 */
class PostgreSQL extends Driver
{
   use Redactable;


   /**
    * The SCRAM iteration floor a downgraded session accepts — PostgreSQL's
    * default and RFC 7677's minimum (§4): a cheaper count makes the proof as
    * crackable offline as an MD5 response.
    */
   private const int ITERATIONS = 4096;
   /**
    * What a kept session runs before anyone else does: whatever a statement
    * left behind once its caller was gone — an advisory lock granted after
    * the caller stopped waiting, a LISTEN — must not outlive it on a pooled
    * session.
    */
   private const string RESET = 'SELECT pg_advisory_unlock_all(); UNLISTEN *';
   /**
    * How many reads a cancel spends on answers that already arrived before
    * it picks the batch to stop — 8 KiB each, so 1 MiB: short of reading a
    * streaming result to its end. A receive buffer can hold more, so an
    * answered batch larger than this still looks running.
    */
   private const int READS = 128;
   /**
    * Maximum non-blocking reads drained per wakeup (64 KiB each) so a
    * multi-chunk reply completes without extra reactor round-trips while
    * bounding work on a streaming result set.
    */
   private const int DRAIN = 8;

   // * Config
   public Authentication $Authentication;
   public Encoder $Encoder;
   public Decoder $Decoder;

   // * Data
   /** @var array<string,bool|array<int,int>> */
   public private(set) array $statements = [];
   public private(set) int $backendProcess = 0;
   #[Secret]
   public private(set) int $backendSecret = 0;
   /** @var array<string,string> */
   public private(set) array $parameters = [];
   /** @var array<int,array<string,mixed>> */
   public private(set) array $notices = [];
   /** @var array<int,array<string,mixed>> */
   public private(set) array $notifications = [];

   // * Metadata
   /** @var array<int,Operation> */
   private array $Pipeline = [];
   /** @var array<int,Operation> */
   private array $Completed = [];
   // @ True when the current stream completed TLS here or arrived encrypted.
   private bool $encrypted = false;
   // @ Resource ID of the last socket whose TLS metadata was inspected.
   private null|int $inspected = null;
   /**
    * Whether the configured host is `localhost` or a loopback literal
    * (127.0.0.0/8, `::1`, bracketed or not): no on-path attacker stands
    * between this client and it. Read when a `prefer` session that fell back
    * to plaintext authenticates, so it is derived, never stored.
    */
   private bool $loopback {
      get {
         $host = strtolower(trim($this->Config->host, '[]'));

         if ($host === 'localhost') {
            return true;
         }

         if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
         }

         $address = (string) inet_pton($host);

         return strlen($address) === 4
            ? ord($address[0]) === 127
            : $address === inet_pton('::1');
      }
   }
   /**
    * Whether this session fell back to plaintext under `prefer` (`N`) on a
    * host an on-path attacker can reach. `encrypted` is reset on every dial
    * (Connecting), so a downgrade never outlives the session it happened on.
    */
   private bool $downgraded {
      get => $this->encrypted === false
         && $this->Config->secure['mode'] === Config::SECURE_PREFER
         && $this->loopback === false;
   }
   // @ This driver tore its session down and must never drive a replacement
   //   socket attached to the same Connection object.
   private bool $aborted = false;
   // @ The server sent a byte on this driver's connection (a driver dials once:
   //   a torn-down session gets a fresh driver). A hang-up before it did is a
   //   server that is not listening yet; one after it is not.
   private bool $answered = false;
   // @ Bytes read from this session so far — whether a read brought anything.
   private int $received = 0;
   // @ Operation currently holding the socket write stream (co-located pipelining).
   private null|Operation $Writing = null;
   // @ Holder bytes accepted by the stream. A positive count makes withdrawal
   //   unsafe on every transport. Zero proves no reach only on plaintext: TLS
   //   may retain an uncredited record that requires this exact buffer again.
   private int $wrote = 0;
   // @ Statement Closes riding the holder's batch — requeued if that batch is
   //   withdrawn before any byte reaches the wire, or the backend keeps names
   //   the driver believes closed.
   /** @var array<int,string> */
   private array $carrying = [];
   /** @var array<string,string> */
   private array $names = [];
   // @ Result layout per statement name, learned from the RowDescription its
   //   Parse-time Describe returned. A warm batch applies it and omits its own
   //   portal Describe, so the backend stops repeating the layout on every
   //   execute. Evicted with the statement it describes: a name the backend no
   //   longer has must not leave a layout behind for a later re-Parse.
   /** @var array<string,array{columns:array<int,string>,types:array<int,int>}> */
   private array $layouts = [];
   // @ Statement names with a Parse in flight. The value is a weak reference to
   //   the operation that composed it while its batch is still unsent, and
   //   `true` once those bytes have reached the socket — a sibling may Bind the
   //   name warm only after that, see prepare(). Weak because a composer whose
   //   caller dropped it must not be kept alive here: the ledger would then pin
   //   its whole result set for the connection's life.
   /** @var array<string,true|WeakReference<Operation>> */
   private array $preparing = [];
   // @ Statement names evicted client-side, awaiting their paired wire Close.
   /** @var array<string,true> */
   private array $closing = [];
   // @ Operations that composed a warm Bind of a statement they do not Parse,
   //   per statement name — a queued Close waits for their bytes. Weak: an
   //   operation its caller dropped sends nothing, holds no name, and must
   //   not be kept alive here — nor its claim on the pool's connection.
   /** @var array<string,array<int,WeakReference<Operation>>> */
   private array $Holders = [];
   // @ Detached stand-ins draining the answers of abandoned operations.
   /** @var array<int,true> */
   private array $abandoned = [];
   // @ Messages read past every queued entry while a batch was still being
   //   flushed: they answer that batch, which joins the FIFO only once whole
   //   on the wire. They are delivered first, as soon as it
   //   does — nothing more may arrive to announce them.
   /** @var array<int,Message> */
   private array $Backlog = [];
   // @ The session reset last appended to the FIFO, drained like a stand-in.
   private null|Operation $Reset = null;
   /**
    * Whether this session still owes answers to detached stand-ins.
    */
   public bool $detached {
      get => $this->abandoned !== [];
   }
   /**
    * The unfinished operation that holds the write stream, if any.
    */
   public null|Operation $Writer {
      get => $this->Writing?->finished === false ? $this->Writing : null;
   }
   private null|Readiness $ReadReadiness = null;
   private null|Readiness $WriteReadiness = null;
   /** @var resource|null */
   private mixed $cachedSocket = null;


   public function __construct (Config $Config, Connection $Connection)
   {
      parent::__construct($Config, $Connection);

      // * Config
      $this->Authentication = new Authentication($Config);
      $this->Encoder = new Encoder;
      $this->Decoder = new Decoder;
   }

   /**
    * Create a PostgreSQL simple-query operation.
    *
    * @param array<int|string,mixed> $parameters
    */
   public function query (string $sql, array $parameters = []): Operation
   {
      $Operation = new Operation($this->Connection, $sql, $parameters, $this->Config->timeout);
      $this->prepare($Operation);

      return $Operation;
   }

   /**
    * Prepare an operation for PostgreSQL execution.
    */
   public function prepare (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('PostgreSQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      $Operation->Connection = $this->Connection;
      $Operation->Protocol = $this;
      $Operation->state = OperationStates::Queued;

      try {
         $Encoder = $this->Encoder;

         if ($Operation->parameters === []) {
            $Operation->write = $Encoder->query($Operation->SQL);

            return $Operation;
         }

         $types = [];
         $index = 0;

         foreach ($Operation->parameters as $parameter) {
            $types[] = $this->infer($parameter, $Operation, $index);
            $index++;
         }

         // ! Inferred types join the statement identity — the same SQL with a
         //   different type signature must Parse as a different statement.
         $signature = implode(',', $types);
         $key = "{$Operation->SQL}\0{$signature}";
         $statement = $this->names[$key] ?? '';

         if ($statement === '') {
            $hash = sha1($key);
            $statement = "bootgly_{$hash}";
            $this->names[$key] = $statement;
         }

         $Operation->statement = $statement;
         $Operation->portal = '';
         $cached = $this->statements[$Operation->statement] ?? false;
         // ! An operation must never read its OWN in-flight marker. prepare()
         //   runs twice for one operation on a cold connection — once from
         //   Pool::assign(), then again after the handshake overwrote the
         //   composed batch with the startup packet — and on that second pass
         //   it has to compose the Parse again, not Bind a name the backend
         //   never registered.
         $marker = $this->preparing[$Operation->statement] ?? null;

         if ($marker instanceof WeakReference) {
            $Composer = $marker->get();

            // ? Collected, this operation's own from an earlier pass, or one its
            //   caller gave up on: either way those bytes never left, so the name
            //   is free and this batch Parses it. `fail()` is invisible to the
            //   driver, and a marker nothing releases suppresses every later
            //   Parse for that name.
            if ($Composer === null || $Composer === $Operation || $Composer->finished) {
               unset($this->preparing[$Operation->statement]);

               $marker = null;
            }
         }

         $Operation->prepared = $cached !== false || $marker !== null;

         $bind = $Encoder->bind([
            'portal' => $Operation->portal,
            'statement' => $Operation->statement,
            'parameters' => $Operation->parameters,
            'types' => is_array($cached) ? $cached : [],
         ]);
         // ! Unnamed portal (`$Operation->portal = ''` above): reuse precomputed Execute bytes
         $execute = Encoder::EXECUTE_BYTES;
         $sync = Encoder::SYNC_BYTES;

         if ($Operation->prepared) {
            $layout = null;

            if ($cached !== false) {
               // ! LRU touch — reinsert inline: evict() queues a wire Close,
               //   which a touch must never do.
               unset($this->statements[$Operation->statement]);
               $this->statements[$Operation->statement] = $cached;

               // ? Only a settled cache entry may carry a layout. An operation
               //   binding against a Parse still in flight ($marker) has none,
               //   so it keeps asking the backend for the RowDescription.
               $layout = $this->layouts[$Operation->statement] ?? null;
            }

            // ?: Layout known — drop the portal Describe from the batch and the
            //    RowDescription from the answer, one backend message per query.
            if ($layout !== null) {
               $Operation->columns = $layout['columns'];
               $Operation->types = $layout['types'];
               $Operation->write = "{$bind}{$execute}{$sync}";
            }
            else {
               $describe = $Encoder->describe($Operation->portal);
               $Operation->write = "{$bind}{$describe}{$execute}{$sync}";
            }

            // ! This batch Binds a statement it does not Parse — hold the name
            //   against any queued Close until these bytes reach the socket.
            $this->Holders[$Operation->statement][spl_object_id($Operation)] = WeakReference::create($Operation);

            return $Operation;
         }

         if ($this->SQLConfig->statements > 0 && count($this->statements) >= $this->SQLConfig->statements) {
            $evicted = array_key_first($this->statements);

            // ! The paired Close rides the driver-level buffer and is rendered
            //   ahead of the next flushed batch.
            $this->evict($evicted);
         }

         $parse = $Encoder->parse([
            'statement' => $Operation->statement,
            'sql' => $Operation->SQL,
            'types' => $types,
         ]);
         $describeStatement = $Encoder->describe([
            'type' => 'S',
            'name' => $Operation->statement,
         ]);
         $describe = $Encoder->describe($Operation->portal);
         $Operation->write = "{$parse}{$describeStatement}{$bind}{$describe}{$execute}{$sync}";

         // ! Mark the name in flight here, where the Parse is composed — not
         //   after the flush. A sibling composed inside that gap would read an
         //   empty ledger and Parse the same name again, and the backend
         //   answers the second one with 42P05 instead of running the query.
         $this->preparing[$Operation->statement] = WeakReference::create($Operation);

         return $Operation;
      }
      catch (Throwable $Throwable) {
         return $Operation->fail($Throwable->getMessage());
      }
   }

   /**
    * Advance a PostgreSQL operation.
    */
   public function advance (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('PostgreSQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      // ?
      if ($Operation->finished) {
         return $Operation;
      }

      if ($this->aborted) {
         $Operation->quarantine = true;

         return $Operation->fail('PostgreSQL connection was torn down before the query was sent.');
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

         $socketId = (int) $this->Connection->socket;
         if ($this->inspected !== $socketId) {
            $metadata = stream_get_meta_data($this->Connection->socket);
            $this->encrypted = is_array($metadata['crypto'] ?? null);
            $this->inspected = $socketId;
         }
         $Operation->state = OperationStates::Querying;
      }

      if ($Operation->state === OperationStates::Connecting) {
         // ? The dial may still be in flight, or may have FAILED — which the
         //   first write then reported as `PostgreSQL socket write failed.`,
         //   naming neither the endpoint nor the cause.
         $established = $this->Connection->establish();

         if ($established === null) {
            return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
         }

         if ($established === false) {
            return $this->abort($Operation, "PostgreSQL connection failed: {$this->Connection->failure}.");
         }

         $this->encrypted = false;
         $this->inspected = (int) $this->Connection->socket;
         $mode = $this->Config->secure['mode'];

         if ($mode === Config::SECURE_DISABLE) {
            $this->Connection->transition(ConnectionStates::Startup);
            $this->Authentication->authenticated = false;
            $Operation->write = $this->Encoder->encode(Encoder::STARTUP, $this->SQLConfig);
            $Operation->state = OperationStates::Startup;
         }
         else {
            $this->Connection->transition(ConnectionStates::SSLRequest);
            $Operation->write = $this->Encoder->encode(Encoder::SSL);
            $Operation->state = OperationStates::SSLRequest;
         }
      }

      if ($Operation->state === OperationStates::SSLRequest) {
         if ($this->flush($Operation) === false) {
            return $Operation;
         }

         $Operation->state = OperationStates::SSLResponse;

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::SSLResponse) {
         return $this->secure($Operation);
      }

      if ($Operation->state === OperationStates::SSLHandshake) {
         try {
            $encrypted = $this->Connection->encrypt();
         }
         catch (Throwable $Throwable) {
            // ? A local error building the TLS context must land on the
            //   operation like any other failure, not escape `await()`
            $Operation->quarantine = true;

            return $Operation->fail("PostgreSQL TLS handshake failed: {$Throwable->getMessage()}");
         }

         if ($encrypted === true) {
            $this->encrypted = true;
            $this->inspected = (int) $this->Connection->socket;
            $this->Connection->transition(ConnectionStates::Startup);
            $this->Authentication->authenticated = false;
            $Operation->write = $this->Encoder->encode(Encoder::STARTUP, $this->SQLConfig);
            $Operation->state = OperationStates::Startup;

            return $this->advance($Operation);
         }

         if ($encrypted === null) {
            // @ The ClientHello is already queued; progress needs the peer's
            //   ServerHello. WRITE stays perpetually ready on a connected
            //   socket and spun Pool::wait() at a core for as long as the
            //   peer took to answer — READ wakes when its bytes land.
            return $this->await($Operation, Scheduler::SCHEDULE_READ);
         }

         $Operation->quarantine = true;

         return $Operation->fail('PostgreSQL TLS handshake failed.');
      }

      if ($Operation->state === OperationStates::Startup) {
         if ($this->flush($Operation) === false) {
            return $Operation;
         }

         $Operation->state = OperationStates::Authenticating;

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Authenticating) {
         $state = $this->read($Operation);

         // ? Its deadline passed while a listener of `Connected` waited: nothing of
         //   it was sent, so the session it opened serves the next caller.
         if ($state === OperationStates::Querying && $Operation->expire()) {
            return $Operation;
         }

         if ($state !== OperationStates::Authenticating) {
            return $this->advance($Operation);
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Password) {
         if ($this->flush($Operation) === false) {
            return $Operation;
         }

         $Operation->state = OperationStates::Authenticating;

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Querying) {
         $Holder = $this->Writing;

         // ? A co-located sibling holds the write stream — wait so the
         //   pipelined wire messages are not interleaved on the socket.
         if ($Holder !== null && $Holder !== $Operation && $Holder->finished === false) {
            // ? A holder inside its own deadline is a live writer: its caller
            //   still advances it and the flush resumes there. Past it, nobody
            //   ever advances the holder again — Pool::wait() drives only the
            //   operation it was handed — so this operation reconciles the
            //   stream itself. The transport stays up: the backend is healthy,
            //   waiting for bytes that sit in the holder's own buffer.
            if ($Holder->deadline <= 0.0 || microtime(true) < $Holder->deadline) {
               return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
            }

            // ? The caller withdrew this work and its outcome is no longer safe
            //   to discover by completing the batch. Credited plaintext bytes
            //   prove reach; TLS can retain a pending record even at zero, so
            //   both cases make the session impossible to resynchronise.
            if ($Holder->revoked && ($this->wrote > 0 || $this->encrypted)) {
               $this->abort($Holder, 'PostgreSQL operation was withdrawn while writing its batch.');
            }
            elseif ($this->wrote === 0 && $this->encrypted === false) {
               // ! Plaintext copied none of this batch into the stream — nothing
               //   is owed: withdraw it and leave the operation to its own pool.
               //   It is past its deadline, so the pool expires it through the
               //   envelope that settles its claim. Its bytes never ran, so it
               //   is deliberately not revoked and fallback remains legal.
               $this->withdraw($Holder);
            }
            elseif ($this->flush($Holder) === false) {
               // ?: Still partial or held by TLS as an uncredited pending record:
               //    preserve this exact buffer, park and retry on the next pass.
               //    A hard failure routed through abort() and freed the stream.
               if ($this->Writing === $Holder) {
                  return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
               }
            }
            else {
               // ! The batch is whole on the wire now — the same bookkeeping a
               //   self-completed flush performs, with the answer handed to a
               //   detached stand-in exactly as abandon() does.
               $this->Writing = null;
               $this->carrying = [];
               $this->free($Holder);

               $marker = $Holder->statement === ''
                  ? null
                  : ($this->preparing[$Holder->statement] ?? null);

               if (
                  $Holder->prepared === false
                  && $marker instanceof WeakReference
                  && $marker->get() === $Holder
               ) {
                  $this->preparing[$Holder->statement] = true;
               }

               $Stand = new Operation(null, $Holder->SQL);
               $Stand->state = OperationStates::Failed;
               $Stand->statement = $Holder->statement;
               $Stand->portal = $Holder->portal;
               $Stand->prepared = $Holder->prepared;

               $this->Pipeline[] = $Stand;
               $this->abandoned[spl_object_id($Stand)] = true;

               // ! What came early answers this batch, not the one written behind
               //   it: the stand-in takes it now, alone in the FIFO.
               if ($this->Backlog !== []) {
                  $Backlog = $this->Backlog;
                  $this->Backlog = [];

                  $this->deliver($Operation, $Backlog);
               }

               // ! The work ran with an outcome its caller never sees —
               //   `revoked` keeps fallback() from running it a second time.
               $Holder->revoked = true;
               $Holder->expire();

               // ? The server ended the session in what came early
               if ($this->aborted) {
                  return $this->advance($Operation);
               }
            }
         }

         if ($Operation->write === '') {
            $this->prepare($Operation);
            $Operation->state = OperationStates::Querying;
         }

         // ? This batch Binds a name whose Parse is composed but still sitting
         //   in another operation's buffer, and nothing orders that flush ahead
         //   of this one — whichever operation the caller advances first is the
         //   one that writes first, so this Bind would reach the backend before
         //   the Parse and come back as `prepared statement "…" does not exist`.
         //   Waiting for the owner is not available: a caller awaiting this
         //   operation advances only this one, so deferring hangs both. Take the
         //   Parse instead and strip the owner back to nothing, exactly as
         //   abandon() does for the warm Binds of a batch that will never be
         //   sent — advance() re-derives it, and by then this Parse is on the
         //   wire, so it comes back as the warm Bind it was.
         if ($Operation->prepared && $Operation->statement !== '') {
            $marker = $this->preparing[$Operation->statement] ?? null;
            $Owner = $marker instanceof WeakReference ? $marker->get() : null;

            // ? Not while this batch is re-entering a partial flush: its first
            //   bytes are already on the wire, so re-composing it would send a
            //   Parse behind the Bind it belongs in front of. A live owner
            //   mid-flush cannot reach here at all — the write-stream guard
            //   above returns first.
            //
            //   And only an owner still assigned to this driver may be stripped:
            //   fallback() retries an operation onto another pool, where it
            //   composes a batch of its own, and blanking that from here would
            //   corrupt a stream this driver does not own.
            if (
               $Owner !== null
               && $Owner !== $Operation
               && $Owner->Protocol === $this
               && $this->Writing !== $Operation
            ) {
               if ($Owner->finished === false) {
                  $Owner->write = '';
                  $Owner->prepared = false;
               }

               unset($this->preparing[$Operation->statement]);
               unset($this->Holders[$Operation->statement][spl_object_id($Operation)]);

               if (($this->Holders[$Operation->statement] ?? null) === []) {
                  unset($this->Holders[$Operation->statement]);
               }

               $Operation->write = '';
               $Operation->prepared = false;

               $this->prepare($Operation);

               // ! prepare() rewinds the state to Queued, which is the branch
               //   that reconnects. Leaving it there parks an operation holding
               //   the write stream as "nothing sent yet", so a connection lost
               //   during a partial flush re-handshakes instead of failing and
               //   keeps a statement cache the new session never Parsed.
               $Operation->state = OperationStates::Querying;
            }
         }

         // ! Pending statement Closes ride ahead of this batch — rendered once
         //   per batch: a partial-flush re-entry keeps $writing === $Operation.
         if ($this->closing !== [] && $this->Writing !== $Operation) {
            $closes = '';

            foreach ($this->closing as $name => $queued) {
               // ? A queued Close must never decapitate a Bind that no longer
               //   Parses the name: this batch when it binds the name warm, or
               //   any sibling composed warm and still unflushed. A batch that
               //   re-Parses the name always leads with the Close — statement
               //   identity is content-derived, so the re-Parse restores an
               //   identical statement for every holder behind it.
               $held = $name === $Operation->statement
                  ? $Operation->prepared
                  : $this->scan($name);

               if ($held) {
                  continue;
               }

               $closes .= $this->Encoder->encode(Encoder::CLOSE, [
                  'type' => 'S',
                  'name' => $name,
               ]);
               unset($this->closing[$name]);
               $this->carrying[] = $name;
            }

            $Operation->write = "{$closes}{$Operation->write}";
         }

         // ! A fresh claim starts the on-the-wire count at zero; a partial-flush
         //   re-entry keeps what its earlier passes already wrote.
         if ($this->Writing !== $Operation) {
            $this->Writing = $Operation;
            $this->wrote = 0;
         }

         if ($this->flush($Operation) === false) {
            // ? Stand-ins lead the FIFO: the backend may be blocked writing the
            //   answer nobody waits for, reading none of this batch until it is
            //   drained — waiting to write alone holds both ends until this
            //   deadline. Absorb what is owed to them, and wait to read while
            //   one still leads; the flush resumes on the next pass.
            if ($this->Writing === $Operation && $this->abandoned !== [] && $this->absorb($Operation)) {
               return $this->await($Operation, Scheduler::SCHEDULE_READ);
            }

            // @ A partial write keeps the stream held; on a hard failure the
            //   operation is finished and the guard above treats it as free.
            return $Operation;
         }

         $this->Writing = null;
         $this->carrying = [];
         $this->free($Operation);

         // @ The Parse this batch carried is on the wire now, so a sibling may
         //   Bind the name warm from here on: the backend reads the socket in
         //   order and cannot see the Bind first.
         $marker = $Operation->statement === ''
            ? null
            : ($this->preparing[$Operation->statement] ?? null);

         if (
            $Operation->prepared === false
            && $marker instanceof WeakReference
            && $marker->get() === $Operation
         ) {
            $this->preparing[$Operation->statement] = true;
         }

         $Operation->state = OperationStates::Reading;
         $this->queue($Operation);

         // ? Its answer began arriving while it flushed behind stand-ins
         //   (absorb()): no readiness announces bytes already read, so they
         //   are read now — the whole answer may be among them.
         if ($this->Backlog !== []) {
            return $this->advance($Operation);
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Reading) {
         $state = $this->read($Operation);

         if ($state === OperationStates::Finished || $state === OperationStates::Failed) {
            return $Operation;
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      return $Operation;
   }

   /**
    * Check whether the server owes this operation an answer: an operation
    * joins the FIFO only once its batch is whole on the wire. A batch not
    * written yet or parked behind another writer, and a session still in its
    * startup, are owed nothing.
    *
    * A batch partly written is committed: the rest of it must follow, or
    * the session dies, and with it every caller handed that connection —
    * including the ones this driver has not seen yet.
    */
   public function owe (DatabaseOperation $Operation): bool
   {
      foreach ($this->Pipeline as $Queued) {
         if ($Queued === $Operation) {
            return true;
         }
      }

      // ? Partly written — credited bytes, or a TLS record that may hold
      //   some: the rest must follow, or the session drops with every caller
      //   handed it, pipelined or not yet.
      if ($this->Writing === $Operation && ($this->wrote > 0 || $this->encrypted)) {
         return true;
      }

      // :
      return false;
   }

   /**
    * Send one PostgreSQL CancelRequest through a separate connection.
    *
    * PostgreSQL cancellation is advisory: this side-channel request does not
    * abort the in-flight read path. The operation remains pending until the
    * backend reports ErrorResponse/ReadyForQuery on the main socket, or until
    * the operation deadline expires. The request names the backend, not a
    * statement, so it is sent only for the batch the backend is executing:
    * the first one in the FIFO it has not answered yet, once whatever answer
    * already arrived has been read. A batch pipelined
    * behind another — a caller's, or a stand-in still draining an abandoned
    * statement — cannot be stopped without stopping that one, so it is
    * returned untouched, with `cancelled` false, and runs to completion.
    */
   public function cancel (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('PostgreSQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      // ! What the backend is running is decided by what it has answered,
      //   not by what this driver has read: an answer still unread would
      //   point the request at a batch already done, and it would stop the
      //   one behind it — another caller's. Read what has arrived first; a
      //   batch answered by now needs no cancel. The window left between the
      //   last byte read and the request reaching the backend is the
      //   protocol's own.
      //   An answer larger than one read takes several; the reads stop at
      //   the first that brings nothing, and at a bound, since a result still
      //   streaming in would otherwise be read to its end — the very work the
      //   cancel exists to stop.
      // @@
      for ($turn = 0; $turn < self::READS && $this->Writing === null && $this->Pipeline !== []; $turn++) {
         $received = $this->received;

         $this->read($Operation);

         // ?: Answered by now — nothing to cancel.
         if ($Operation->finished) {
            return $Operation;
         }

         if ($this->received === $received) {
            break;
         }
      }

      // ! An answered entry only waits at its slot for its ReadyForQuery:
      //   the backend has moved on to the batch behind it.
      $Running = null;

      foreach ($this->Pipeline as $Queued) {
         if ($Queued->finished === false) {
            $Running = $Queued;

            break;
         }
      }

      // ? The backend is running somebody else's batch: the request would
      //   stop that one instead.
      if ($Running !== $Operation) {
         return $Operation;
      }

      if ($this->backendProcess <= 0 || $this->backendSecret <= 0) {
         return $Operation->fail('PostgreSQL cancellation requires BackendKeyData.');
      }

      $target = "tcp://{$this->Config->host}:{$this->Config->port}";
      $errorCode = 0;
      $error = '';
      $socket = @stream_socket_client($target, $errorCode, $error, $this->Config->timeout);

      if ($socket === false) {
         $message = $error !== '' ? $error : 'native stream returned false';

         return $Operation->fail("PostgreSQL cancel connection failed: {$message}.");
      }

      $packet = $this->Encoder->encode(Encoder::CANCEL, [
         'process' => $this->backendProcess,
         'secret' => $this->backendSecret,
      ]);
      $written = @fwrite($socket, $packet);
      fclose($socket);

      if ($written !== strlen($packet)) {
         return $Operation->fail('PostgreSQL cancel request write failed.');
      }

      $Operation->cancelled = true;

      return $Operation;
   }

   /**
    * Reconcile the wire when the pool abandons one operation.
    *
    * Reached by the pool's own routes — an elapsed deadline, a cancel that
    * never reached the server, a transaction teardown — where nobody is left
    * to hand the connection to the next caller until a sibling reads it. A
    * pipelined batch therefore keeps its session only while a reader is left
    * to pump its remaining answer: a live sibling in the FIFO, or the batch
    * still being written behind it. With none, the session is dropped. Every
    * other case reconciles exactly as `detach()` does.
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

      if ($index !== null) {
         /** @var Operation $Operation */

         // ? Draining needs a reader: the pool has already released this
         //   operation, so only a sibling advance still pumps this socket. A
         //   finished entry is no reader — it only waits at its slot for the
         //   message that terminates it, and nobody advances it again (PG-13).
         $readers = 0;

         foreach ($this->Pipeline as $Queued) {
            if (
               $Queued !== $Operation
               && $Queued->finished === false
               && isset($this->abandoned[spl_object_id($Queued)]) === false
            ) {
               $readers++;
            }
         }

         // @ The batch still being written is a reader too — it is the operation
         //   its caller is actively advancing, and it joins the pipeline behind
         //   this slot as soon as its bytes are whole on the wire.
         $Writing = $this->Writing;

         if ($Writing !== null && $Writing !== $Operation && $Writing->finished === false) {
            $readers++;
         }

         if ($readers === 0) {
            $this->abort($Operation, 'PostgreSQL abandoned batch has no reader left to drain its answer.');

            return;
         }
      }

      $this->detach($Operation);
   }

   /**
    * Reconcile the wire for one operation whose caller stopped waiting,
    * keeping the session whenever its batch is whole on the wire.
    *
    * A pipelined batch always ends in Sync, so the backend keeps answering an
    * operation the pool has already finished. The slot is handed to a
    * detached stand-in that absorbs the remaining messages up to its
    * ReadyForQuery — the driver keeps every session effect it owes itself
    * (ParseComplete, ParameterDescription, evictions) while the object the
    * pool took back is never read, written or resolved here again. No reader
    * is required: `check()` ignores stand-ins, so the pool hands the
    * connection to the next operation, which queues behind them and pumps
    * them. Only a batch that cannot be reconciled — half written, or held by
    * TLS as an uncredited record — drops the session.
    */
   public function detach (DatabaseOperation $Operation): void
   {
      $index = null;

      foreach ($this->Pipeline as $id => $Queued) {
         if ($Queued === $Operation) {
            $index = $id;

            break;
         }
      }

      // ? Not pipelined here — an operation only joins the pipeline once its
      //   batch is whole on the wire, so nothing is owed to this one.
      if ($index === null) {
         // ? Unless it still holds a stream that cannot safely forget its
         //   buffer. Credited bytes are partial work on every transport; TLS
         //   may retain an uncredited record too. Pool expiry has already
         //   destroyed the only buffer either state could use to recover.
         if (
            $this->Writing === $Operation
            && ($this->wrote > 0 || $this->encrypted)
         ) {
            $this->abort($Operation, 'PostgreSQL operation was abandoned while writing its batch.');

            return;
         }

         // @ A plaintext zero-credit batch contributed nothing to the stream:
         //   free its claim and release the Parse name it composed, along with
         //   every sibling that Bound that name warm.
         if ($Operation instanceof Operation) {
            $this->withdraw($Operation);
         }

         return;
      }

      /** @var Operation $Operation */

      // @ Detach the operation from the pipeline slot it still owns. A stand-in
      //   is failed from the start: nobody waits for it, so its end is not
      //   announced (see `Operation::fail()`).
      $Stand = new Operation(null, $Operation->SQL);
      $Stand->state = OperationStates::Failed;
      $Stand->statement = $Operation->statement;
      $Stand->portal = $Operation->portal;
      $Stand->prepared = $Operation->prepared;

      $this->Pipeline[$index] = $Stand;
      $this->abandoned[spl_object_id($Stand)] = true;
   }

   /**
    * Write a session reset behind everything this session still owes.
    *
    * A simple Query that releases every advisory lock the session holds and
    * stops every LISTEN. Pipelined bytes wait in the server's receive buffer,
    * so the backend runs it right after the abandoned statement ends, even
    * if nobody reads; its answer is absorbed like a stand-in's by whoever
    * reads next. The pool asks for it as it returns the session to idle,
    * where nobody else owes work on it. A batch holding the write stream is
    * never interleaved: the reset is refused instead. One reset still ending
    * the FIFO covers a repeated request — nothing was written after it.
    */
   public function reset (): bool
   {
      $socket = $this->Connection->socket;

      // ? Nothing left to reset on: the session is gone.
      if ($this->aborted || is_resource($socket) === false) {
         return false;
      }

      // ? A batch holds the write stream: the reset would land inside it.
      if ($this->Writing !== null) {
         return false;
      }

      // ?: Already owed, with nothing written after it.
      $Tail = $this->Pipeline === [] ? null : $this->Pipeline[array_key_last($this->Pipeline)];

      if ($this->Reset !== null && $Tail === $this->Reset) {
         return true;
      }

      $write = $this->Encoder->query(self::RESET);
      $written = @fwrite($socket, $write);

      // ? Partly written, the reset leaves the backend reading a message that
      //   never ends — the session can never be resynchronised. Not written
      //   at all, the stream is full: the server is not reading, and nothing
      //   tells when it will.
      if ($written !== strlen($write)) {
         return false;
      }

      $Stand = new Operation(null, self::RESET);
      $Stand->state = OperationStates::Failed;

      $this->Pipeline[] = $Stand;
      $this->abandoned[spl_object_id($Stand)] = true;
      $this->Reset = $Stand;

      // :
      return true;
   }

   /**
    * Check whether this connection still owes work to a caller: a batch
    * still being flushed, or a pipelined operation somebody waits for.
    */
   public function check (): bool
   {
      // ? A batch mid-flush belongs to a caller still advancing it. Lending the
      //   connection now would queue the next caller's batch behind a stream
      //   another caller owns.
      $Writing = $this->Writing;

      if ($Writing !== null && $Writing->finished === false) {
         return true;
      }

      // @@ A finished entry is not work in flight: the read loop keeps it only
      //    until the message that terminates it arrives, and it stays at its
      //    slot to absorb that message whoever reads next. Reading a non-empty
      //    FIFO as "still busy" gates release() off for the connection's life
      //    when the batch that failed was answered in two reads. A stand-in is
      //    not work in flight either: nobody waits for its answer, and the next
      //    operation handed this connection queues behind it and drains it —
      //    counting it pinned the connection busy with nobody left to pump it.
      if ($this->Pipeline === []) {
         return false;
      }

      if ($this->abandoned === []) {
         foreach ($this->Pipeline as $Queued) {
            if ($Queued->finished === false) {
               return true;
            }
         }

         // :
         return false;
      }

      foreach ($this->Pipeline as $Queued) {
         if ($Queued->finished === false && isset($this->abandoned[spl_object_id($Queued)]) === false) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Probe an idle session before the pool lends it (see `Driver::probe()`).
    * NOTIFY, NOTICE and ParameterStatus reach idle sessions: they are recorded, and an ErrorResponse ends it.
    */
   public function probe (): bool
   {
      // ?: Answers are still owed here — the next reader takes them; only a
      //    hang-up with nothing left to read ends the session now. A batch
      //    half written is not in the pipeline yet and may be answered already
      $socket = $this->Connection->socket;
      $owed = $this->Pipeline !== [] || $this->Writing !== null;

      if ($owed && is_resource($socket) && feof($socket) === false) {
         return true;
      }

      $Idle = null;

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

         $Idle ??= new Operation(null, '');

         try {
            foreach ($this->Decoder->decode($bytes) as $Message) {
               if ($Message->type !== 'A' && $Message->type !== 'N' && $Message->type !== 'S') {
                  break 2;
               }

               $this->apply($Idle, $Message);
            }
         }
         catch (Throwable) {
            break;
         }
      }

      // @ Nobody asked for this: its end is not announced
      $Idle ??= new Operation(null, '');
      $Idle->state = OperationStates::Failed;
      $this->abort($Idle, 'PostgreSQL socket closed.');

      // :
      return false;
   }

   /**
    * Drain operations completed while reading pipelined backend messages.
    *
    * @return array<int,Operation>
    */
   public function drain (): array
   {
      $Completed = $this->Completed;
      $this->Completed = [];

      return $Completed;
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
    * Abort the session after a transport failure.
    *
    * A dead socket can never deliver the responses the pipeline is waiting
    * for: every pipelined operation fails, the session state (server-side
    * prepared statements, packet buffer, write holder) dies with the socket
    * and the connection is disconnected so the pool drops it instead of
    * keeping it busy forever.
    */
   private function abort (Operation $Operation, string $error): Operation
   {
      // ! Session state — packets and named statements die with the socket
      $this->statements = [];
      $this->layouts = [];
      $this->preparing = [];
      $this->closing = [];
      $this->Holders = [];
      $this->abandoned = [];
      $this->Backlog = [];
      $this->Reset = null;
      $this->wrote = 0;
      $this->carrying = [];
      $this->inspected = null;
      $this->Decoder = new Decoder;

      // ! So does the half-written batch. An operation joins the pipeline only
      //   once its bytes are whole on the wire, so this one is in neither the
      //   pipeline nor completed[] and the loop below never reaches it: nulling
      //   the pointer alone left its caller unfinished and errorless on a
      //   session that no longer exists. Failing it also discards its buffer,
      //   which must never reach the next socket — the tail of a message would
      //   be read there as a message of its own.
      $Writer = $this->Writing;
      $this->Writing = null;

      if ($Writer !== null && $Writer->finished === false) {
         $Writer->quarantine = true;
         $Writer->fail($error);

         if ($Writer !== $Operation) {
            $this->Completed[] = $Writer;
         }
      }

      $Pipeline = $this->Pipeline;
      $this->Pipeline = [];

      // @@ Pipelined operations — completed[] hands the siblings to Pool::drain()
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

      // @ Drop the transport — the pool releases the connection as dead.
      $this->Connection->disconnect();
      $this->aborted = true;

      // :
      return $Operation;
   }

   /**
    * Whether a message is the error the server ends the session with: FATAL or
    * PANIC, whatever the SQLSTATE. Servers older than 9.6 and some poolers send
    * only the localized field.
    */
   private function judge (Message $Message): bool
   {
      if ($Message->type !== 'E') {
         return false;
      }

      $severity = $Message->fields['severity'] ?? $Message->fields['severity_localized'] ?? '';

      return $severity === 'FATAL' || $severity === 'PANIC';
   }

   /**
    * End the session on the error the server ended it with: the operation it
    * answers fails with that error, the others with the loss of the socket.
    */
   private function end (Operation $Operation, string $error, null|string $code): Operation
   {
      // ? Only its own pool call sends a sibling to another pool: that one is
      //   left to find the socket closed by itself.
      foreach ([...$this->Pipeline, $this->Writing] as $Queued) {
         if ($Queued !== null && $Queued !== $Operation && $Queued->finished === false && $Queued->retriable) {
            return $Operation->fail($error, $code);
         }
      }

      // ? One already answered keeps its own error
      if ($Operation->finished === false) {
         $Operation->quarantine = true;
         $Operation->fail($error, $code);
      }

      return $this->abort($Operation, 'PostgreSQL socket closed.');
   }

   /**
    * Withdraw a plaintext batch that the stream accepted no bytes from.
    */
   private function withdraw (Operation $Operation): void
   {
      // ? The callers admit only plaintext zero-credit claims. A batch with
      //   accepted bytes — or any zero-return TLS write — may need this exact
      //   remainder to complete the stream and must not be freed here.
      if ($this->Writing === $Operation && $this->wrote === 0) {
         $this->Writing = null;

         // @ The Closes this batch carried never went out — requeue them, or
         //   the backend keeps names the driver believes closed.
         foreach ($this->carrying as $name) {
            $this->closing[$name] = true;
         }

         $this->carrying = [];
      }

      // ? It composed a Parse the backend will never receive — releasing the
      //   name lets the next operation Parse it, instead of Binding a statement
      //   nothing ever registered. Only the operation that composed the Parse
      //   may release the name: a sibling clearing a marker it does not own
      //   would let the next one Parse a statement already on the wire (42P05).
      $statement = $Operation->statement;
      $marker = $statement === '' ? null : ($this->preparing[$statement] ?? null);

      if (
         isset($this->statements[$statement])
         || $marker instanceof WeakReference === false
         || $marker->get() !== $Operation
      ) {
         return;
      }

      unset($this->preparing[$statement]);

      // @@ Siblings composed a warm Bind against that Parse. It is never being
      //    sent, so their batches would name a statement the backend does not
      //    have: strip them back to nothing and let advance() re-derive each
      //    one. The first to reach the wire composes the Parse itself. A
      //    half-written batch is untouchable — it already owns bytes on the
      //    socket.
      foreach ($this->Holders[$statement] ?? [] as $id => $Reference) {
         $Held = $Reference->get();

         // ? Collected: its caller dropped it, so its Bind is never sent.
         if ($Held === null) {
            unset($this->Holders[$statement][$id]);

            continue;
         }

         if ($Held->finished || $Held->write === '' || $this->Writing === $Held) {
            continue;
         }

         $Held->write = '';
         $Held->prepared = false;
         unset($this->Holders[$statement][$id]);
      }

      if (($this->Holders[$statement] ?? []) === []) {
         unset($this->Holders[$statement]);
      }
   }

   /**
    * Release one in-flight Parse marker its composer no longer owes.
    */
   private function release (string $statement, bool $answered = false): void
   {
      $marker = $this->preparing[$statement] ?? null;

      // ? A Parse already on the wire remains in flight until a backend answer
      //   settles it. A name-only cache eviction belongs to no particular
      //   operation and must not erase that fact: a queued Close could then
      //   overtake the unanswered Parse and leave the cache ahead of the server.
      if ($marker === true && $answered === false) {
         return;
      }

      // ? A live composer still holds that Parse in its buffer, so this event
      //   describes a different registration of the name. Dropping the marker
      //   would strand it: a warm sibling could then neither read it nor take
      //   it, and would reach the wire with a Bind for a statement nothing has
      //   Parsed — which is the very defect the marker exists to prevent.
      if ($marker instanceof WeakReference) {
         $Composer = $marker->get();

         if ($Composer !== null && $Composer->finished === false) {
            return;
         }
      }

      unset($this->preparing[$statement]);
   }

   /**
    * Cache prepared statement metadata.
    *
    * @param bool|array<int,int> $metadata
    */
   public function cache (string $statement, bool|array $metadata = true): self
   {
      if ($statement === '') {
         return $this;
      }

      $this->release($statement);
      $this->statements[$statement] = $metadata;

      return $this;
   }

   /**
    * Evict prepared statement metadata.
    */
   public function evict (string $statement): self
   {
      // ?
      if ($statement === '') {
         return $this;
      }

      $this->release($statement);
      unset($this->statements[$statement], $this->layouts[$statement]);

      // ! Pair every client-side removal with a wire Close on the next batch.
      //   A Close for a name the backend never registered is harmless.
      $this->closing[$statement] = true;

      return $this;
   }

   /**
    * Scan for a composed batch still binding one prepared statement name.
    */
   private function scan (string $statement): bool
   {
      // ? A sent Parse holds the name until ParseComplete or ErrorResponse. A
      //   Close rendered now would follow that Parse on the socket, destroy its
      //   registration, and leave the next warm Bind naming nothing.
      if (($this->preparing[$statement] ?? null) === true) {
         return true;
      }

      $Holders = $this->Holders[$statement] ?? [];

      // @@ Holders — a flushed or finished operation no longer holds anything:
      //    its Bind bytes are already ordered ahead of any later Close.
      foreach ($Holders as $id => $Reference) {
         $Held = $Reference->get();

         // ? Gone, flushed or finished — none of them still owes a Bind.
         if ($Held === null || $Held->finished || $Held->write === '') {
            unset($this->Holders[$statement][$id]);

            continue;
         }

         // :
         return true;
      }

      if (($this->Holders[$statement] ?? []) === []) {
         unset($this->Holders[$statement]);
      }

      // :
      return false;
   }

   /**
    * Free one operation's hold on its prepared statement name.
    */
   private function free (Operation $Operation): void
   {
      $statement = $Operation->statement;

      // ?
      if (isset($this->Holders[$statement]) === false) {
         return;
      }

      unset($this->Holders[$statement][spl_object_id($Operation)]);

      if ($this->Holders[$statement] === []) {
         unset($this->Holders[$statement]);
      }
   }

   /**
    * Discard transient statement metadata after a batch completes.
    */
   private function discard (Operation $Operation): self
   {
      // ?
      if ($this->SQLConfig->statements > 0 || $Operation->statement === '') {
         return $this;
      }

      // ! With a zero statements budget every statement is transient — evict
      //   queues the wire Close that frees the backend entry.
      $this->evict($Operation->statement);
      $Operation->prepared = false;

      return $this;
   }

   /**
    * Identify this connection with backend cancellation keys.
    */
   public function identify (int $process, #[SensitiveParameter] int $secret): self
   {
      $this->backendProcess = $process;
      $this->backendSecret = $secret;

      return $this;
   }

   /**
    * Record one backend parameter status.
    */
   public function record (string $name, string $value): self
   {
      if ($name === '') {
         return $this;
      }

      $this->parameters[$name] = $value;

      return $this;
   }

   /**
    * Notice one backend message.
    *
    * @param array<string,mixed> $notice
    */
   public function notice (array $notice): self
   {
      $this->notices[] = $notice;

      return $this;
   }

   /**
    * Notify one backend asynchronous message.
    */
   public function notify (int $process, string $channel, string $payload): self
   {
      $this->notifications[] = [
         'process' => $process,
         'channel' => $channel,
         'payload' => $payload,
      ];

      return $this;
   }

   /**
    * Wait for socket readiness.
    *
    * Reuses one read- and one write-Readiness per socket so the hot advance
    * path does not allocate a Readiness object on every suspension. The cache
    * is rebuilt only when the underlying socket changes (reconnect, attach).
    */
   private function await (Operation $Operation, int $flag): Operation
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         return $this->abort($Operation, 'PostgreSQL socket is not available.');
      }

      // @ Invalidate Readiness cache when the socket changes.
      if ($this->cachedSocket !== $socket) {
         $this->cachedSocket = $socket;
         $this->ReadReadiness = null;
         $this->WriteReadiness = null;
      }

      if ($flag === Scheduler::SCHEDULE_WRITE) {
         $Readiness = $this->WriteReadiness
            ?? ($this->WriteReadiness = Readiness::write($socket, $Operation->deadline));
         $Readiness->renew($Operation->deadline);
      }
      else {
         $Readiness = $this->ReadReadiness
            ?? ($this->ReadReadiness = Readiness::read($socket, $Operation->deadline));
         $Readiness->renew($Operation->deadline);
      }

      $Operation->await($Readiness);

      return $Operation;
   }

   /**
    * Flush the operation write buffer to the socket.
    */
   private function flush (Operation $Operation): bool
   {
      if ($Operation->write === '') {
         return true;
      }

      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         $this->abort($Operation, 'PostgreSQL socket is not available.');

         return false;
      }

      $written = @fwrite($socket, $Operation->write);

      if ($written === false) {
         $this->abort($Operation, 'PostgreSQL socket write failed.');

         return false;
      }

      if ($written === 0) {
         if (feof($socket)) {
            $this->abort($Operation, 'PostgreSQL socket closed during write.');

            return false;
         }

         $this->await($Operation, Scheduler::SCHEDULE_WRITE);

         return false;
      }

      // ! Only the write-stream holder is counted — connect and authentication
      //   flushes run with no claim on the stream.
      if ($this->Writing === $Operation) {
         $this->wrote += $written;
      }

      $Operation->write = substr($Operation->write, $written);

      if ($Operation->write !== '') {
         $this->await($Operation, Scheduler::SCHEDULE_WRITE);

         return false;
      }

      return true;
   }

   /**
    * Read SSLRequest response and transition TLS mode.
    */
   private function secure (Operation $Operation): Operation
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         return $this->abort($Operation, 'PostgreSQL socket is not available.');
      }

      $response = @fread($socket, 1);

      if ($response === false || $response === '') {
         // ? Nothing yet on a socket that is still open
         if ($response === '' && feof($socket) === false) {
            return $this->await($Operation, Scheduler::SCHEDULE_READ);
         }

         // ? Gone before answering the SSLRequest: the peer took the
         //   connection and dropped it, closed or reset — what a published
         //   Docker port does while the server behind it is not listening
         //   yet (a reset, as the SSLRequest is left unread).
         return $this->abort(
            $Operation,
            "PostgreSQL connection failed: {$this->Config->host}:{$this->Config->port} closed the connection during SSL negotiation; the server may still be starting."
         );
      }

      $this->answered = true;

      if ($response === 'S') {
         // @ Armed ONCE on WRITE, which is ready at once: the next advance()
         //   sends the ClientHello and parks on READ for the ServerHello. A
         //   READ wait here would park the client until the peer spoke first
         //   — it never does, it is waiting for that very ClientHello.
         $Operation->state = OperationStates::SSLHandshake;

         return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
      }

      if ($response === 'N') {
         $mode = $this->Config->secure['mode'];

         if ($mode !== Config::SECURE_PREFER) {
            $Operation->quarantine = true;
            $Operation->fail('PostgreSQL server refused required TLS.');

            return $Operation;
         }

         $this->Connection->transition(ConnectionStates::Startup);
         $this->Authentication->authenticated = false;
         $Operation->write = $this->Encoder->encode(Encoder::STARTUP, $this->SQLConfig);
         $Operation->state = OperationStates::Startup;

         $this->advance($Operation);

         return $Operation;
      }

   $Operation->quarantine = true;
      $Operation->fail('PostgreSQL SSL response is invalid.');

      return $Operation;
   }

   /**
    * Read and apply backend messages from the socket.
    */
   private function read (Operation $Operation): OperationStates
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         $this->abort($Operation, 'PostgreSQL socket is not available.');

         return $Operation->state;
      }

      // ! What absorb() read ahead of this batch is the start of its answer:
      //   delivered before anything the socket brings now — which may be
      //   nothing more, with the whole answer already read.
      if ($this->Backlog !== []) {
         $Backlog = $this->Backlog;
         $this->Backlog = [];

         $this->deliver($Operation, $Backlog);

         // ? The server ended the session in it: nothing is left to read
         if ($this->aborted) {
            return $Operation->state;
         }
      }

      $Decoder = $this->Decoder;

      // @@ Bounded non-blocking drain: pull up to 64 KiB per read so multi-chunk
      //    replies finish in a single wakeup without extra reactor round-trips.
      for ($reads = 0; $reads < self::DRAIN; $reads++) {
         $bytes = @fread($socket, 65536);

         if ($bytes === false || $bytes === '') {
            // ? Nothing yet on a socket that is still open
            if ($bytes === '' && feof($socket) === false) {
               return $Operation->state;
            }

            // ? Gone during startup before a byte of an answer — no SSLRequest
            //   reply, no ErrorResponse, which a running server sends before
            //   hanging up: the same dropped connection, closed or reset, a
            //   published Docker port makes while the server is not listening yet.
            if ($Operation->state === OperationStates::Authenticating && $this->answered === false) {
               $this->abort(
                  $Operation,
                  "PostgreSQL connection failed: {$this->Config->host}:{$this->Config->port} closed the connection during startup; the server may still be starting."
               );
            }
            else {
               $this->abort($Operation, $bytes === false ? 'PostgreSQL socket read failed.' : 'PostgreSQL socket closed.');
            }

            return $Operation->state;
         }

         $this->answered = true;
         $readLength = strlen($bytes);
         $this->received += $readLength;

         $Decoder->feed($bytes);

         try {
            while (true) {
               $Active = $this->Pipeline[0] ?? ($Operation->finished ? null : $Operation);

               // ? Past every queued entry, what comes answers the batch a sibling
               //   is still writing — refused before it was whole, for one. It
               //   waits in the backlog: dropped, that batch reads as a success.
               if ($Active === null && $this->Writing !== null) {
                  foreach ($Decoder->decode('') as $Message) {
                     $this->Backlog[] = $Message;
                  }

                  break;
               }

               if (
                  $Active === null
                  || ($this->abandoned !== [] && isSet($this->abandoned[spl_object_id($Active)]))
               ) {
                  $discarded = [];
                  $Message = $Decoder->pull($discarded, discard: true);
               }
               else {
                  $Message = $Decoder->pull($Active->rows, $Active->columns, $Active->types);
               }

               if ($Message === null) {
                  break;
               }

               if ($Active === null) {
                  if ($Message->type === 'K' || $Message->type === 'S' || $Message->type === 'N' || $Message->type === 'A') {
                     $this->apply($Operation, $Message);
                  }
                  // ? Said behind the last answer: the session is not idle, it is over
                  else if ($this->judge($Message)) {
                     $this->abort($Operation, 'PostgreSQL socket closed.');

                     return $Operation->state;
                  }

                  continue;
               }

               $this->apply($Active, $Message);
               $this->retire($Active, $Message);
            }
         }
         catch (Throwable $Throwable) {
            // ? Framing corruption cannot be resynchronized — kill the session.
            $this->abort($Operation, $Throwable->getMessage());

            return $Operation->state;
         }

         if (
            $this->aborted
            || $Operation->finished
            || $Operation->state !== OperationStates::Reading
            || $readLength < ($this->encrypted ? 8192 : 65536)
            || is_resource($socket) === false
         ) {
            break;
         }
      }

      return $Operation->state;
   }

   /**
    * Deliver decoded backend messages to the operations they answer, in FIFO
    * order.
    *
    * @param array<int,Message> $Messages
    */
   private function deliver (Operation $Operation, array $Messages): void
   {
      // @@
      foreach ($Messages as $Message) {
         $Active = $this->Pipeline[0] ?? ($Operation->finished ? null : $Operation);

         if ($Active === null) {
            if ($Message->type === 'K' || $Message->type === 'S' || $Message->type === 'N' || $Message->type === 'A') {
               $this->apply($Operation, $Message);
            }

            continue;
         }

         $this->apply($Active, $Message);
         $this->retire($Active, $Message);
      }
   }

   /**
    * Absorb the answers owed to stand-ins leading the FIFO while a batch
    * behind them is still being flushed, and report whether one still leads.
    *
    * Messages past every queued entry answer that batch, which is not queued
    * yet: they wait in the backlog, delivered by read() first.
    */
   private function absorb (Operation $Operation): bool
   {
      $Head = $this->Pipeline[0] ?? null;

      // ?
      if ($Head === null || isset($this->abandoned[spl_object_id($Head)]) === false) {
         return false;
      }

      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         $this->abort($Operation, 'PostgreSQL socket is not available.');

         return false;
      }

      $bytes = @fread($socket, 65536);

      if ($bytes === false || $bytes === '') {
         // ?: Nothing yet on a socket that is still open — the answer is owed.
         if ($bytes === '' && feof($socket) === false) {
            return true;
         }

         $this->abort($Operation, $bytes === false ? 'PostgreSQL socket read failed.' : 'PostgreSQL socket closed.');

         return false;
      }

      $this->answered = true;

      try {
         $Messages = $this->Decoder->decode($bytes);
      }
      catch (Throwable $Throwable) {
         // ? Framing corruption cannot be resynchronized — kill the session.
         $this->abort($Operation, $Throwable->getMessage());

         return false;
      }

      // @@
      foreach ($Messages as $Message) {
         $Active = $this->Pipeline[0] ?? null;

         if ($Active === null) {
            $this->Backlog[] = $Message;

            continue;
         }

         $this->apply($Active, $Message);
         $this->retire($Active, $Message);
      }

      $Head = $this->Pipeline[0] ?? null;

      // :
      return $Head !== null && isset($this->abandoned[spl_object_id($Head)]);
   }

   /**
    * Retire the FIFO head once the message just applied to it terminated it.
    */
   private function retire (Operation $Active, Message $Message): void
   {
      // ?
      if ($Active->finished === false || ($Message->type !== 'Z' && $Active->state !== OperationStates::Finished)) {
         return;
      }

      // ! The entry retired is the one actually shifted off the FIFO —
      //   `$Active` only when nothing was pipelined. apply() can tear the FIFO
      //   down or a completion hook re-enter it, and a stand-in id left in
      //   `abandoned` is recycled by the next live operation, which check()
      //   would then skip as drained work.
      $Retired = array_shift($this->Pipeline) ?? $Active;

      // ? A stand-in is not an operation the pool ever assigned: draining it
      //   must not release a connection a second time.
      $id = spl_object_id($Retired);

      if (isset($this->abandoned[$id])) {
         unset($this->abandoned[$id]);
      }
      else {
         $this->Completed[] = $Retired;
      }
   }

   /**
    * Queue one operation as in-flight for ordered backend responses.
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
    * Apply a decoded backend message to an operation.
    *
    * Branch order matches per-query message frequency: every result emits
    * D × N + T + C + Z, so those four are checked first. Prepare-time and
    * connect-time messages live below.
    */
   private function apply (Operation $Operation, Message $Message): Operation
   {
      $type = $Message->type;

      if ($type === 'D') {
         $row = [];
         $values = $Message->fields['values'] ?? [];

         if (is_array($values)) {
            $columns = $Operation->columns;
            $types = $Operation->types;

            foreach ($values as $index => $value) {
               $key = $columns[$index] ?? (string) $index;
               $row[$key] = $this->cast($value, $types[$index] ?? 0);
            }

            $Operation->rows[] = $row;
         }

         return $Operation;
      }

      if ($type === 'C') {
         $command = $Message->fields['command'] ?? '';

         if (is_scalar($command) === false) {
            $command = '';
         }

         $command = (string) $command;
         $Operation->status = $command;

         // ? The backend answers a COMMIT with the ROLLBACK tag when the
         //   transaction block was aborted — some earlier statement in it
         //   failed and the caller carried on from the error. The tag is the
         //   only place that is reported: no ErrorResponse follows, so the
         //   operation carries no error of its own and used to resolve as a
         //   successful commit while the server had discarded every write in
         //   the transaction.
         if ($command === 'ROLLBACK' && str_starts_with(strtolower(ltrim($Operation->SQL)), 'commit')) {
            return $Operation->fail(
               'SQL transaction was rolled back by the server: a statement inside it had failed.'
            );
         }

         $parts = explode(' ', $command);
         $last = $parts[count($parts) - 1] ?? '0';
         $Operation->affected = is_numeric($last) ? (int) $last : 0;

         return $Operation;
      }

      if ($type === 'Z') {
         // ? A stand-in only drains an abandoned answer: nothing is resolved
         //   with it and no query event is emitted on its behalf.
         if ($this->abandoned !== [] && isset($this->abandoned[spl_object_id($Operation)])) {
            $this->discard($Operation);

            return $Operation->fail('PostgreSQL abandoned batch answer was drained.');
         }

         if ($Operation->state === OperationStates::Failed) {
            $this->discard($Operation);

            return $Operation;
         }

         if ($Operation->state === OperationStates::Authenticating || $Operation->state === OperationStates::Password) {
            if ($this->Authentication->authenticated === false) {
               return $Operation->fail('PostgreSQL authentication completed without AuthenticationOk.');
            }

            // @ Events — SQL connection ready (guarded: zero-alloc when no listeners).
            //   Not at AuthenticationOk: this ReadyForQuery would then answer the
            //   statement a listener sends, and the listener's row the caller's.
            //   Told before the pool may share the session: a listener that waits
            //   for something has not prepared it yet.
            $this->Connection->transition(ConnectionStates::Authenticated);
            $socket = $this->Connection->socket;
            $Emitter = Emitter::$Instance;
            $Emitter->check(Events::Connected) && Announcements::interject(Events::Connected, $this->Connection);

            // ? The session was lost, or the operation given up, while a listener waited:
            //   the connection may carry somebody else's handshake by now.
            if ($this->Connection->socket !== $socket) {
               if ($Operation->finished) {
                  return $Operation;
               }

               $Operation->quarantine = true;

               return $Operation->fail('PostgreSQL connection was torn down before the query was sent.');
            }

            $this->Connection->transition();
            $Operation->state = OperationStates::Querying;

            return $Operation;
         }

         $this->discard($Operation);

         return $Operation->resolve(new Result(
            $Operation->status,
            $Operation->rows,
            $Operation->columns,
            $Operation->affected
         ));
      }

      if ($type === 'T') {
         $Operation->columns = [];
         $Operation->types = [];
         $columns = $Message->fields['columns'] ?? [];

         if (is_array($columns)) {
            foreach ($columns as $column) {
               if (is_array($column) && isset($column['name']) && is_string($column['name'])) {
                  $Operation->columns[] = $column['name'];
                  $columnType = $column['type'] ?? 0;
                  $Operation->types[] = is_int($columnType) ? $columnType : 0;
               }
            }
         }

         // ! Record the layout under the statement that produced it: every later
         //   Bind of the same name answers with this same RowDescription, so the
         //   warm batch can stop asking for it (see prepare()).
         //
         //   ! The cache entry is the gate, not the name. A RowDescription still
         //   in flight when its statement is evicted would otherwise re-create a
         //   layout the driver no longer holds; the next cold re-Parse of that
         //   content-derived name restores the cache entry at ParseComplete, and
         //   a sibling composed before the new RowDescription would apply the
         //   PREVIOUS registration's columns and type OIDs. The backend cannot
         //   catch that — its plan is new, so `cached plan must not change result
         //   type` never fires — and the rows come back silently mislabelled and
         //   mis-cast.
         if ($Operation->statement !== '' && isset($this->statements[$Operation->statement])) {
            $this->layouts[$Operation->statement] = [
               'columns' => $Operation->columns,
               'types' => $Operation->types,
            ];
         }

         return $Operation;
      }

      // @ NoData — the statement produces no result columns. That is a layout
      //   too: caching it lets the warm batch skip its portal Describe. Same
      //   gate as the RowDescription branch above.
      if ($type === 'n') {
         if ($Operation->statement !== '' && isset($this->statements[$Operation->statement])) {
            $this->layouts[$Operation->statement] = ['columns' => [], 'types' => []];
         }

         return $Operation;
      }

      // @ Extended query no-ops — Bind / PortalSuspended / CloseComplete.
      if ($type === '2' || $type === 's' || $type === '3') {
         return $Operation;
      }

      if ($type === '1') {
         // ! Unconditional — the driver model mirrors the backend truth; a
         //   zero statements budget discards transiently at ReadyForQuery.
         if ($Operation->statement !== '') {
            // @ ParseComplete settles this operation's sent marker. Any Close
            //   queued while the Parse was unanswered described an older
            //   registration and is stale now that this one exists.
            $this->release($Operation->statement, answered: true);
            // ! A ParseComplete announces a NEW registration of this name. Any
            //   layout still held describes the old one and must not survive
            //   into the window this cache() opens.
            unset($this->closing[$Operation->statement], $this->layouts[$Operation->statement]);
            $this->cache($Operation->statement);
            $Operation->prepared = true;
         }

         return $Operation;
      }

      if ($type === 't') {
         $parameters = $Message->fields['parameters'] ?? [];
         $Operation->parameterTypes = [];

         if (is_array($parameters)) {
            foreach ($parameters as $parameter) {
               $Operation->parameterTypes[] = is_int($parameter) ? $parameter : 0;
            }
         }

         if ($Operation->statement !== '') {
            $this->cache($Operation->statement, $Operation->parameterTypes);
         }

         return $Operation;
      }

      if ($type === 'E') {
         $message = $Message->fields['message'] ?? 'PostgreSQL error.';
         // ! SQLSTATE — the locale-independent failure identity (field `C`)
         $code = $Message->fields['code'] ?? '';
         $code = is_string($code) ? $code : '';

         if (is_scalar($message) === false) {
            $message = 'PostgreSQL error.';
         }

         // ? No ReadyForQuery follows
         if ($this->judge($Message)) {
            return $this->end($Operation, (string) $message, $code === '' ? null : $code);
         }

         if ($Operation->statement !== '') {
            if ($Operation->prepared === false) {
               // ? No ParseComplete arrived — the backend never registered the
               //   statement. This ErrorResponse is therefore the protocol
               //   answer that may release its sent marker.
               $this->release($Operation->statement, answered: true);
               $this->evict($Operation->statement);
               $Operation->prepared = false;
            }
            elseif (isset($this->statements[$Operation->statement]) === false) {
               // ? A warm operation can outlive the cache entry it used. Its
               //   error does not answer a newer sibling's Parse for the same
               //   content-derived name, so ordinary eviction preserves that
               //   sent marker until its own response arrives.
               $this->evict($Operation->statement);
               $Operation->prepared = false;
            }
            else {
               // ? Only errors that invalidate the server-side statement evict
               //   it — a runtime SQLSTATE (duplicate key, division by zero,
               //   timeout...) leaves the prepared statement usable.
               if ($code === '' || $code === '0A000' || $code === '26000') {
                  $this->evict($Operation->statement);
                  $Operation->prepared = false;
               }
            }
         }

         return $Operation->fail((string) $message, $code === '' ? null : $code);
      }

      if ($type === 'R') {
         $code = $Message->fields['code'] ?? -1;

         if (is_int($code) === false) {
            $code = -1;
         }

         if ($code === 0) {
            $this->Authentication->authenticated = true;

            return $Operation;
         }

         // ? A `prefer` session that fell back to plaintext (`N`) must not hand
         //   the password — in cleartext, or as an MD5 response relayable or
         //   crackable offline — to whoever answered: an on-path attacker can
         //   refuse TLS and ask for either. SCRAM never sends the password and
         //   goes on (at an iteration floor, below); a loopback host has no path
         //   to attack; `disable` declares plaintext.
         if (($code === 3 || $code === 5) && $this->downgraded) {
            $method = $code === 3 ? 'cleartext' : 'MD5';
            $Operation->quarantine = true;

            return $Operation->fail(
               "PostgreSQL server {$this->Config->host}:{$this->Config->port} declined TLS and then requested {$method} password authentication: the password is not sent over plaintext under secure.mode => 'prefer'. Enable TLS on the server, or set secure.mode => 'disable' to accept plaintext authentication."
            );
         }

         $Encoder = $this->Encoder;

         if ($code === 3) {
            $Operation->write = $Encoder->encode(Encoder::PASSWORD, $this->Config->password);
            $Operation->state = OperationStates::Password;

            return $Operation;
         }

         if ($code === 5) {
            $salt = $Message->fields['salt'] ?? '';

            if (is_string($salt) === false) {
               return $Operation->fail('PostgreSQL MD5 authentication salt is invalid.');
            }

            $Operation->write = $Encoder->encode(Encoder::PASSWORD, $this->Authentication->hash($salt));
            $Operation->state = OperationStates::Password;

            return $Operation;
         }

         if ($code === 10) {
            $mechanisms = $Message->fields['mechanisms'] ?? [];

            if (is_array($mechanisms) === false) {
               return $Operation->fail('PostgreSQL SASL mechanisms are invalid.');
            }

            $mechanismList = [];

            foreach ($mechanisms as $mechanism) {
               if (is_string($mechanism)) {
                  $mechanismList[] = $mechanism;
               }
            }

            try {
               $start = $this->Authentication->start($mechanismList);
            }
            catch (InvalidArgumentException $Exception) {
               $Operation->quarantine = true;

               return $Operation->fail($Exception->getMessage());
            }

            $Operation->write = $Encoder->encode(Encoder::SASL, $start);
            $Operation->state = OperationStates::Password;

            return $Operation;
         }

         if ($code === 11) {
            $message = $Message->fields['data'] ?? '';

            if (is_string($message) === false) {
               return $Operation->fail('PostgreSQL SASL continue message is invalid.');
            }

            // ? A downgraded session runs SCRAM only at the iteration floor
            //   (PostgreSQL's default, RFC 7677's minimum): a cheaper count would
            //   hand an on-path attacker a proof as crackable offline as the MD5
            //   response refused above. The count is judged by the same strict
            //   parse that derives the key; a malformed or ambiguous message
            //   fails the session.
            $floor = $this->downgraded ? self::ITERATIONS : 1;
            try {
               $response = $this->Authentication->resume($message, $floor);
            }
            catch (InvalidArgumentException $Exception) {
               $iterations = $this->Authentication->iterations;
               $Operation->quarantine = true;

               return $Operation->fail($iterations > 0 && $iterations < $floor
                  ? "PostgreSQL server {$this->Config->host}:{$this->Config->port} declined TLS and then requested SCRAM with {$iterations} iterations (below {$floor}): the proof is not sent over plaintext under secure.mode => 'prefer'. Enable TLS on the server, or set secure.mode => 'disable' to accept plaintext authentication."
                  : $Exception->getMessage()
               );
            }

            $Operation->write = $Encoder->encode(Encoder::RESPONSE, $response);
            $Operation->state = OperationStates::Password;

            return $Operation;
         }

         if ($code === 12) {
            $message = $Message->fields['data'] ?? '';

            if (is_string($message) === false || $this->Authentication->finish($message) === false) {
               return $Operation->fail('PostgreSQL SASL server signature is invalid.');
            }

            return $Operation;
         }

         return $Operation->fail("PostgreSQL authentication method is not supported: {$code}.");
      }

      if ($type === 'K') {
         $process = $Message->fields['process'] ?? 0;
         $secret = $Message->fields['secret'] ?? 0;
         $this->identify(
            is_int($process) ? $process : 0,
            is_int($secret) ? $secret : 0
         );

         return $Operation;
      }

      if ($type === 'S') {
         $name = $Message->fields['name'] ?? '';
         $value = $Message->fields['value'] ?? '';

         if (is_string($name) && $name !== '' && is_string($value)) {
            $this->record($name, $value);
         }

         return $Operation;
      }

      if ($type === 'N') {
         $notice = $Message->fields['notice'] ?? [];
         $this->notice(is_array($notice) ? $notice : []);

         return $Operation;
      }

      if ($type === 'A') {
         $process = $Message->fields['process'] ?? 0;
         $channel = $Message->fields['channel'] ?? '';
         $payload = $Message->fields['payload'] ?? '';
         $this->notify(
            is_int($process) ? $process : 0,
            is_string($channel) ? $channel : '',
            is_string($payload) ? $payload : ''
         );

         return $Operation;
      }

      return $Operation;
   }

   /**
    * Cast one text-format PostgreSQL value to a PHP scalar when safe.
    */
   private function cast (mixed $value, int $type): mixed
   {
      if ($value === null || is_string($value) === false) {
         return $value;
      }

      return match ($type) {
         16 => $value === 't' || $value === 'true' || $value === '1',
         17 => $this->decode($value),
         20, 21, 23 => (int) $value,
         1082, 1083, 1114, 1184, 1266 => $this->parse($value),
         700, 701 => (float) $value,
         1700 => $value,
         default => $value,
      };
   }

   /**
    * Cast one PostgreSQL temporal text value.
    */
   private function parse (string $value): DateTimeImmutable|string
   {
      try {
         return new DateTimeImmutable($value);
      }
      catch (Throwable) {
         return $value;
      }
   }

   /**
    * Cast one PostgreSQL bytea text value, in either `bytea_output` format.
    *
    * `hex` (the server default) is `\x` plus two hex digits per byte. `escape`
    * writes a backslash as `\\`, any other byte outside printable ASCII as
    * `\ooo` octal and the rest as is, so it never starts with `\x` (that would
    * be `\\x`): the prefix alone tells the formats apart.
    */
   private function decode (string $value): string
   {
      // ?: hex
      if (str_starts_with($value, '\\x')) {
         $binary = hex2bin(substr($value, 2));

         return $binary === false ? $value : $binary;
      }

      // : escape — `stripcslashes()` reads `\\` and `\ooo` exactly as the
      //   server writes them, left to right.
      return str_contains($value, '\\') ? stripcslashes($value) : $value;
   }

   /**
    * Infer one PostgreSQL parameter OID.
    */
   private function infer (mixed $parameter, Operation $Operation, int $index): int
   {
      if (is_int($parameter)) {
         // ?: int4 only when the value fits — int8 otherwise, so magnitude
         //    joins the statement identity and can never truncate silently.
         return $parameter >= -2147483648 && $parameter <= 2147483647 ? 23 : 20;
      }

      if (is_bool($parameter)) {
         return 16;
      }

      if (is_float($parameter)) {
         return 701;
      }

      // ?: Strings and arrays carry no reliable OID — declaring a scalar OID
      //    pinned the backend to that type and broke column targets or array
      //    casts (`$1::bigint[]`). Always leave them for the backend to infer.
      if (is_string($parameter) || is_array($parameter)) {
         return 0;
      }

      $position = $index + 1;
      $pattern = '/\\$' . $position
         . '\\s*::\\s*([a-zA-Z_][a-zA-Z0-9_]*)'
         . '(?:\\s+(precision|varying)\\b)?'
         . '(?:\\s*\\([^)]*\\))?'
         . '(\\s*(?:\\[|\\barray\\b))?/i';

      if (preg_match($pattern, $Operation->SQL, $matches) !== 1) {
         return 0;
      }

      // ?: An array cast (`$1::int[]`, `$1::char(64)[]`, `$1::integer ARRAY`,
      //    `$1::double precision ARRAY`) must not infer its scalar element OID.
      if (($matches[3] ?? '') !== '') {
         return 0;
      }

      $name = strtolower((string) ($matches[1] ?? ''));
      $second = strtolower((string) ($matches[2] ?? ''));

      if ($name === 'double' && $second === 'precision') {
         return 701;
      }

      return match ($name) {
         'boolean', 'bool' => 16,
         'smallint', 'int2' => 21,
         'integer', 'int', 'int4' => 23,
         'bigint', 'int8' => 20,
         'real', 'float4' => 700,
         'float8' => 701,
         'text', 'varchar', 'char', 'bpchar' => 25,
         default => 0,
      };
   }
}
