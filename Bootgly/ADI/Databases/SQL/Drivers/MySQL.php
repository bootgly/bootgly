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


use function array_key_first;
use function array_search;
use function array_shift;
use function array_splice;
use function array_unshift;
use function count;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function is_int;
use function is_resource;
use function is_string;
use function microtime;
use function ord;
use function preg_match;
use function rtrim;
use function spl_object_id;
use function str_repeat;
use function stream_socket_client;
use function stripos;
use function strlen;
use function strpos;
use function strtoupper;
use function substr;
use DateTimeImmutable;
use Throwable;
use WeakMap;
use WeakReference;

use Bootgly\ABI\Debugging\Data\Vars\Redactable;
use Bootgly\ABI\Debugging\Data\Vars\Redactable\Secret;
use Bootgly\ABI\Events\Emitter;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Events\Scheduler;
use Bootgly\ADI\Database\Announcements;
use Bootgly\ADI\Database\Config as DatabaseConfig;
use Bootgly\ADI\Database\Connection;
use Bootgly\ADI\Database\Connection\ConnectionStates;
use Bootgly\ADI\Database\Operation as DatabaseOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Operation\Result;
use Bootgly\ADI\Databases\SQL\Config;
use Bootgly\ADI\Databases\SQL\Driver;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Authentication;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Capabilities;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Decoder;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Encoder;
use Bootgly\ADI\Databases\SQL\Drivers\MySQL\Message;
use Bootgly\ADI\Databases\SQL\Events;
use Bootgly\ADI\Databases\SQL\Operation;


/**
 * MySQL/MariaDB client protocol implementation.
 *
 * The MySQL protocol is strictly request-response — there is no wire
 * pipelining. Co-located operations queue in a FIFO where only the head owns
 * the wire: any sibling advance pumps the shared read stream for the head and
 * the next queued command is written when the head completes.
 */
class MySQL extends Driver
{
   use Redactable;


   /**
    * What a kept session runs before anyone else does: named locks a command
    * took once its caller was gone — GET_LOCK granted after the caller
    * stopped waiting — must not outlive it on a pooled session.
    */
   private const string RESET = 'DO RELEASE_ALL_LOCKS()';
   /**
    * The errors a server hangs up after, and whether one counts against the
    * health of a replica: not when the statement caused it. Not the SQLSTATE
    * class `08`: 1047 is in it and leaves the session open.
    */
   private const array ENDINGS = [
      1053 => true, // Server shutdown in progress
      1153 => false, // Got a packet bigger than 'max_allowed_packet' bytes
      1156 => false, // Got packets out of order
      1158 => true, // Got an error reading communication packets
      1927 => true, // Connection was killed (MariaDB)
      // # MySQL only: from 4000 on, MariaDB has errors of its own (see fail())
      4031 => true, // Disconnected because of inactivity (MySQL)
      4081 => false, // Global connection memory limit exceeded (MySQL)
      4082 => false, // Connection memory limit exceeded (MySQL)
   ];

   // @ Statements one SQL text keeps for the types bound to it: past it, the
   //   oldest one leaves, and the types it had cost a prepare again.
   private const int VARIANTS = 8;
   // @ Statements named and not prepared yet
   private const int PENDING = 256;

   // * Config
   public Authentication $Authentication;
   public Encoder $Encoder;
   public Decoder $Decoder;

   // * Data
   /**
    * Prepared statements of the session, least recently used first, by a name
    * of this driver: one SQL text has a statement for each set of types.
    *
    * @var array<string,array{SQL:string,statement:int,parameters:int,columns:int}>
    */
   public private(set) array $statements = [];
   public private(set) int $thread = 0;
   public private(set) int $capabilities = 0;
   public private(set) string $version = '';
   public private(set) string $plugin = '';

   // * Metadata
   /** @var array<int,Operation> */
   private array $Pipeline = [];
   /** @var array<int,Operation> */
   private array $Completed = [];
   private string $nonce = '';
   private bool $encrypted = false;
   // @ This driver tore its session down and must never drive a replacement
   //   socket attached to the same Connection object.
   private bool $aborted = false;
   // @ The server sent a byte on this driver's connection (a driver dials once:
   //   a torn-down session gets a fresh driver). A hang-up before it did is a
   //   server that is not listening yet; one after it is not.
   private bool $answered = false;
   // # Current result set (only the pipeline head is on the wire)
   private int $expected = 0;
   /** @var array<int,array<string,int|string>> */
   private array $meta = [];
   private string $phase = '';
   private bool $draining = false;
   // @ The server finished answering the current command — the only point at
   //   which the pipeline head may leave the wire.
   private bool $synced = false;
   // @ The head command is whole on the wire; a partial write is not.
   private bool $flushed = false;
   // @ Operation whose command has begun reaching the socket — a re-entry must
   //   never splice bytes into a packet that is already partly on the wire.
   private null|Operation $Writing = null;
   // @ The pool took the head away — its response is drained into a stand-in.
   private bool $abandoned = false;
   /**
    * Whether this session still owes the answer of a detached stand-in head,
    * or of a session reset written behind it.
    */
   public bool $detached {
      get => $this->abandoned || $this->Reset !== null;
   }
   // @ The session reset already on the wire, absorbed like a stand-in once
   //   it reaches the head; null once drained. At most one is ever owed.
   private null|Operation $Reset = null;
   // @ COM_STMT_PREPARE response in flight for the pipeline head.
   private bool $preparing = false;
   // @ SQL text of each statement whose COM_STMT_PREPARE is composed and not
   //   answered — a sibling created inside that window must not prepare the
   //   same statement again.
   /** @var array<string,string> */
   private array $pending = [];
   // @ Types bound to each statement of one SQL text, two bytes per value as
   //   `Encoder::bind()` tells them, oldest first.
   /** @var array<string,array<string,string>> */
   private array $types = [];
   // @ Statements named so far: a name never serves twice, so a command that
   //   waits with one never meets the statement of other types behind it.
   private int $named = 0;
   // @ Parameters already bound of each operation that waits for its
   //   prepare-OK: the EXECUTE that follows it sends them as they are.
   /** @var WeakMap<Operation,string> */
   #[Secret]
   private WeakMap $Bound;
   // @ Parameter/column definition packets left to consume after prepare-OK.
   private int $definitions = 0;
   // @ Binary protocol rows (COM_STMT_EXECUTE) for the current result set.
   private bool $binary = false;
   // @ Server statement ids removed client-side, awaiting their wire close.
   /** @var array<int,true> */
   private array $closing = [];
   // @ Operations whose command already froze a server statement id and has not
   //   reached the socket yet, per id — a queued close waits for their bytes.
   //   Weak: an operation the caller drops must not pin an id forever.
   /** @var array<int,array<int,WeakReference<Operation>>> */
   private array $Holders = [];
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

      // * Metadata
      $this->Bound = new WeakMap;
   }

   /**
    * Create a MySQL query operation.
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
    * Prepare an operation for MySQL execution.
    */
   public function prepare (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('MySQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      $Operation->Connection = $this->Connection;
      $Operation->Protocol = $this;
      $Operation->state = OperationStates::Queued;

      try {
         if ($Operation->parameters === []) {
            $Operation->write = $this->Encoder->encode(Encoder::QUERY, $Operation->SQL);

            return $Operation;
         }

         // # Binary protocol — one prepared statement per SQL text and types
         //   bound to it
         $count = count($Operation->parameters);

         try {
            $types = '';
            $bound = $this->Encoder->bind($Operation->parameters, $types);
         }
         // @ A value the encoder refuses: with a statement at hand the EXECUTE
         //   below refuses it again, and without one the prepare-OK comes first.
         catch (Throwable) {
            $bound = $Operation->parameters;
            $types = str_repeat("\x06\x00", $count);
         }

         $Operation->statement = $this->sign($Operation->SQL, $types);
         $entry = $this->statements[$Operation->statement] ?? null;
         // ! Stale flags from a previous attempt never survive into this one
         $Operation->prepared = $entry !== null;

         if ($entry !== null) {
            // ? COM_STMT_EXECUTE carries no count of its own: the server reads
            //   as many values as the statement declared, so one too many or
            //   too few shifts every value into the wrong bytes — stored as
            //   numbers nobody bound, with no error.
            if ($count !== $entry['parameters']) {
               $noun = $entry['parameters'] === 1 ? 'parameter' : 'parameters';

               return $Operation->fail("MySQL statement expects {$entry['parameters']} {$noun}, {$count} given.");
            }

            // @ Cache hit — LRU touch and execute directly.
            unset($this->statements[$Operation->statement]);
            $this->statements[$Operation->statement] = $entry;

            $Operation->write = $this->Encoder->encode(Encoder::EXECUTE, [
               'statement' => $entry['statement'],
               'parameters' => $bound,
            ]);

            // ! These bytes carry the server id, and they may sit in the FIFO
            //   for several round-trips before they are flushed — hold the id
            //   against any close queued in the meantime.
            $this->Holders[$entry['statement']][spl_object_id($Operation)] = WeakReference::create($Operation);

            return $Operation;
         }

         // ? A sibling already has a COM_STMT_PREPARE in flight for this SQL.
         //   Leave the command unencoded: the FIFO head re-derives it at flush
         //   time, by which point the prepare-OK has landed and it becomes a
         //   cache-hit COM_STMT_EXECUTE. Preparing it again would strand the
         //   id this one is about to displace. The head itself never skips —
         //   that is what makes a marker left behind by a dead owner cost one
         //   extra pass instead of a hang.
         if (isset($this->pending[$Operation->statement]) && ($this->Pipeline[0] ?? null) !== $Operation) {
            $Operation->write = '';

            return $Operation;
         }

         // : Cache miss — COM_STMT_PREPARE first; EXECUTE follows the prepare-OK
         $this->pending[$Operation->statement] = $Operation->SQL;

         if (is_string($bound)) {
            $this->Bound[$Operation] = $bound;
         }

         $Operation->write = $this->Encoder->encode(Encoder::PREPARE, $Operation->SQL);

         return $Operation;
      }
      catch (Throwable $Throwable) {
         return $Operation->fail($Throwable->getMessage());
      }
   }

   /**
    * Advance a MySQL operation.
    */
   public function advance (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('MySQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      // ?
      if ($Operation->finished) {
         return $Operation;
      }

      if ($this->aborted) {
         $Operation->quarantine = true;

         return $Operation->fail('MySQL connection was torn down before the query was sent.');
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
         // ? The dial may still be in flight, or may have FAILED — which the
         //   first read then reported as `MySQL socket read failed.`, naming
         //   neither the endpoint nor the cause.
         $established = $this->Connection->establish();

         if ($established === null) {
            return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
         }

         if ($established === false) {
            return $this->abort($Operation, "MySQL connection failed: {$this->Connection->failure}.");
         }

         // @ The server speaks first — wait for the greeting packet.
         $this->Connection->transition(ConnectionStates::Startup);
         $this->Authentication->authenticated = false;
         $this->encrypted = false;
         $Operation->state = OperationStates::Startup;

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Startup) {
         $state = $this->read($Operation);

         if ($state !== OperationStates::Startup) {
            return $this->advance($Operation);
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::SSLRequest) {
         if ($this->flush($Operation) === false) {
            return $Operation;
         }

         $Operation->state = OperationStates::SSLHandshake;

         return $this->advance($Operation);
      }

      if ($Operation->state === OperationStates::SSLHandshake) {
         try {
            $encrypted = $this->Connection->encrypt();
         }
         catch (Throwable $Throwable) {
            $Operation->quarantine = true;

            return $Operation->fail("MySQL TLS handshake failed: {$Throwable->getMessage()}");
         }

         if ($encrypted === true) {
            $this->encrypted = true;
            $this->respond($Operation, 2);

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

         return $Operation->fail('MySQL TLS handshake failed.');
      }

      if ($Operation->state === OperationStates::Password) {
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

      if ($Operation->state === OperationStates::Querying) {
         // ? Strict request-response — only the pipeline head owns the wire.
         $this->queue($Operation);

         if ($this->Pipeline[0] !== $Operation) {
            // @ A sibling command is on the wire — pump its read path.
            $this->read($Operation);

            if ($Operation->finished) {
               return $Operation;
            }

            // ? The head is half written: the server answers nobody before the
            //   rest of it
            $Holder = $this->Writing;

            if ($Holder !== null && $Holder !== $Operation && $Holder->deadline > 0.0) {
               // ?: Inside its own deadline its caller still advances it; past
               //    it nobody does any more, so this wait looks again by then.
               if (microtime(true) < $Holder->deadline) {
                  return $this->await($Operation, Scheduler::SCHEDULE_READ, $Holder->deadline);
               }

               if ($this->recover($Holder) === false) {
                  return $this->await($Operation, Scheduler::SCHEDULE_WRITE);
               }

               // ? The transport failed under it, or its caller had cancelled it
               if ($this->aborted) {
                  return $this->advance($Operation);
               }
            }

            // ? The read may have promoted this command and written it already,
            //   from a nested advance() — a sibling ahead of it that failed to
            //   encode hands the wire on. Writing it again here would run it
            //   twice and shift every answer behind it onto the wrong caller.
            if ($this->Pipeline[0] !== $Operation || $Operation->state !== OperationStates::Querying) {
               return $this->await($Operation, Scheduler::SCHEDULE_READ);
            }
         }

         if ($Operation->write === '') {
            $this->prepare($Operation);

            // ? It could not be encoded — a value that cannot be bound, a
            //   count the statement does not take — so nothing of it reached
            //   the wire. Left at the head, it would read as a flushed command
            //   no answer ever retires, wedging every caller queued behind it.
            //   It leaves the FIFO instead, and the next command takes the wire.
            if ($Operation->finished) {
               array_shift($this->Pipeline);
               $this->Completed[] = $Operation;

               $Head = $this->Pipeline[0] ?? null;

               if ($Head !== null && $Head->finished === false && $Head->state === OperationStates::Querying) {
                  $this->advance($Head);
               }

               return $Operation;
            }

            $Operation->state = OperationStates::Querying;
         }

         // ! Pending COM_STMT_CLOSE packets ride ahead of the next command —
         //   rendered once per command: a partial-flush re-entry keeps
         //   $writing === $Operation, and prepending to a remainder would
         //   splice a close into the middle of a packet already on the wire.
         if ($this->closing !== [] && $this->Writing !== $Operation) {
            $closes = '';

            foreach ($this->closing as $statement => $queued) {
               // ? A queued close must never decapitate a command that already
               //   froze the id — this batch included, since it is still a
               //   holder until its own bytes are out. It stays queued and
               //   rides the first flush that no longer owes it.
               if ($this->scan($statement)) {
                  continue;
               }

               $closes .= $this->Encoder->encode(Encoder::CLOSE, $statement);
               unset($this->closing[$statement]);
            }

            $Operation->write = $closes . $Operation->write;
         }

         // ! A half-written command can never be reconciled with the server —
         //   the head only counts as flushed once the whole packet is out.
         $this->flushed = false;
         $this->Writing = $Operation;

         if ($this->flush($Operation) === false) {
            return $Operation;
         }

         $this->clear();
         $this->flushed = true;
         $this->Writing = null;
         $this->free($Operation);
         $this->preparing = $Operation->statement !== '' && $Operation->prepared === false;
         $this->binary = $Operation->prepared;
         $Operation->state = OperationStates::Reading;

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      if ($Operation->state === OperationStates::Reading) {
         $state = $this->read($Operation);

         if ($state === OperationStates::Finished || $state === OperationStates::Failed) {
            return $Operation;
         }

         // ? A prepare-OK re-queued the command as COM_STMT_EXECUTE
         if ($state === OperationStates::Querying) {
            return $this->advance($Operation);
         }

         return $this->await($Operation, Scheduler::SCHEDULE_READ);
      }

      return $Operation;
   }

   /**
    * Check whether the server owes this operation an answer: only the FIFO
    * head ever writes, and a command counts as sent once it is whole on the
    * wire. A sibling waiting behind the head and a session still in its
    * handshake are owed nothing, and neither is a parameterized command while
    * only its COM_STMT_PREPARE is out: the statement itself is the EXECUTE
    * that follows the prepare-OK. `KILL QUERY` names the session, so a kill
    * sent for any of them lands on whatever the session runs instead.
    *
    * A head partly written is committed: the rest of it must follow, or the
    * session dies, and with it every caller handed that connection —
    * including the ones this driver has not seen yet.
    */
   public function owe (DatabaseOperation $Operation): bool
   {
      // ? Only the head ever writes.
      if (($this->Pipeline[0] ?? null) !== $Operation) {
         return false;
      }

      // ? Partly written: the rest must follow, or the session drops with
      //   every caller handed it, queued here or not yet.
      if ($this->flushed === false) {
         return true;
      }

      // :
      return $this->preparing === false && $this->phase !== 'definitions';
   }

   /**
    * Kill the in-flight command through a separate connection.
    *
    * MySQL cancellation is advisory: the side channel authenticates a fresh
    * session and issues `KILL QUERY {thread}`. The main operation remains
    * pending until the server reports ERR/OK on the main socket, or until the
    * operation deadline expires. The side channel only supports the fast
    * authentication paths — full caching_sha2 authentication aborts. A kill
    * is sent only for the command the session is executing — the head, whole
    * on the wire (`owe()`) — and counts only once the server answers it OK:
    * any other operation, and one whose kill is refused, is returned
    * untouched, with `cancelled` false.
    */
   public function cancel (DatabaseOperation $Operation): DatabaseOperation
   {
      if ($Operation instanceof Operation === false) {
         return $Operation->fail('MySQL requires an SQL operation.');
      }

      /** @var Operation $Operation */

      // ? The session is running somebody else's command, or none of this
      //   one yet: a kill would stop that instead.
      if ($this->flushed === false || $this->owe($Operation) === false) {
         return $Operation;
      }

      if ($this->thread <= 0) {
         return $Operation->fail('MySQL cancellation requires the greeting thread id.');
      }

      $target = "tcp://{$this->Config->host}:{$this->Config->port}";
      $errorCode = 0;
      $error = '';
      $socket = @stream_socket_client($target, $errorCode, $error, $this->Config->timeout);

      if ($socket === false) {
         $message = $error !== '' ? $error : 'native stream returned false';

         return $Operation->fail("MySQL cancel connection failed: {$message}.");
      }

      try {
         // ! Side-channel session — isolated decoder, blocking I/O
         $Decoder = new Decoder;
         $Queue = [];
         $Message = $this->pull($socket, $Decoder, $Queue);

         if ($Message === null || ord($Message->payload[0] ?? "\0") === 0xFF) {
            return $Operation->fail('MySQL cancel greeting failed.');
         }

         $fields = $Decoder->read($Message->payload, 'greeting');
         $server = $fields['capabilities'] ?? 0;
         $server = is_int($server) ? $server : 0;
         $nonce = $fields['nonce'] ?? '';
         $nonce = rtrim(is_string($nonce) ? $nonce : '', "\0");
         $plugin = $fields['plugin'] ?? '';
         $plugin = is_string($plugin) && $plugin !== '' ? $plugin : Authentication::NATIVE;
         $capabilities = (
            Capabilities::PROTOCOL_41
            | Capabilities::SECURE_CONNECTION
            | Capabilities::PLUGIN_AUTH
            | Capabilities::PLUGIN_AUTH_LENENC
         ) & $server;

         $auth = $this->Authentication->scramble($plugin, $nonce);
         // ! Suppressed and checked: a failed write never throws with the
         //   authentication packet in the frame of PHP's own fwrite()
         $written = @fwrite($socket, $this->Encoder->encode(Encoder::RESPONSE, [
            'capabilities' => $capabilities,
            'auth' => $auth,
            'plugin' => $plugin,
            'config' => $this->Config,
         ], $Message->sequence + 1));
         if ($written === false) {
            return $Operation->fail('MySQL cancel authentication failed.');
         }

         // @@ Authentication — fast paths only
         while (true) {
            $Message = $this->pull($socket, $Decoder, $Queue);

            if ($Message === null) {
               return $Operation->fail('MySQL cancel authentication failed.');
            }

            $first = ord($Message->payload[0] ?? "\0");

            if ($first === 0x00) {
               break;
            }

            if ($first === 0xFF) {
               return $Operation->fail('MySQL cancel authentication rejected.');
            }

            // ? AuthSwitchRequest
            if ($first === 0xFE) {
               $payload = $Message->payload;
               $stop = strpos($payload, "\0", 1);

               if ($stop === false) {
                  return $Operation->fail('MySQL cancel authentication switch is malformed.');
               }

               $plugin = substr($payload, 1, $stop - 1);
               $nonce = rtrim(substr($payload, $stop + 1), "\0");
               $auth = $this->Authentication->scramble($plugin, $nonce);
               $written = @fwrite($socket, $this->Encoder->encode(Encoder::AUTH, $auth, $Message->sequence + 1));
               if ($written === false) {
                  return $Operation->fail('MySQL cancel authentication failed.');
               }

               continue;
            }

            // ? AuthMoreData — 0x03 fast success; anything else needs full auth
            if ($first === 0x01 && substr($Message->payload, 1) === "\x03") {
               continue;
            }

            return $Operation->fail('MySQL cancel requires fast authentication on the side channel.');
         }

         // @ KILL QUERY — advisory; the main operation resolves on its own socket
         $written = @fwrite($socket, $this->Encoder->encode(Encoder::QUERY, "KILL QUERY {$this->thread}"));
         if ($written === false) {
            return $Operation;
         }
         $Message = $this->pull($socket, $Decoder, $Queue);

         // ? Only an OK means the server took the kill. Refused, the command
         //   keeps running and resolves on its own socket as if never
         //   cancelled — failing it here would report a statement that may
         //   still commit.
         if ($Message === null || ord($Message->payload[0] ?? "\xFF") !== 0x00) {
            return $Operation;
         }

         $Operation->cancelled = true;

         // :
         return $Operation;
      }
      finally {
         fclose($socket);
      }
   }

   /**
    * Reconcile the wire when the pool abandons one operation.
    *
    * Reached by the pool's own routes — an elapsed deadline, a cancel that
    * never reached the server, a transaction teardown — where nobody is left
    * to hand the connection to the next caller until a sibling reads it. A
    * head whose command is whole on the wire therefore keeps its session only
    * while a sibling is queued behind it to pump the answer, and a sibling
    * leaving the FIFO behind a stand-in head keeps it only while another
    * sibling stays behind that head. With none, the session is dropped. Every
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

      // ? Draining needs a reader: the pool has already released this
      //   operation, so only a sibling advance still pumps this socket. Only
      //   a live sibling reads: never the stand-in head, nor an entry already
      //   finished, which nobody advances again.
      if ($index !== null && ($index === 0 ? $this->flushed : $this->abandoned)) {
         $readers = 0;

         foreach ($this->Pipeline as $position => $Queued) {
            if (
               $Queued !== $Operation
               && $Queued->finished === false
               && $Queued !== $this->Reset
               && ($position !== 0 || $this->abandoned === false)
            ) {
               $readers++;
            }
         }

         if ($readers === 0) {
            /** @var Operation $Operation */
            $this->abort($Operation, 'MySQL abandoned command has no reader left to drain its response.');

            return;
         }
      }

      $this->detach($Operation);
   }

   /**
    * Reconcile the wire for one operation whose caller stopped waiting,
    * keeping the session whenever its command is whole on the wire.
    *
    * Only the FIFO head ever owns the wire, so a queued sibling is provably
    * clean and simply leaves the queue. The head is replaced by a detached
    * stand-in that drains the response the server is still sending — the
    * operation object belongs to the pool from here on, and a fallback retry
    * may already be running it on another connection. No reader is required:
    * `check()` ignores a stand-in head, so the pool hands the connection to
    * the next operation, which queues behind it and pumps it. Only a command
    * that never made it whole onto the wire drops the session.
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

      // ? This connection never queued it, so it wrote nothing for it.
      if ($index === null) {
         return;
      }

      /** @var Operation $Operation */

      // @ A sibling that never wrote just leaves the FIFO.
      if ($index !== 0) {
         array_splice($this->Pipeline, $index, 1);

         return;
      }

      // ? A partially written command leaves the server parsing a packet that
      //   never ends — the session can never be resynchronized.
      if ($this->flushed === false) {
         $this->abort($Operation, 'MySQL operation was abandoned before its command reached the wire.');

         return;
      }

      // @ Detach the operation from the wire — its response is applied to a
      //   stand-in nobody waits for, so the object the pool took away is
      //   never read, written or resolved by this driver again. It is failed
      //   from the start, so its end is not announced (see `Operation::fail()`).
      $Stand = new Operation(null, $Operation->SQL);
      $Stand->state = OperationStates::Failed;
      $Stand->statement = $Operation->statement;
      $Stand->prepared = $Operation->prepared;

      $this->Pipeline[0] = $Stand;
      $this->abandoned = true;
      $this->draining = true;
   }

   /**
    * Write a session reset behind everything this session still owes.
    *
    * `DO RELEASE_ALL_LOCKS()` releases every named lock the session holds. The
    * classic protocol lets it be written now: the server reads it once it
    * finishes the response in progress, even if nobody reads, and its OK — or
    * the ERR of a server without that function — is absorbed like a stand-in's
    * before any queued command is written. The pool asks for it as it returns
    * the session to idle, where nobody else owes work on it. A command half
    * on the wire is never interleaved: the reset is refused instead. A reset
    * still owed covers every later request: only the head writes, and a queued
    * command becomes the head only once the reset is drained — whatever is
    * queued behind it never reached the server.
    */
   public function reset (): bool
   {
      $socket = $this->Connection->socket;

      // ? Nothing left to reset on: the session is gone.
      if ($this->aborted || is_resource($socket) === false) {
         return false;
      }

      // ?: Already owed — ahead of everything not yet written.
      if ($this->Reset !== null) {
         return true;
      }

      // ? A command is half on the wire: the reset would land inside it.
      if ($this->Writing !== null) {
         return false;
      }

      $write = $this->Encoder->encode(Encoder::QUERY, self::RESET);
      $written = @fwrite($socket, $write);

      // ? Partly written, the reset leaves the server reading a packet that
      //   never ends — the session can never be resynchronised. Not written
      //   at all, the stream is full: the server is not reading, and nothing
      //   tells when it will.
      if ($written !== strlen($write)) {
         return false;
      }

      $Stand = new Operation(null, self::RESET);
      $Stand->state = OperationStates::Failed;
      $this->Reset = $Stand;

      // @ Its place in the FIFO is its place on the wire: behind a head whose
      //   command is whole on the wire, ahead of every command not written yet.
      if ($this->Pipeline !== [] && $this->flushed) {
         array_splice($this->Pipeline, 1, 0, [$Stand]);

         return true;
      }

      array_unshift($this->Pipeline, $Stand);
      $this->flushed = true;
      $this->abandoned = true;
      $this->draining = true;

      // :
      return true;
   }

   /**
    * Check whether this connection still owes a reply to a queued operation
    * somebody waits for.
    */
   public function check (): bool
   {
      // @@ A finished entry is not work in flight: the read loop keeps it only
      //    until the message that terminates it arrives, and it stays at its
      //    slot to absorb that message whoever reads next. Reading a non-empty
      //    FIFO as "still busy" gates release() off for the connection's life
      //    when the command that failed was answered in two reads. A stand-in
      //    head is not work in flight either: nobody waits for its response,
      //    and the next operation handed this connection queues behind it and
      //    drains it.
      foreach ($this->Pipeline as $index => $Queued) {
         if (($index === 0 && $this->abandoned) || $Queued === $this->Reset) {
            continue;
         }

         if ($Queued->finished === false) {
            return true;
         }
      }

      // :
      return false;
   }

   /**
    * Pull one packet from a blocking side-channel socket.
    *
    * @param resource $socket
    * @param array<int,Message> $Queue
    */
   private function pull (mixed $socket, Decoder $Decoder, array &$Queue): null|Message
   {
      // ?: Packets decoded by a previous read
      if ($Queue !== []) {
         return array_shift($Queue);
      }

      // @@ Blocking read until one packet decodes or the stream ends
      while (true) {
         $bytes = @fread($socket, 8192);

         if ($bytes === false || ($bytes === '' && feof($socket))) {
            return null;
         }

         $Queue = $Decoder->decode($bytes);

         if ($Queue !== []) {
            return array_shift($Queue);
         }
      }
   }

   /**
    * Probe an idle session before the pool lends it (see `Driver::probe()`).
    * The server never speaks unasked except to say goodbye (4031): any packet ends it.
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

      // ?:
      if ($owed === false && $this->Connection->listen() === '') {
         return true;
      }

      // @ Nobody asked for this: its end is not announced
      $Idle = new Operation(null, '');
      $Idle->state = OperationStates::Failed;
      $this->abort($Idle, 'MySQL socket closed.');

      // :
      return false;
   }

   /**
    * Drain operations completed while reading queued responses.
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
    * Attach cached read/write readiness to an operation, bounded by its deadline
    * or by `$wake` when that comes first.
    */
   private function await (Operation $Operation, int $flag, float $wake = 0.0): Operation
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         return $this->abort($Operation, 'MySQL socket is not available.');
      }

      // @ Invalidate Readiness cache when the socket changes.
      if ($this->cachedSocket !== $socket) {
         $this->cachedSocket = $socket;
         $this->ReadReadiness = null;
         $this->WriteReadiness = null;
      }

      $deadline = $Operation->deadline;

      if ($wake > 0.0 && ($deadline <= 0.0 || $wake < $deadline)) {
         $deadline = $wake;
      }

      if ($flag === Scheduler::SCHEDULE_WRITE) {
         $Readiness = $this->WriteReadiness
            ?? ($this->WriteReadiness = Readiness::write($socket, $deadline));
      }
      else {
         $Readiness = $this->ReadReadiness
            ?? ($this->ReadReadiness = Readiness::read($socket, $deadline));
      }

      $Readiness->renew($deadline);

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
         $this->abort($Operation, 'MySQL socket is not available.');

         return false;
      }

      $written = @fwrite($socket, $Operation->write);

      if ($written === false) {
         $this->abort($Operation, 'MySQL socket write failed.');

         return false;
      }

      if ($written === 0) {
         if (feof($socket)) {
            $this->abort($Operation, 'MySQL socket closed during write.');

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
    * Write the rest of a head past its deadline, which nobody advances any more:
    * the operations queued behind it wait for that packet to end.
    *
    * @return bool False while part of it is still to be written.
    */
   private function recover (Operation $Holder): bool
   {
      // ? Its caller took it back: completing it would run it.
      if ($Holder->revoked) {
         $this->abort($Holder, 'MySQL operation was withdrawn while writing its command.');

         return true;
      }

      // ?: Still partial, or the transport failed under it
      if ($this->flush($Holder) === false) {
         return $this->aborted;
      }

      // ! Whole on the wire, so the server runs it and answers: the same
      //   bookkeeping its own flush performs, with the answer handed to a
      //   stand-in. The outcome its caller never sees is not to be run again by
      //   a fallback.
      $this->clear();
      $this->flushed = true;
      $this->Writing = null;
      $this->free($Holder);
      $this->preparing = $Holder->statement !== '' && $Holder->prepared === false;
      $this->binary = $Holder->prepared;
      $this->detach($Holder);

      $Holder->revoked = true;
      $Holder->expire();

      // :
      return true;
   }

   /**
    * Read and apply server packets from the socket.
    */
   private function read (Operation $Operation): OperationStates
   {
      $socket = $this->Connection->socket;

      if (is_resource($socket) === false) {
         $this->abort($Operation, 'MySQL socket is not available.');

         return $Operation->state;
      }

      $bytes = @fread($socket, 8192);

      if ($bytes === false || $bytes === '') {
         // ? Nothing yet on a socket that is still open
         if ($bytes === '' && feof($socket) === false) {
            return $Operation->state;
         }

         // ? Gone before a byte of the greeting: the peer took the connection
         //   and dropped it, closed or reset — what a published Docker port
         //   does while the server behind it is not listening yet.
         if ($Operation->state === OperationStates::Startup && $this->answered === false) {
            $this->abort(
               $Operation,
               "MySQL connection failed: {$this->Config->host}:{$this->Config->port} closed the connection before sending its greeting; the server may still be starting."
            );
         }
         else {
            $this->abort($Operation, $bytes === false ? 'MySQL socket read failed.' : 'MySQL socket closed.');
         }

         return $Operation->state;
      }

      $this->answered = true;

      // @ Framing and payload parsing share one guard: a packet that decodes
      //   into a length no payload can address is as unrecoverable as a broken
      //   header, and leaving the loop outside would let it escape advance().
      try {
         $Messages = $this->Decoder->decode($bytes);

         foreach ($Messages as $Message) {
            $Active = $this->Pipeline[0] ?? ($Operation->finished ? null : $Operation);

            if ($Active === null) {
               // ? An error behind the last answer: nobody asked, the session is over
               if (($Message->payload[0] ?? '') === "\xFF") {
                  $this->abort($Operation, 'MySQL socket closed.');

                  return $Operation->state;
               }

               continue;
            }

            $this->apply($Active, $Message);

            // ? Only a protocol sync point retires the head. An operation the
            //   pool finished from the outside — an elapsed deadline — still owns
            //   the wire until the server stops answering it: leaving earlier
            //   would hand its remaining packets to the next co-located command.
            if ($this->Pipeline !== [] && $this->synced === false) {
               continue;
            }

            if ($Active->finished) {
               if (($this->Pipeline[0] ?? null) === $Active) {
                  array_shift($this->Pipeline);

                  // ? An abandoned head is a stand-in the pool never assigned:
                  //   draining it must not release a connection a second time.
                  if ($this->abandoned === false) {
                     $this->Completed[] = $Active;
                  }

                  if ($Active === $this->Reset) {
                     $this->Reset = null;
                  }
               }

               $this->clear();

               // ? The next head is the session reset, already on the wire: its
               //   response is drained like a stand-in's.
               if ($this->Reset !== null && ($this->Pipeline[0] ?? null) === $this->Reset) {
                  $this->flushed = true;
                  $this->abandoned = true;
                  $this->draining = true;
               }
            }
         }
      }
      catch (Throwable $Throwable) {
         // ? Protocol corruption cannot be resynchronized — kill the session.
         //   abort() fails every queued sibling too, so the whole FIFO settles.
         $this->abort($Operation, $Throwable->getMessage());

         return $Operation->state;
      }

      // ? A sibling pump may have re-armed the head (prepare-OK re-queues the
      //   command as COM_STMT_EXECUTE). Push it to the wire now: event-driven
      //   callers only wake on socket reads, and this request-response socket
      //   stays silent until the head writes.
      $Head = $this->Pipeline[0] ?? null;

      if ($Head !== null && $Head !== $Operation && $Head->finished === false && $Head->state === OperationStates::Querying) {
         $this->advance($Head);
      }

      return $Operation->state;
   }

   /**
    * Queue one operation into the request-response FIFO.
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
    * Scan for an unsent command still carrying one server statement id.
    */
   private function scan (int $statement): bool
   {
      $Holders = $this->Holders[$statement] ?? [];

      // @@ Holders — a flushed or finished operation no longer holds anything:
      //    its EXECUTE bytes are already ordered ahead of any later close.
      foreach ($Holders as $id => $Reference) {
         $Held = $Reference->get();

         // ? Gone, flushed or finished — none of them still owes bytes carrying
         //   this id, so none of them can be decapitated by closing it.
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
    * Release the server statement id an operation was holding.
    */
   private function free (Operation $Operation): void
   {
      // ?
      if ($Operation->prepared === false || $this->Holders === []) {
         return;
      }

      // @@ Release by identity, not through the statement cache: the entry this
      //    operation froze may already have been evicted or overwritten, and
      //    resolving the id through the cache would then release the wrong
      //    bucket — or none at all.
      $id = spl_object_id($Operation);

      foreach ($this->Holders as $statement => $Holders) {
         if (isset($Holders[$id]) === false) {
            continue;
         }

         unset($this->Holders[$statement][$id]);

         if ($this->Holders[$statement] === []) {
            unset($this->Holders[$statement]);
         }
      }
   }

   /**
    * Reset the per-command result set state.
    */
   private function clear (): void
   {
      $this->expected = 0;
      $this->meta = [];
      $this->phase = '';
      $this->draining = false;
      $this->synced = false;
      $this->flushed = false;
      $this->abandoned = false;
      $this->preparing = false;
      $this->definitions = 0;
      $this->binary = false;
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
    * A dead socket can never deliver the responses the FIFO is waiting for:
    * every queued operation fails, the session state (statement ids, packet
    * buffer, pending closes) dies with the socket and the connection is
    * disconnected so the pool drops it instead of keeping it busy forever.
    */
   private function abort (Operation $Operation, string $error): Operation
   {
      // ! Session state — packets, statement ids and evictions die with the socket
      $this->clear();
      $this->closing = [];
      $this->Writing = null;
      $this->Reset = null;
      $this->statements = [];
      $this->types = [];
      $this->Bound = new WeakMap;
      $this->pending = [];
      $this->Holders = [];
      $this->Decoder = new Decoder;

      $Pipeline = $this->Pipeline;
      $this->Pipeline = [];

      // @@ Queued operations — completed[] hands the siblings to Pool::drain()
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
    * End the session on the error the server ended it with: the operation it
    * answers fails with that error, the others with the loss of the socket.
    */
   private function end (Operation $Operation, string $error, int $code): Operation
   {
      // ? Only its own pool call sends a sibling to another pool: that one is
      //   left to find the socket closed by itself.
      foreach ($this->Pipeline as $Queued) {
         if ($Queued !== $Operation && $Queued->finished === false && $Queued->retriable) {
            return $Operation->fail($error, (string) $code);
         }
      }

      $Operation->quarantine = self::ENDINGS[$code];
      $Operation->fail($error, (string) $code);

      return $this->abort($Operation, 'MySQL socket closed.');
   }

   /**
    * Apply a decoded server packet to an operation.
    */
   private function apply (Operation $Operation, Message $Message): Operation
   {
      $state = $Operation->state;

      // # Handshake phases
      if ($state === OperationStates::Startup) {
         return $this->greet($Operation, $Message);
      }

      if ($state === OperationStates::Authenticating || $state === OperationStates::Password) {
         return $this->authenticate($Operation, $Message);
      }

      // # Result flow
      $payload = $Message->payload;
      $first = ord($payload[0] ?? "\0");

      // # COM_STMT_PREPARE response
      if ($this->preparing) {
         $this->preparing = false;
         // ! The prepare is off the wire either way — a marker kept past this
         //   point would leak one entry per distinct SQL for the session.
         unset($this->pending[$Operation->statement]);

         if ($first === 0xFF) {
            unset($this->Bound[$Operation]);
            $this->forget($Operation->SQL, $Operation->statement);

            return $this->fail($Operation, $payload);
         }

         $fields = $this->Decoder->read($payload, 'prepared');
         $statement = $fields['statement'] ?? 0;
         $statement = is_int($statement) ? $statement : 0;
         $columns = $fields['columns'] ?? 0;
         $columns = is_int($columns) ? $columns : 0;
         $parameters = $fields['parameters'] ?? 0;
         $parameters = is_int($parameters) ? $parameters : 0;

         $existing = $this->statements[$Operation->statement] ?? null;

         // ? This prepare-OK displaces an id no other path would ever close:
         //   the LRU below closes what it *evicts*, discard() returns early
         //   while statements > 0 and abort() just empties the map. An
         //   overwrite also adds no entry, so it must never cost an eviction.
         if ($existing !== null) {
            $this->closing[$existing['statement']] = true;
         }
         // ? Cache full — evict the least recently used statement on the wire
         elseif ($this->SQLConfig->statements > 0 && count($this->statements) >= $this->SQLConfig->statements) {
            $evicted = (string) array_key_first($this->statements);
            $this->forget($this->statements[$evicted]['SQL'], $evicted);
         }

         $this->statements[$Operation->statement] = [
            'SQL' => $Operation->SQL,
            'statement' => $statement,
            'parameters' => $parameters,
            'columns' => $columns,
         ];

         // ? Named by a call of another number of values: its types are the
         //   ones of the call that executes it now, or none yet.
         $known = $this->types[$Operation->SQL][$Operation->statement] ?? null;

         if ($known !== null && strlen($known) !== $parameters * 2) {
            $types = '';

            try {
               $this->Encoder->bind($Operation->parameters, $types);
            }
            // @ Refused again, and told, by the EXECUTE below
            catch (Throwable) {
            }

            $this->types[$Operation->SQL][$Operation->statement] = strlen($types) === $parameters * 2
               ? $types
               : str_repeat("\x06\x00", $parameters);
         }

         // ! Parameter/column definition packets to consume (+EOFs pre-5.7.5)
         $eofs = ($this->capabilities & Capabilities::DEPRECATE_EOF)
            ? 0
            : ($parameters > 0 ? 1 : 0) + ($columns > 0 ? 1 : 0);
         $this->definitions = $parameters + $columns + $eofs;

         // ?: No definitions — the EXECUTE can go out immediately
         if ($this->definitions === 0) {
            return $this->execute($Operation);
         }

         $this->phase = 'definitions';

         return $Operation;
      }

      if ($this->phase === 'definitions') {
         $this->definitions--;

         // ?: Definitions consumed — re-queue the command as COM_STMT_EXECUTE
         if ($this->definitions <= 0) {
            $this->phase = '';

            return $this->execute($Operation);
         }

         return $Operation;
      }

      if ($this->phase === '') {
         if ($first === 0x00) {
            $fields = $this->Decoder->read($payload, 'ok');

            return $this->finish($Operation, $fields);
         }

         if ($first === 0xFF) {
            return $this->fail($Operation, $payload);
         }

         if ($first === 0xFB) {
            // ? LOCAL INFILE — the server is now waiting for file content this
            //   client never sends, so the wire can never resynchronize: the
            //   next command would be read as the contents of a file.
            return $this->abort($Operation, 'MySQL LOCAL INFILE requests are not supported.');
         }

         // ! Result set header — column count
         $cursor = 0;
         $this->expected = (int) $this->Decoder->slice($payload, $cursor);
         $this->phase = 'columns';

         return $Operation;
      }

      if ($this->phase === 'columns') {
         $column = $this->Decoder->read($payload, 'column');
         $name = $column['name'] ?? '';
         $name = is_string($name) ? $name : '';
         $type = $column['type'] ?? 0;
         $type = is_int($type) ? $type : 0;
         $flags = $column['flags'] ?? 0;
         $flags = is_int($flags) ? $flags : 0;
         $decimals = $column['decimals'] ?? 0;
         $decimals = is_int($decimals) ? $decimals : 0;
         $this->meta[] = [
            'name' => $name,
            'type' => $type,
            'flags' => $flags,
            'decimals' => $decimals,
         ];

         if ($this->draining === false) {
            $Operation->columns[] = $name;
            $Operation->types[] = $type;
         }

         if (count($this->meta) >= $this->expected) {
            $this->phase = ($this->capabilities & Capabilities::DEPRECATE_EOF) ? 'rows' : 'eof';
         }

         return $Operation;
      }

      if ($this->phase === 'eof') {
         // @ Column definition terminator (EOF) — rows follow.
         $this->phase = 'rows';

         return $Operation;
      }

      // # Rows
      if ($first === 0xFF) {
         return $this->fail($Operation, $payload);
      }

      $terminal = $first === 0xFE && (
         ($this->capabilities & Capabilities::DEPRECATE_EOF)
            ? strlen($payload) < Decoder::PAYLOAD_MAX
            : strlen($payload) < 9
      );

      if ($terminal) {
         $mode = ($this->capabilities & Capabilities::DEPRECATE_EOF) ? 'ok' : 'eof';
         $fields = $this->Decoder->read($payload, $mode);

         return $this->finish($Operation, $fields);
      }

      if ($this->draining === false) {
         $values = $this->Decoder->read($payload, $this->binary ? 'binary' : 'row', $this->meta);
         $row = [];

         foreach ($values as $index => $value) {
            $key = $Operation->columns[$index] ?? (string) $index;
            $column = $this->meta[$index] ?? [];
            $row[$key] = $this->cast($value, (int) ($column['type'] ?? 0), (int) ($column['flags'] ?? 0));
         }

         $Operation->rows[] = $row;
      }

      return $Operation;
   }

   /**
    * Re-queue a prepared command as COM_STMT_EXECUTE.
    */
   private function execute (Operation $Operation): Operation
   {
      // ! Sync point — the COM_STMT_PREPARE response is complete and the
      //   EXECUTE that follows is a new command on the wire.
      $this->synced = true;

      // ? The pool took this command away — execute nothing on its behalf and
      //   close the statement the abandoned prepare left on the server.
      if ($this->abandoned) {
         unset($this->Bound[$Operation]);
         $Operation->prepared = true;
         $this->discard($Operation);

         return $Operation->fail('MySQL abandoned prepared command was not executed.');
      }

      // ? Never re-arm an operation the pool already finished from the
      //   outside: its retry may be running on another connection by now.
      if ($Operation->finished) {
         unset($this->Bound[$Operation]);

         return $Operation;
      }

      $entry = $this->statements[$Operation->statement] ?? null;

      // ?
      if ($entry === null) {
         unset($this->Bound[$Operation]);

         return $Operation->fail('MySQL prepared statement metadata is missing.');
      }

      // ? The count the prepare-OK declared is the one the server reads — see
      //   prepare(). The statement stays cached: it is valid, the call is not.
      $count = count($Operation->parameters);

      if ($count !== $entry['parameters']) {
         // ! Without a cache nothing else ever closes the statement the
         //   prepare-OK just created — and the server caps them per instance.
         unset($this->Bound[$Operation]);
         $Operation->prepared = true;
         $this->discard($Operation);

         $noun = $entry['parameters'] === 1 ? 'parameter' : 'parameters';

         return $Operation->fail("MySQL statement expects {$entry['parameters']} {$noun}, {$count} given.");
      }

      try {
         // ! Pending COM_STMT_CLOSE packets are prepended by the Querying flush.
         $Operation->write = $this->Encoder->encode(Encoder::EXECUTE, [
            'statement' => $entry['statement'],
            'parameters' => $this->Bound[$Operation] ?? $Operation->parameters,
         ]);
         unset($this->Bound[$Operation]);

         // ! Same frozen shape as a cache hit — hold the id until it flushes.
         $this->Holders[$entry['statement']][spl_object_id($Operation)] = WeakReference::create($Operation);
      }
      catch (Throwable $Throwable) {
         // ! Same as a count refusal: without a cache, close what was prepared.
         unset($this->Bound[$Operation]);
         $Operation->prepared = true;
         $this->discard($Operation);

         return $Operation->fail($Throwable->getMessage());
      }

      $Operation->prepared = true;
      $Operation->state = OperationStates::Querying;

      // :
      return $Operation;
   }

   /**
    * Apply the server greeting: negotiate capabilities and TLS.
    */
   private function greet (Operation $Operation, Message $Message): Operation
   {
      // ? ERR packet instead of a greeting (server overloaded / host blocked)
      if (ord($Message->payload[0] ?? "\0") === 0xFF) {
         $Operation->quarantine = true;

         return $this->fail($Operation, $Message->payload);
      }

      try {
         $fields = $this->Decoder->read($Message->payload, 'greeting');
      }
      catch (Throwable $Throwable) {
         $Operation->quarantine = true;

         return $Operation->fail($Throwable->getMessage());
      }

      $server = $fields['capabilities'] ?? 0;
      $server = is_int($server) ? $server : 0;

      if (($server & Capabilities::PROTOCOL_41) === 0) {
         $Operation->quarantine = true;

         return $Operation->fail('MySQL server does not support protocol 4.1.');
      }

      // ! Server identity
      $thread = $fields['thread'] ?? 0;
      $version = $fields['version'] ?? '';
      $nonce = $fields['nonce'] ?? '';
      $plugin = $fields['plugin'] ?? '';
      $this->thread = is_int($thread) ? $thread : 0;
      $this->version = is_string($version) ? $version : '';
      $this->nonce = rtrim(is_string($nonce) ? $nonce : '', "\0");
      $this->plugin = is_string($plugin) && $plugin !== ''
         ? $plugin
         : Authentication::NATIVE;

      // ! Capability negotiation
      $desired = Capabilities::LONG_PASSWORD
         | Capabilities::LONG_FLAG
         | Capabilities::PROTOCOL_41
         | Capabilities::TRANSACTIONS
         | Capabilities::SECURE_CONNECTION
         | Capabilities::MULTI_RESULTS
         | Capabilities::PLUGIN_AUTH
         | Capabilities::PLUGIN_AUTH_LENENC
         | Capabilities::DEPRECATE_EOF;

      if ($this->Config->database !== '') {
         $desired |= Capabilities::CONNECT_WITH_DB;
      }

      $this->capabilities = $desired & $server;

      // # TLS
      $mode = $this->Config->secure['mode'];
      $TLS = $mode !== DatabaseConfig::SECURE_DISABLE && ($server & Capabilities::SSL) !== 0;

      if ($TLS === false && $mode !== DatabaseConfig::SECURE_DISABLE && $mode !== DatabaseConfig::SECURE_PREFER) {
         $Operation->quarantine = true;

         return $Operation->fail('MySQL server refused required TLS.');
      }

      if ($TLS) {
         $this->capabilities |= Capabilities::SSL;
         $this->Connection->transition(ConnectionStates::SSLRequest);
         $Operation->write = $this->Encoder->encode(Encoder::SSL, [
            'capabilities' => $this->capabilities,
         ], $Message->sequence + 1);
         $Operation->state = OperationStates::SSLRequest;

         return $Operation;
      }

      // :
      return $this->respond($Operation, $Message->sequence + 1);
   }

   /**
    * Build the HandshakeResponse41 write for the negotiated plugin.
    */
   private function respond (Operation $Operation, int $sequence): Operation
   {
      try {
         $auth = $this->Authentication->scramble($this->plugin, $this->nonce);
      }
      catch (Throwable $Throwable) {
         $Operation->quarantine = true;

         return $Operation->fail($Throwable->getMessage());
      }

      $Operation->write = $this->Encoder->encode(Encoder::RESPONSE, [
         'capabilities' => $this->capabilities,
         'auth' => $auth,
         'plugin' => $this->plugin,
         'config' => $this->Config,
      ], $sequence);
      $Operation->state = OperationStates::Password;

      return $Operation;
   }

   /**
    * Apply an authentication-phase packet.
    */
   private function authenticate (Operation $Operation, Message $Message): Operation
   {
      $payload = $Message->payload;
      $first = ord($payload[0] ?? "\0");

      if ($first === 0x00) {
         $this->Authentication->authenticated = true;

         $this->Connection->transition(ConnectionStates::Authenticated);

         // @ Events — SQL connection authenticated (guarded: zero-alloc when no listeners)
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

            return $Operation->fail('MySQL connection was torn down before the query was sent.');
         }

         $this->Connection->transition();
         $Operation->state = OperationStates::Querying;

         return $Operation;
      }

      if ($first === 0xFF) {
         return $this->fail($Operation, $payload);
      }

      // ? AuthSwitchRequest — restart the scramble with the requested plugin
      if ($first === 0xFE) {
         $cursor = 1;
         $stop = strlen($payload);
         $plugin = '';

         while ($cursor < $stop && $payload[$cursor] !== "\0") {
            $plugin .= $payload[$cursor];
            $cursor++;
         }

         $this->plugin = $plugin !== '' ? $plugin : Authentication::NATIVE;
         $this->nonce = rtrim(substr($payload, $cursor + 1), "\0");

         try {
            $auth = $this->Authentication->scramble($this->plugin, $this->nonce);
         }
         catch (Throwable $Throwable) {
            return $Operation->fail($Throwable->getMessage());
         }

         $Operation->write = $this->Encoder->encode(Encoder::AUTH, $auth, $Message->sequence + 1);
         $Operation->state = OperationStates::Password;

         return $Operation;
      }

      // ? AuthMoreData — caching_sha2_password continuation
      if ($first === 0x01) {
         $data = substr($payload, 1);

         // ?: Fast authentication success — the OK packet follows
         if ($data === "\x03") {
            return $Operation;
         }

         if ($data === "\x04") {
            // @ Full authentication — cleartext over TLS, pinned RSA key otherwise
            if ($this->encrypted) {
               $Operation->write = $this->Encoder->encode(Encoder::AUTH, "{$this->Config->password}\0", $Message->sequence + 1);
               $Operation->state = OperationStates::Password;

               return $Operation;
            }

            // ? Never trust a server-provided RSA key over plaintext — an
            //   active MITM could substitute its own key and decrypt the
            //   password. Only a locally pinned public key is accepted.
            $key = $this->Config->secure['key'];

            if ($key === '') {
               $Operation->quarantine = true;

               return $Operation->fail(
                  'MySQL caching_sha2_password full authentication over plaintext requires TLS or a pinned server public key (secure `key`).'
               );
            }

            try {
               $encrypted = $this->Authentication->encrypt($key, $this->nonce);
            }
            catch (Throwable $Throwable) {
               return $Operation->fail($Throwable->getMessage());
            }

            $Operation->write = $this->Encoder->encode(Encoder::AUTH, $encrypted, $Message->sequence + 1);
            $Operation->state = OperationStates::Password;

            return $Operation;
         }
      }

      return $Operation->fail('MySQL authentication received an unexpected packet.');
   }

   /**
    * Name the statement one SQL text takes for the types of its values.
    *
    * MySQL keeps a placeholder whose type the SQL leaves open — `SELECT ?`, a
    * `JSON_OBJECT()` argument — at the type an earlier execution gave it, and
    * converts a later value to that type: the same SQL with other types is
    * another server statement. A null gives a placeholder no type, so it fits
    * any of them. A text keeps `VARIANTS` of them at most.
    *
    * @param string $types What `Encoder::bind()` tells of the values.
    */
   private function sign (string $SQL, string $types): string
   {
      $variants = $this->types[$SQL] ?? [];

      // ?: The types of an earlier call, value by value
      $statement = array_search($types, $variants, true);

      if ($statement !== false) {
         return $statement;
      }

      // @@ The same types but for a null, on either side
      foreach ($variants as $statement => $known) {
         $merged = $this->Encoder->merge($known, $types);

         // ?:
         if ($merged !== null) {
            $this->types[$SQL][$statement] = $merged;

            return $statement;
         }

         // ?: Another number of values: the count the server declares, now or
         //    when it answers, refuses one of the two calls. Nothing is kept.
         if (strlen($known) !== strlen($types)) {
            return $statement;
         }
      }

      // @ Too many statements of this text — give up the oldest
      if (count($variants) >= self::VARIANTS) {
         $this->forget($SQL, (string) array_key_first($variants));
      }

      // @ Too many statements nobody prepared — an operation dropped before it
      //   is sent leaves its own behind
      if (count($this->pending) >= self::PENDING) {
         $oldest = (string) array_key_first($this->pending);
         $this->forget($this->pending[$oldest], $oldest);
      }

      $this->named++;
      $statement = "bootgly_{$this->named}";
      $this->types[$SQL][$statement] = $types;

      // :
      return $statement;
   }

   /**
    * Forget one statement of a SQL text: no later call finds it, and the
    * server closes it once no command that names it waits.
    */
   private function forget (string $SQL, string $statement): void
   {
      unset($this->pending[$statement], $this->types[$SQL][$statement]);

      if (($this->types[$SQL] ?? null) === []) {
         unset($this->types[$SQL]);
      }

      $entry = $this->statements[$statement] ?? null;
      $Head = $this->Pipeline[0] ?? null;

      // ? The head is between its prepare-OK and its EXECUTE: it still needs
      //   the statement, and discards it when it completes.
      if ($entry === null || ($this->phase === 'definitions' && $Head?->statement === $statement)) {
         return;
      }

      $this->closing[$entry['statement']] = true;
      unset($this->statements[$statement]);
   }

   /**
    * Discard the operation statement when no later command can find it.
    *
    * With `statements === 0` every command prepares its own server statement,
    * and one forgotten while its command waited is in the same place: queue a
    * COM_STMT_CLOSE for it as soon as the command completes so the server does
    * not accumulate prepared statements.
    */
   private function discard (Operation $Operation): void
   {
      // ?
      if (
         $Operation->prepared === false
         || ($this->SQLConfig->statements > 0 && isset($this->types[$Operation->SQL][$Operation->statement]))
      ) {
         return;
      }

      $this->forget($Operation->SQL, $Operation->statement);
   }

   /**
    * Finish the active command from a terminal OK/EOF packet.
    *
    * @param array<int|string,mixed> $fields
    */
   private function finish (Operation $Operation, array $fields): Operation
   {
      $status = $fields['status'] ?? 0;
      $status = is_int($status) ? $status : 0;

      // ? More result sets follow — keep the first, drain the rest
      if ($status & Capabilities::STATUS_MORE_RESULTS) {
         $this->expected = 0;
         $this->meta = [];
         $this->phase = '';
         $this->draining = true;

         return $Operation;
      }

      // ! Sync point — the server stopped answering this command.
      $this->synced = true;

      // ? The pool took this command away: the response is only being drained
      //   off the wire, so nothing is resolved and no query event is emitted.
      if ($this->abandoned) {
         $this->discard($Operation);

         return $Operation->fail('MySQL abandoned command response was drained.');
      }

      $affected = $fields['affected'] ?? 0;
      $affected = is_int($affected) ? $affected : 0;
      // ! A generated id past PHP_INT_MAX arrives as an exact decimal string.
      //   Affected rows stay int-only: no result set is that large, so a value
      //   the decoder could not fit an int is corruption, not a count.
      $inserted = $fields['inserted'] ?? 0;
      $inserted = is_int($inserted) || is_string($inserted) ? $inserted : 0;

      // ! Command tag — mirror the PostgreSQL CommandComplete format
      $keyword = preg_match('/^\s*(\w+)/', $Operation->SQL, $matches) === 1
         ? strtoupper($matches[1])
         : '';
      $tag = match (true) {
         $Operation->columns !== [] => 'SELECT ' . count($Operation->rows),
         $keyword === 'INSERT' => "INSERT 0 {$affected}",
         $keyword === 'UPDATE' || $keyword === 'DELETE' || $keyword === 'REPLACE' => "{$keyword} {$affected}",
         default => $keyword
      };

      $Operation->status = $tag;
      $Operation->affected = $affected;

      $this->discard($Operation);

      // :
      return $Operation->resolve(new Result(
         $tag,
         $Operation->rows,
         $Operation->columns,
         $affected,
         $inserted
      ));
   }

   /**
    * Fail the active operation from an ERR packet.
    */
   private function fail (Operation $Operation, string $payload): Operation
   {
      // ! Sync point — an ERR packet terminates the command.
      $this->synced = true;
      unset($this->Bound[$Operation]);

      $fields = $this->Decoder->read($payload, 'error');
      $code = $fields['code'] ?? 0;
      $code = is_int($code) ? $code : 0;
      $message = is_string($fields['message'] ?? null) ? $fields['message'] : '';

      // ? The server hangs up after it — on MariaDB, 4031 is a missing trigger, 4081 and 4082
      //   an unknown variable or field: its session goes on
      if (isset(self::ENDINGS[$code]) && ($code < 4000 || stripos($this->version, 'MariaDB') === false)) {
         return $this->end($Operation, "{$code}: {$message}", $code);
      }

      // ? Command errors leave the session usable — keep the connection Ready.
      if ($this->Authentication->authenticated) {
         $this->discard($Operation);
      }
      // ? A refused login counts against a replica, as a refused dial does
      else if (
         $Operation->state === OperationStates::Startup
         || $Operation->state === OperationStates::Authenticating
         || $Operation->state === OperationStates::Password
      ) {
         $Operation->quarantine = true;
      }

      // : The errno is the locale-independent identity — the message half of
      //   an ERR packet follows the server's language settings.
      return $Operation->fail("{$code}: {$message}", $code === 0 ? null : (string) $code);
   }

   /**
    * Cast one text-protocol value to its PHP type.
    */
   private function cast (mixed $value, int $type, int $flags): mixed
   {
      // ?
      if ($value === null || is_string($value) === false) {
         return $value;
      }

      switch ($type) {
         case Decoder::TYPE_TINY:
         case Decoder::TYPE_SHORT:
         case Decoder::TYPE_LONG:
         case Decoder::TYPE_INT24:
         case Decoder::TYPE_YEAR:
            // :
            return (int) $value;

         case Decoder::TYPE_LONGLONG:
            $integer = (int) $value;

            // ?: Unsigned values beyond PHP_INT_MAX stay strings
            return (string) $integer === $value ? $integer : $value;

         case Decoder::TYPE_FLOAT:
         case Decoder::TYPE_DOUBLE:
            // :
            return (float) $value;

         case Decoder::TYPE_DATE:
         case Decoder::TYPE_DATETIME:
         case Decoder::TYPE_TIMESTAMP:
            // :
            return $this->parse($value);

         default:
            // : DECIMAL/NEWDECIMAL, TIME (durations exceed 24h) and strings stay strings
            return $value;
      }
   }

   /**
    * Parse one temporal string into DateTimeImmutable.
    */
   private function parse (string $value): DateTimeImmutable|string
   {
      // ? Zero and partial-zero dates (year, month or day = 0) cannot be
      //   represented without rolling back in DateTimeImmutable.
      if (
         $value === ''
         || (
            strlen($value) >= 10
            && $value[4] === '-'
            && $value[7] === '-'
            && (
               ($value[0] === '0' && $value[1] === '0' && $value[2] === '0' && $value[3] === '0')
               || ($value[5] === '0' && $value[6] === '0')
               || ($value[8] === '0' && $value[9] === '0')
            )
         )
      ) {
         return $value;
      }

      try {
         return new DateTimeImmutable($value);
      }
      catch (Throwable) {
         return $value;
      }
   }
}
