<?php

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Connections\Acceptor;
use Bootgly\WPI\Events\Poll;
use Io\Poll\Context;


/**
 * `EVENT_CONNECT` is the listener's admission: a pending connection makes
 * the listening socket readable and the loop calls `Connections::connect()`,
 * once per readiness, which accepts it. `del()` stops it: a client arriving
 * afterwards is never accepted by the loop.
 */
return new Test(
   description: 'Poll: EVENT_CONNECT calls Connections::connect() for each pending client until del()',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $Server = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
      if ($Server === false) {
         throw new RuntimeException("Could not listen: {$message}");
      }
      stream_set_blocking($Server, false);
      $address = stream_socket_get_name($Server, false);

      $Connections = new class ($Server) implements Connections {
         public int $connects = 0;
         /** @var array<int,resource> */
         public array $Accepted = [];
         /** @var resource */
         private mixed $Server;
         /** @param resource $Server */
         public function __construct (mixed $Server)
         {
            $this->Server = $Server;
         }
         public function connect (): bool
         {
            $this->connects++;
            $Peer = @stream_socket_accept($this->Server, 0);
            if ($Peer === false) {
               return false;
            }
            $this->Accepted[] = $Peer;

            return true;
         }
      };

      $Clients = [];
      try {
         $Loop = new Poll($Connections);
         $added = $Loop->add($Server, Poll::EVENT_CONNECT, true);

         for ($i = 0; $i < 3; $i++) {
            $Clients[] = stream_socket_client("tcp://{$address}", $code, $message, 1);
         }
         $Loop->repeat(0.002, function () use ($Connections, $Loop): void {
            if (count($Connections->Accepted) === 3) {
               $Loop->loop = false;
            }
         });
         $Loop->defer(microtime(true) + 1, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $accepted = count($Connections->Accepted);

         yield assert(
            assertion: $added === true && $accepted === 3,
            description: "Each pending client is accepted through Connections::connect() — observed added "
               . var_export($added, true) . ", accepted {$accepted}, connect calls {$Connections->connects}"
         );

         // @ After del(): a new client stays pending
         $deleted = $Loop->del($Server, Poll::EVENT_CONNECT);
         $calls = $Connections->connects;
         $Clients[] = stream_socket_client("tcp://{$address}", $code, $message, 1);
         $Loop->loop = true;
         $Loop->defer(microtime(true) + 0.05, function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop();
         $pending = @stream_socket_accept($Server, 0);

         yield assert(
            assertion: $deleted === true && $Connections->connects === $calls && $pending !== false,
            description: 'After del() the loop accepts nothing more; the client waits in the backlog — observed: '
               . json_encode([$deleted, $Connections->connects - $calls, $pending !== false])
         );
         if (is_resource($pending)) {
            fclose($pending);
         }
         $Loop->destroy();

         // @ Acceptor contract: single-listener receive(), multi-listener pre-filtering,
         //   $batch handoff on call 0, and round-robin $listenerCursor rotation across ticks
         $L0 = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $L1 = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         $L2 = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         [$DropR, $DropW] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($L0 === false || $L1 === false || $L2 === false) {
            throw new RuntimeException('Could not bind multi-listener Poll test sockets.');
         }
         foreach ([$L0, $L1, $L2, $DropR, $DropW] as $S) {
            stream_set_blocking($S, false);
         }
         $ExtraClients = [];
         $ExtraAccepted = [];
         try {
            $addr0 = (string) stream_socket_get_name($L0, false);
            $addr1 = (string) stream_socket_get_name($L1, false);
            $addr2 = (string) stream_socket_get_name($L2, false);

            $AcceptorSpy = new class ($ExtraAccepted) implements Connections, Acceptor {
               public int $connectCalls = 0;
               /** @var list<array{id:int,share:int,remaining:int,batch:int}> */
               public array $calls = [];
               public null|Poll $Loop = null;
               public bool $stopAfterPass = false;
               /** @var array<int,resource> */
               private array $Accepted;

               /** @param array<int,resource> $Accepted */
               public function __construct (array &$Accepted)
               {
                  $this->Accepted = &$Accepted;
               }
               public function connect (): bool
               {
                  $this->connectCalls++;

                  return false;
               }
               public function receive (mixed $Socket, int $share = 1, int $remaining = 1, array $batch = []): bool
               {
                  $this->calls[] = [
                     'id' => (int) $Socket,
                     'share' => $share,
                     'remaining' => $remaining,
                     'batch' => count($batch),
                  ];
                  if (is_resource($Socket)) {
                     $Peer = @stream_socket_accept($Socket, 0);
                     if (is_resource($Peer)) {
                        $this->Accepted[] = $Peer;
                     }
                  }
                  if ($this->stopAfterPass && $remaining === 1 && $this->Loop !== null) {
                     $this->Loop->loop = false;
                  }

                  return true;
               }
            };

            $MultiLoop = new Poll($AcceptorSpy);
            $AcceptorSpy->Loop = $MultiLoop;

            // # 1) Single-listener Acceptor invokes receive($Socket, 1, 1, [])
            $MultiLoop->add($L1, Poll::EVENT_CONNECT, true);
            $ExtraClients[] = stream_socket_client("tcp://{$addr1}", $code, $message, 1);
            usleep(20_000);
            $AcceptorSpy->stopAfterPass = true;
            $MultiLoop->defer((int) hrtime(true) + 200_000_000, static function () use ($MultiLoop): void {
               $MultiLoop->loop = false;
            });
            $MultiLoop->loop();
            $singleOk = $AcceptorSpy->connectCalls === 0
               && count($AcceptorSpy->calls) === 1
               && $AcceptorSpy->calls[0] === [
                  'id' => (int) $L1,
                  'share' => 1,
                  'remaining' => 1,
                  'batch' => 0,
               ];

            // # 2) Multi-listener pre-filtering ($DropR unregisters $L0 before listener dispatch)
            //   + $batch handoff on call 0 + $listenerCursor rotation on pass 2
            $AcceptorSpy->calls = [];
            $MultiLoop->add($L0, Poll::EVENT_CONNECT, true);
            $MultiLoop->add($L2, Poll::EVENT_CONNECT, true);
            $DropPkg = new class ($MultiLoop, $L0) {
               private Poll $Loop;
               /** @var resource */
               private mixed $Target;
               /** @param resource $Target */
               public function __construct (Poll $Loop, mixed $Target)
               {
                  $this->Loop = $Loop;
                  $this->Target = $Target;
               }
               public function reading (mixed $Socket): void
               {
                  if (is_resource($Socket)) {
                     @fread($Socket, 16);
                  }
                  $this->Loop->del($this->Target, Poll::EVENT_CONNECT);
               }
            };
            $MultiLoop->add($DropR, Poll::EVENT_READ, $DropPkg);

            // Pass 1: all 3 listeners + DropR ready; DropR unregisters L0 -> ActiveListeners = [L1, L2]
            $ExtraClients[] = stream_socket_client("tcp://{$addr0}", $code, $message, 1);
            $ExtraClients[] = stream_socket_client("tcp://{$addr1}", $code, $message, 1);
            $ExtraClients[] = stream_socket_client("tcp://{$addr2}", $code, $message, 1);
            fwrite($DropW, 'x');
            usleep(25_000);
            $MultiLoop->loop = true;
            $MultiLoop->defer((int) hrtime(true) + 200_000_000, static function () use ($MultiLoop): void {
               $MultiLoop->loop = false;
            });
            $MultiLoop->loop();
            $pass1 = $AcceptorSpy->calls;

            // Pass 2: L1 and L2 ready again -> cursor rotates order
            $AcceptorSpy->calls = [];
            $ExtraClients[] = stream_socket_client("tcp://{$addr1}", $code, $message, 1);
            $ExtraClients[] = stream_socket_client("tcp://{$addr2}", $code, $message, 1);
            usleep(25_000);
            $MultiLoop->loop = true;
            $MultiLoop->defer((int) hrtime(true) + 200_000_000, static function () use ($MultiLoop): void {
               $MultiLoop->loop = false;
            });
            $MultiLoop->loop();
            $pass2 = $AcceptorSpy->calls;

            $MultiLoop->destroy();

            $id0 = (int) $L0;
            $pass1Ok = count($pass1) === 2
               && $pass1[0]['id'] !== $id0 && $pass1[1]['id'] !== $id0
               && $pass1[0]['id'] !== $pass1[1]['id']
               && $pass1[0]['share'] === 2 && $pass1[0]['remaining'] === 2 && $pass1[0]['batch'] === 2
               && $pass1[1]['share'] === 2 && $pass1[1]['remaining'] === 1 && $pass1[1]['batch'] === 0;
            $pass2Ok = count($pass2) === 2
               && $pass2[0]['id'] === $pass1[1]['id']
               && $pass2[1]['id'] === $pass1[0]['id']
               && $pass2[0]['share'] === 2 && $pass2[0]['remaining'] === 2 && $pass2[0]['batch'] === 2
               && $pass2[1]['share'] === 2 && $pass2[1]['remaining'] === 1 && $pass2[1]['batch'] === 0;

            yield assert(
               assertion: $singleOk && $pass1Ok && $pass2Ok && $AcceptorSpy->connectCalls === 0,
               description: 'Acceptor::receive() single-listener, ActiveListeners pre-filtering, $batch handoff, and round-robin cursor rotation hold on Poll — observed: '
                  . json_encode([$singleOk, $pass1, $pass2])
            );
         }
         finally {
            foreach ([...$ExtraClients, ...$ExtraAccepted, $L0, $L1, $L2, $DropR, $DropW] as $S) {
               if (is_resource($S)) {
                  @fclose($S);
               }
            }
         }
      }
      finally {
         foreach ([...$Clients, ...$Connections->Accepted] as $Stream) {
            if (is_resource($Stream)) {
               fclose($Stream);
            }
         }
         fclose($Server);
      }
   }
);
