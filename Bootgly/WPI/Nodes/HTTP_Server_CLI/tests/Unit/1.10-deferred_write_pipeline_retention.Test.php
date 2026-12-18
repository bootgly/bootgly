<?php


use Bootgly\ACI\Events\Timers;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder as ServerDecoder;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Endpoints\Servers\Encoder as ServerEncoder;
use Bootgly\WPI\Endpoints\Servers\Packages as ServerPackages;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;

/**
 * Regression — a deferred (backpressured) write must not drop the pipeline
 * tail. The peer may have sent every pipelined request in one read: no future
 * read event would ever revisit the unserved requests, so stopping after the
 * stashed response silently drops them. Follow-up responses must append to
 * `pendingBuffer` in order and drain on the next write event.
 *
 * A fresh writer gathers the responses of a pipelined read and writes them
 * at its end, so the stall hits that one write (A); a writer that still owes
 * an earlier response gathers nothing, and the pipeline goes on behind the
 * deferred write (B).
 */

if (! class_exists('U110Stream', false)) {
   class U110Stream
   {
      public static string $input = '';
      public static int $offset = 0;
      public static int $zeros = 0;
      public static string $written = '';

      public mixed $context;

      public static function reset (string $input, int $zeros): void
      {
         self::$input = $input;
         self::$offset = 0;
         self::$zeros = $zeros;
         self::$written = '';
      }

      public function stream_open (string $path, string $mode, int $options, null|string &$opened_path): bool
      {
         return true;
      }

      public function stream_read (int $count): string
      {
         $chunk = substr(self::$input, self::$offset, $count);
         self::$offset += strlen($chunk);

         return $chunk;
      }

      public function stream_write (string $data): int
      {
         if (self::$zeros > 0) {
            self::$zeros--;
            return 0;
         }

         $length = strlen($data);
         self::$written .= substr($data, 0, $length);

         return $length;
      }

      public function stream_eof (): bool
      {
         return self::$offset >= strlen(self::$input);
      }

      /** @return array<string,mixed> */
      public function stream_stat (): array
      {
         return [];
      }
   }
}

if (! class_exists('U110Connection', false)) {
   class U110Connection extends Connection
   {
      public bool $closed = false;

      /** @param resource $Socket */
      public function __construct (mixed &$Socket)
      {
         $this->Socket = $Socket;
         $this->timers = [];
         $this->expiration = 15;
         $this->ip = '127.0.0.1';
         $this->port = 12345;
         $this->encrypted = false;
         $this->handshaking = false;
         $this->handshakeTimer = 0;
         $this->status = Connections::STATUS_ESTABLISHED;
         $this->started = time();
         $this->used = time();
         $this->writes = 0;
      }

      public function close (): true
      {
         $this->closed = true;
         $this->status = Connections::STATUS_CLOSED;

         if (is_resource($this->Socket)) {
            @fclose($this->Socket);
         }

         return true;
      }
   }
}

if (! class_exists('U110Decoder', false)) {
   class U110Decoder implements ServerDecoder
   {
      /** @var array<int,string> */
      public array $decoded = [];

      public function decode (ServerPackages $Package, string $buffer, int $size): States
      {
         $this->decoded[] = $buffer;
         $Package->consumed = 4;

         return States::Complete;
      }
   }
}

if (! class_exists('U110Encoder', false)) {
   class U110Encoder implements ServerEncoder
   {
      public static int $responses = 0;

      public static function encode (ServerPackages $Package, null|int &$length): string
      {
         $body = 'R' . ++self::$responses;
         $length = strlen($body);

         return $body;
      }
   }
}


return new Test(
   description: 'It should keep pipelining behind a deferred write and drain the queued responses in order',
   test: new Assertions(Case: function (): Generator {
      $scheme = 'bootgly-u110-deferred';
      if (! in_array($scheme, stream_get_wrappers(), true)) {
         stream_wrapper_register($scheme, U110Stream::class);
      }

      $OldDecoder = TCPServer::$Decoder;
      $OldEncoder = TCPServer::$Encoder;
      $OldEvent = isset(TCPServer::$Event) ? TCPServer::$Event : null;

      TCPServer::$Encoder = new U110Encoder;
      // ! This pipeline test needs deterministic zero writes from a
      //   non-selectable user-space stream. Preserve writable registration
      //   with a focused double; Select admission is covered separately.
      if ($OldEvent !== null) {
         TCPServer::$Event = new class extends Select {
            public function __construct ()
            {
               // ! Only the timer engine of Select::__construct(): defer() and
               //   cancel() stay the real ones
               new ReflectionProperty(Select::class, 'Timers')->setValue($this, new Timers);
            }

            public function add ($Socket, int $flag, mixed $payload): bool
            {
               return true;
            }
         };
      }

      /**
       * Read `REQ1REQ2` in one read behind `$zeros` refused writes — after
       * writing `$owed` first, when given — then resume once.
       *
       * @return array{decoded: array<int,string>, pending: string, stalled: string, written: string, left: string, closed: bool}
       */
      $drive = static function (int $zeros, string $owed) use ($scheme): array {
         U110Stream::reset('REQ1REQ2', $zeros);
         U110Encoder::$responses = 0;
         $Socket = fopen("{$scheme}://probe", 'w+');
         if (! is_resource($Socket)) {
            throw new RuntimeException('U110 probe stream failed to open.');
         }

         $Decoder = new U110Decoder;
         TCPServer::$Decoder = $Decoder;
         $Connection = new U110Connection($Socket);
         $Package = new class($Connection) extends TCPPackages {};

         try {
            // ? A response an earlier read left stalled: the writer owes it
            if ($owed !== '') {
               $Package->writing($Socket, strlen($owed), $owed);
            }

            $Package->reading($Socket);

            $decoded = $Decoder->decoded;
            $pending = $Package->pendingBuffer;
            $stalled = U110Stream::$written;

            // @ Event loop signals writable: resume drains the queue in order.
            $Package->writing($Socket);
         }
         finally {
            if (is_resource($Socket)) {
               @fclose($Socket);
            }
         }

         // :
         return [
            'decoded' => $decoded,
            'pending' => $pending,
            'stalled' => $stalled,
            'written' => U110Stream::$written,
            'left' => $Package->pendingBuffer,
            'closed' => $Connection->closed,
         ];
      };

      try {
         // # A — a fresh writer: the read's responses are gathered and leave in
         //   one write at its end. Two zero writes stall that write (fast lane
         //   + state machine) — both responses are queued when reading()
         //   returns.
         $A = $drive(2, '');
         // # B — the writer still owes a response an earlier read left stalled
         //   (`R0`): nothing is gathered, each response appends to
         //   `pendingBuffer` behind the deferred write — and the pipeline goes
         //   on. Four zero writes: `R0` stalls (fast lane + state machine),
         //   then each response's resume-append attempt stalls once more.
         $B = $drive(4, 'R0');
      }
      finally {
         TCPServer::$Decoder = $OldDecoder;
         TCPServer::$Encoder = $OldEncoder;
         if ($OldEvent !== null) {
            TCPServer::$Event = $OldEvent;
         }
      }

      yield new Assertion(
         description: 'A: both pipelined requests are decoded despite the stalled write',
      )
         ->expect($A['decoded'])
         ->to->be(['REQ1REQ2', 'REQ2'])
         ->assert();

      yield new Assertion(
         description: 'A: both responses are queued in order while the socket stalls',
      )
         ->expect([$A['pending'], $A['stalled']])
         ->to->be(['R1R2', ''])
         ->assert();

      yield new Assertion(
         description: 'A: the write-ready resume drains the queued responses in order',
      )
         ->expect([$A['written'], $A['left'], $A['closed']])
         ->to->be(['R1R2', '', false])
         ->assert();

      yield new Assertion(
         description: 'B: both pipelined requests are decoded behind the deferred write',
      )
         ->expect($B['decoded'])
         ->to->be(['REQ1REQ2', 'REQ2'])
         ->assert();

      yield new Assertion(
         description: 'B: both responses are queued in order behind the owed one while the socket stalls',
      )
         ->expect([$B['pending'], $B['stalled']])
         ->to->be(['R0R1R2', ''])
         ->assert();

      yield new Assertion(
         description: 'B: the write-ready resume drains the owed and the queued responses in order',
      )
         ->expect([$B['written'], $B['left'], $B['closed']])
         ->to->be(['R0R1R2', '', false])
         ->assert();
   })
);
