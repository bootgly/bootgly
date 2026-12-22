<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\DNS_Client_CLI\tests\fixtures;


use const AF_INET;
use const JSON_THROW_ON_ERROR;
use const SIG_DFL;
use const SIG_IGN;
use const SIGINT;
use const SIGKILL;
use const SIGPIPE;
use const SIGTERM;
use const SOCK_DGRAM;
use const SOL_UDP;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const WNOHANG;
use function array_shift;
use function array_slice;
use function ceil;
use function count;
use function fclose;
use function fread;
use function fwrite;
use function getmypid;
use function is_array;
use function is_resource;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function microtime;
use function min;
use function pack;
use function pcntl_fork;
use function pcntl_signal;
use function pcntl_waitpid;
use function posix_getppid;
use function posix_kill;
use function rtrim;
use function socket_bind;
use function socket_create;
use function socket_export_stream;
use function socket_last_error;
use function socket_strerror;
use function str_repeat;
use function str_split;
use function str_starts_with;
use function stream_select;
use function stream_set_blocking;
use function stream_set_chunk_size;
use function stream_set_timeout;
use function stream_socket_accept;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_recvfrom;
use function stream_socket_sendto;
use function stream_socket_server;
use function strlen;
use function strrpos;
use function strtolower;
use function substr;
use function unpack;
use function usleep;
use RuntimeException;
use Throwable;

use Bootgly\ABI\Data\DNS;
use Bootgly\ABI\Data\DNS\Message;
use Bootgly\ABI\Data\DNS\Message\Question;
use Bootgly\ABI\Data\DNS\Message\Record;


/**
 * An in-test fake recursive nameserver on 127.0.0.1: UDP and TCP on one ephemeral port.
 *
 * The sockets are bound here, then a forked child serves them until `stop()` — or until the
 * process that started it is gone. The script and the query log live in the child's memory: an
 * answer never waits for a disk. `script()`, `reset()` and `log()` are datagrams on the socket
 * the queries arrive on, so a case can re-script the fake while it runs, from any process, and
 * the log holds every UDP query sent before it is read.
 *
 * A question (`name` + `type`, the name compared lowercase, without its trailing dot) is
 * answered by the first rule scripted for it, else by the rules scripted for `*` (any
 * question), else NXDOMAIN. A rule is an array of:
 * - `rcode` (int, default 0) · `answers` / `authorities` (lists of `[name, type, TTL, data]`)
 * - `delay` (seconds the answer is held back, without blocking other queries)
 * - `drop` (true: never answer) · `truncated` (true: answer with TC and the question only)
 * - `times` (the rule answers that many queries, then is removed; default: forever)
 * - `tcp` (a rule that replaces this one for the same question asked over TCP)
 * - `decoys` (datagrams sent before the answer: each `['spoof' => 'id'|'name'|'type'|'class'|'opcode'|'response'|'size'|'source', 'answers' => [...]]`,
 *   a wrong id / question name / question type / question class (CH), a non-QUERY opcode
 *   (STATUS), a query bit, a datagram larger than the advertised size, or the right answer sent
 *   from another port)
 * - `trickle` (over TCP: `[segments, gap]` — the framed answer written in that many pieces,
 *   `gap` seconds apart)
 */
final class Nameserver
{
   // * Config
   public private(set) string $host;
   public private(set) int $port;

   // * Metadata
   private int $PID = 0;
   /** The process that started the server — the only one that stops it. */
   private int $owner;
   // # Server (the forked child's copy: the starting process never fills them)
   /** @var array<string,list<array<string,mixed>>> The rules of each question, by `key()`. */
   private array $rules = [];
   /** @var list<array{transport:string,id:int,name:string,type:int,port:int,size:null|int,at:float}> */
   private array $queries = [];

   /** What a command starts with: as a DNS header, an opcode no query here carries. */
   private const string COMMAND = 'command ';
   /** The queries one answer of the log carries: a datagram holds that many, however long their names. */
   private const int PAGE = 32;


   private function __construct (string $host)
   {
      // * Config
      $this->host = $host;
      $this->port = 0;
      // * Metadata
      $this->owner = (int) getmypid();
   }

   /**
    * Bind a UDP socket on a free port of `$host` that nothing else can share.
    *
    * PHP's stream layer sets SO_REUSEADDR on a UDP server, and Linux then lets two of them hold
    * one port — port 0 included, which may hand out a port already held. The last one bound takes
    * every datagram and the other hears nothing. ext-sockets leaves the option off.
    *
    * @return resource
    */
   public static function bind (string $host = '127.0.0.1')
   {
      $Socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
      $UDP = $Socket !== false && @socket_bind($Socket, $host) ? socket_export_stream($Socket) : false;
      if ($UDP === false) {
         $error = socket_strerror(socket_last_error());

         throw new RuntimeException("Nameserver fixture: cannot bind UDP on {$host} ({$error})");
      }

      // :
      return $UDP;
   }

   /**
    * Bind UDP + TCP on one ephemeral port of `$host`, fork the server and return once it listens.
    */
   public static function start (string $host = '127.0.0.1'): self
   {
      $Nameserver = new self($host);

      // ! UDP first (port 0), then TCP on the same port — a few tries if that port is taken
      $UDP = false;
      $TCP = false;
      // @@
      for ($attempt = 0; $attempt < 8 && $TCP === false; $attempt++) {
         if (is_resource($UDP)) {
            fclose($UDP);
         }
         $UDP = self::bind($host);
         $name = (string) stream_socket_get_name($UDP, false);
         $port = (int) substr($name, (int) strrpos($name, ':') + 1);
         $TCP = @stream_socket_server(
            "tcp://{$host}:{$port}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
         );
         $Nameserver->port = $port;
      }
      if ($UDP === false || $TCP === false) {
         throw new RuntimeException("Nameserver fixture: cannot bind TCP beside UDP on {$host}");
      }
      // ! The port a `source` decoy leaves from
      $Other = self::bind($host);

      $PID = pcntl_fork();
      // ? A failed fork must never hand back -1: stop() would signal every process we own
      if ($PID < 0) {
         fclose($UDP);
         fclose($TCP);
         fclose($Other);

         throw new RuntimeException('Nameserver fixture: fork failed');
      }

      // @ Child: serve, then die without running the parent's shutdown functions or destructors
      if ($PID === 0) {
         pcntl_signal(SIGTERM, SIG_DFL);
         pcntl_signal(SIGINT, SIG_DFL);
         pcntl_signal(SIGPIPE, SIG_IGN);
         try {
            $Nameserver->serving($UDP, $TCP, $Other);
         }
         catch (Throwable) {
            // ! A crashed server just goes away: the case sees timeouts, and its next command throws
         }
         posix_kill((int) getmypid(), SIGKILL);
         exit(0);
      }

      fclose($UDP);
      fclose($TCP);
      fclose($Other);
      $Nameserver->PID = $PID;

      // :
      return $Nameserver;
   }

   /**
    * Kill and reap the server. Idempotent; a forked case never stops its parent's server.
    */
   public function stop (): void
   {
      // ?
      if ($this->PID <= 0 || getmypid() !== $this->owner) {
         return;
      }

      posix_kill($this->PID, SIGTERM);
      $deadline = microtime(true) + 2.0;
      // @@ Reap; SIGKILL after 2 s
      while (pcntl_waitpid($this->PID, $status, WNOHANG) === 0) {
         if (microtime(true) > $deadline) {
            posix_kill($this->PID, SIGKILL);
            pcntl_waitpid($this->PID, $status);

            break;
         }
         usleep(10_000);
      }
      $this->PID = 0;
   }

   public function __destruct ()
   {
      $this->stop();
   }

   /**
    * Queue one rule for a question (`$name` `*` = any question).
    *
    * @param array<string,mixed> $rule See the class description.
    */
   public function script (string $name, int $type, array $rule): void
   {
      $this->command('script', self::key($name, $type), $rule);
   }

   /**
    * Drop every scripted rule and the query log.
    */
   public function reset (): void
   {
      $this->command('reset');
   }

   /**
    * Every query received so far, in arrival order — the UDP ones sent before this call included,
    * however late the server gets to them.
    *
    * @return list<array{transport:string,id:int,name:string,type:int,port:int,size:null|int,at:float}>
    */
   public function log (): array
   {
      $queries = [];
      // @@ Page by page: a short one is the last
      do {
         $page = $this->command('log', count($queries));
         $queries = [...$queries, ...$page];
      } while (count($page) === self::PAGE);

      // :
      return $queries;
   }

   private static function key (string $name, int $type): string
   {
      $name = rtrim(strtolower($name), '.');

      return "{$name}|{$type}";
   }

   /**
    * Have the server run an action, and return its answer. The command queues behind the queries
    * already sent; a server that is gone, or hears nothing, fails here instead of as timeouts.
    */
   private function command (string $action, mixed ...$arguments): mixed
   {
      $Socket = @stream_socket_client("udp://{$this->host}:{$this->port}", $errno, $error, 10.0);
      if ($Socket === false) {
         throw new RuntimeException("Nameserver fixture: cannot send {$action}() ({$error})");
      }

      $command = json_encode([$action, $arguments], JSON_THROW_ON_ERROR);
      // ! One read takes one datagram: room for the largest
      stream_set_chunk_size($Socket, 65535);
      stream_set_timeout($Socket, 10);
      $answer = @fwrite($Socket, self::COMMAND . $command) === false ? false : @fread($Socket, 65535);
      fclose($Socket);
      if (is_string($answer) === false || $answer === '') {
         throw new RuntimeException("Nameserver fixture: the server on port {$this->port} did not answer {$action}()");
      }

      // :
      return json_decode($answer, associative: true, flags: JSON_THROW_ON_ERROR);
   }

   /**
    * Take the rule that answers this question now (and spend one of its `times`).
    *
    * @return null|array<string,mixed>
    */
   private function take (string $name, int $type, bool $TCP): null|array
   {
      $Taken = null;
      // @@ The question's own rules, then the catch-all
      foreach ([self::key($name, $type), self::key('*', 0)] as $key) {
         if (isset($this->rules[$key]) === false || $this->rules[$key] === []) {
            continue;
         }
         $Taken = $this->rules[$key][0];
         if (isset($Taken['times'])) {
            $this->rules[$key][0]['times'] = (int) $Taken['times'] - 1;
            if ($this->rules[$key][0]['times'] <= 0) {
               array_shift($this->rules[$key]);
            }
         }

         break;
      }

      if ($TCP && is_array($Taken) && isset($Taken['tcp']) && is_array($Taken['tcp'])) {
         return $Taken['tcp'];
      }

      // :
      return $Taken;
   }

   /**
    * @param list<array{0:string,1:int,2:int,3:mixed}> $rows
    *
    * @return list<Record>
    */
   private static function build (array $rows): array
   {
      $Records = [];
      // @@
      foreach ($rows as [$name, $type, $TTL, $data]) {
         $Records[] = new Record($name, $type, $TTL, $data);
      }

      return $Records;
   }

   /**
    * Build the answer datagrams for one query: decoys first, the answer last (`null` = drop).
    *
    * @return array{0:list<array{0:string,1:bool}>,1:float,2?:float} Datagrams ([bytes, from another
    *    port — or, trickled over TCP, already framed]), the delay, and the gap between trickled pieces.
    */
   private function answer (Message $Query, bool $TCP): array
   {
      $Question = $Query->Questions[0];
      $rule = $this->take($Question->name, $Question->type, $TCP) ?? ['rcode' => DNS::RCODE_NXDOMAIN];
      $size = $Query->size;
      $Datagrams = [];

      // @@ Decoys
      foreach ((array) ($rule['decoys'] ?? []) as $decoy) {
         $spoof = (string) ($decoy['spoof'] ?? 'id');
         $Answers = self::build((array) ($decoy['answers'] ?? []));
         $Fake = new Question(
            $spoof === 'name' ? "decoy.{$Question->name}" : $Question->name,
            $spoof === 'type' ? ($Question->type === DNS::TYPE_A ? DNS::TYPE_AAAA : DNS::TYPE_A) : $Question->type,
            $spoof === 'class' ? 3 : $Question->class
         );
         $Message = new Message(
            id: $spoof === 'id' ? ($Query->id + 1) & 0xFFFF : $Query->id,
            response: $spoof !== 'response',
            opcode: $spoof === 'opcode' ? 2 : 0,
            recursion: true,
            recursive: true,
            size: $size,
            Questions: [$Fake],
            Answers: $Answers
         );
         $bytes = DNS::encode($Message);
         if ($bytes instanceof DNS\Faults) {
            continue;
         }
         if ($spoof === 'size') {
            // ! A valid answer padded past the advertised size (trailing bytes after the message)
            $bytes .= str_repeat("\0", max(0, ($size ?? DNS::SIZE) + 1 - strlen($bytes)));
         }
         $Datagrams[] = [$bytes, $spoof === 'source'];
      }

      // ? Never answered
      if (($rule['drop'] ?? false) === true) {
         return [$Datagrams, (float) ($rule['delay'] ?? 0.0)];
      }

      $truncated = ($rule['truncated'] ?? false) === true;
      $Message = new Message(
         id: $Query->id,
         response: true,
         truncated: $truncated,
         recursion: $Query->recursion,
         recursive: true,
         rcode: (int) ($rule['rcode'] ?? DNS::RCODE_NOERROR),
         size: $truncated ? null : $size,
         Questions: [$Question],
         Answers: $truncated ? [] : self::build((array) ($rule['answers'] ?? [])),
         Authorities: $truncated ? [] : self::build((array) ($rule['authorities'] ?? []))
      );
      $bytes = DNS::encode($Message);
      if (is_string($bytes)) {
         $Datagrams[] = [$bytes, false];
      }

      // ? Over TCP, trickled: the framed answer split in pieces, each its own (already framed) item
      $trickle = $rule['trickle'] ?? null;
      if ($TCP && is_array($trickle) && $Datagrams !== []) {
         [$bytes] = $Datagrams[count($Datagrams) - 1];
         $frame = pack('n', strlen($bytes)) . $bytes;
         $segments = max(1, (int) ($trickle[0] ?? 1));
         $size = max(1, (int) ceil(strlen($frame) / $segments));
         $Datagrams = [];
         foreach (str_split($frame, $size) as $piece) {
            $Datagrams[] = [$piece, true];
         }

         return [$Datagrams, (float) ($rule['delay'] ?? 0.0), (float) ($trickle[1] ?? 0.0)];
      }

      // :
      return [$Datagrams, (float) ($rule['delay'] ?? 0.0)];
   }

   private function record (string $transport, Message $Query, int $port): void
   {
      $Question = $Query->Questions[0] ?? null;
      $this->queries[] = [
         'transport' => $transport,
         'id' => $Query->id,
         'name' => $Question?->name ?? '',
         'type' => $Question?->type ?? 0,
         'port' => $port,
         'size' => $Query->size,
         'at' => microtime(true),
      ];
   }

   /**
    * Run a command (`command()`) and return its answer.
    */
   private function execute (string $command): string
   {
      [$action, $arguments] = json_decode($command, associative: true, flags: JSON_THROW_ON_ERROR);
      $answer = null;
      switch ($action) {
         case 'script':
            [$key, $rule] = $arguments;
            $this->rules[$key][] = $rule;
            break;
         case 'reset':
            $this->rules = [];
            $this->queries = [];
            break;
         case 'log':
            $answer = array_slice($this->queries, $arguments[0], self::PAGE);
      }

      // :
      return json_encode($answer, JSON_THROW_ON_ERROR);
   }

   // # Server (the forked child)
   /**
    * @param resource $UDP
    * @param resource $TCP
    * @param resource $Other The UDP socket `source` decoys leave from.
    */
   private function serving ($UDP, $TCP, $Other): void
   {
      $parent = posix_getppid();
      stream_set_blocking($TCP, false);
      /** @var array<int,resource> $Peers TCP peers */
      $Peers = [];
      /** @var array<int,string> $buffers */
      $buffers = [];
      /** @var list<array{0:float,1:string,2:null|resource,3:string,4:bool}> $Held [due, bytes, TCP peer, UDP address, from another port] */
      $Held = [];

      // @@ Serve until the parent is gone
      while (posix_getppid() === $parent) {
         $now = microtime(true);
         // @ Release what is due
         $Pending = [];
         foreach ($Held as $Item) {
            [$due, $bytes, $Peer, $address, $other] = $Item;
            if ($due > $now) {
               $Pending[] = $Item;
               continue;
            }
            if ($Peer !== null) {
               if (is_resource($Peer)) {
                  // ! A trickled piece is already framed
                  @fwrite($Peer, $other ? $bytes : pack('n', strlen($bytes)) . $bytes);
               }
               continue;
            }
            @stream_socket_sendto($other ? $Other : $UDP, $bytes, 0, $address);
         }
         $Held = $Pending;

         $timeout = 0.2;
         foreach ($Held as [$due]) {
            $timeout = min($timeout, max(0.0, $due - $now));
         }

         $read = [$UDP, $TCP, ...$Peers];
         $write = null;
         $except = null;
         $selected = @stream_select($read, $write, $except, 0, (int) ($timeout * 1_000_000));
         if ($selected === false || $selected === 0) {
            continue;
         }

         // @@ Readable sockets
         foreach ($read as $Socket) {
            if ($Socket === $UDP) {
               $bytes = stream_socket_recvfrom($UDP, 65535, 0, $address);
               // ? A command, in its turn among the queries
               if (is_string($bytes) && str_starts_with($bytes, self::COMMAND)) {
                  $answer = $this->execute(substr($bytes, strlen(self::COMMAND)));
                  @stream_socket_sendto($UDP, $answer, 0, $address);

                  continue;
               }
               $Query = is_string($bytes) ? DNS::decode($bytes) : null;
               if ($Query instanceof Message === false || $Query->Questions === []) {
                  continue;
               }
               $port = (int) substr($address, (int) strrpos($address, ':') + 1);
               $this->record('udp', $Query, $port);
               [$Datagrams, $delay] = $this->answer($Query, false);
               foreach ($Datagrams as $index => [$datagram, $other]) {
                  // ! Decoys go first: the answer comes after them, held by the same delay
                  $Held[] = [microtime(true) + $delay + $index * 0.001, $datagram, null, $address, $other];
               }

               continue;
            }

            if ($Socket === $TCP) {
               $Peer = @stream_socket_accept($TCP, 0);
               if ($Peer !== false) {
                  stream_set_blocking($Peer, false);
                  $Peers[(int) $Peer] = $Peer;
                  $buffers[(int) $Peer] = '';
               }

               continue;
            }

            $id = (int) $Socket;
            $chunk = @fread($Socket, 65535);
            if ($chunk === false || $chunk === '') {
               fclose($Socket);
               unset($Peers[$id], $buffers[$id]);

               continue;
            }
            $buffers[$id] .= $chunk;
            // @@ Every complete length-prefixed message
            while (strlen($buffers[$id]) >= 2) {
               $length = (int) unpack('n', substr($buffers[$id], 0, 2))[1];
               if (strlen($buffers[$id]) < 2 + $length) {
                  break;
               }
               $bytes = substr($buffers[$id], 2, $length);
               $buffers[$id] = substr($buffers[$id], 2 + $length);
               $Query = DNS::decode($bytes);
               if ($Query instanceof Message === false || $Query->Questions === []) {
                  continue;
               }
               $name = (string) stream_socket_get_name($Socket, true);
               $this->record('tcp', $Query, (int) substr($name, (int) strrpos($name, ':') + 1));
               $Answer = $this->answer($Query, true);
               [$Datagrams, $delay] = $Answer;
               $gap = $Answer[2] ?? null;
               foreach ($Datagrams as $index => [$datagram, $framed]) {
                  $Held[] = [microtime(true) + $delay + $index * ($gap ?? 0.001), $datagram, $Socket, '', $gap !== null && $framed];
               }
            }
         }

         if (count($Peers) > 256) {
            break;
         }
      }
   }
}
