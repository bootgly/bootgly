<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ABI\Events\Selector;
use Bootgly\ABI\Resources\Storage\Drivers\S3;
use Bootgly\ACI\Events\Readiness;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ADI\Database\Config as DBConfig;
use Bootgly\ADI\Database\Connection as DBConnection;
use Bootgly\ADI\Database\Operation as DBOperation;
use Bootgly\ADI\Database\Operation\OperationStates;
use Bootgly\ADI\Database\Pool as DBPool;
use Bootgly\WPI\Events\Poll;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Configs as TCPConfigs;
use Bootgly\WPI\Interfaces\TCP_Client_CLI\Pool as TCPPool;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections as ServerConnections;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection as ServerConnection;
use Bootgly\WPI\Interfaces\UDP_Client_CLI;
use Bootgly\WPI\Interfaces\UDP_Client_CLI\Configs as UDPConfigs;
use Bootgly\WPI\Interfaces\UDP_Client_CLI\Outcomes;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Io\Poll\Context;


/**
 * With `Poll::capacity` uncapped at `FD_SETSIZE`, a worker may hold more than
 * 1 024 open descriptors while its embedded dependency clients (`UDP_Client_CLI`,
 * `TCP_Client_CLI`, `Database\Connection`, `Database\Pool`, `S3`,
 * `HTTP_Server_CLI::shed()`) still probe readiness past descriptor 1 023.
 */
return new Test(
   description: 'Poll: embedded UDP/TCP/DB/S3/shed readiness probes succeed above FD_SETSIZE (1024+ descriptors)',
   skip: class_exists(Context::class) === false && getenv('BOOTGLY_REQUIRE_IO_POLL') !== '1',
   test: function () {
      $limits = posix_getrlimit();
      $rawSoft = $limits['soft openfiles'] ?? null;
      $rawHard = $limits['hard openfiles'] ?? null;
      $soft = $rawSoft === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawSoft;
      $hard = $rawHard === 'unlimited' ? POSIX_RLIMIT_INFINITY : $rawHard;
      $needed = 2600;
      $raised = false;
      $fillers = [];

      try {
         if (is_int($rawSoft) && $rawSoft < $needed && is_int($hard) && ($rawHard === 'unlimited' || $hard >= $needed)) {
            $raised = posix_setrlimit(POSIX_RLIMIT_NOFILE, $needed, $hard);
         }
         $effective = posix_getrlimit()['soft openfiles'] ?? null;
         if (is_int($effective) && $effective < $needed) {
            yield new Assertion(
               description: "Host RLIMIT_NOFILE ({$effective}) below {$needed}"
            )->skip();

            return;
         }

         // @ Push new sockets past OS descriptor 1 024
         for ($i = 0; $i < 1100; $i++) {
            $fh = @fopen('/dev/null', 'r');
            if ($fh === false) {
               break;
            }
            $fillers[] = $fh;
         }

         // @ Negative control: raw stream_select() MUST fail with FD_SETSIZE on newly opened sockets
         $ProbePair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         $fdSetsizeWarned = false;
         set_error_handler(static function (int $lvl, string $msg) use (&$fdSetsizeWarned): bool {
            if (str_contains($msg, 'FD_SETSIZE')) {
               $fdSetsizeWarned = true;
            }

            return true;
         });
         try {
            $pr = [$ProbePair[0]];
            $pw = null;
            $pe = null;
            $rawSelect = @stream_select($pr, $pw, $pe, 0, 0);
         }
         finally {
            restore_error_handler();
            fclose($ProbePair[0]);
            fclose($ProbePair[1]);
         }

         yield assert(
            assertion: count($fillers) === 1100 && $rawSelect === false && $fdSetsizeWarned === true,
            description: 'Negative control: 1100 fillers pushed new sockets past FD_SETSIZE — fillers=' . count($fillers) . ', rawSelect=' . var_export($rawSelect, true)
         );

         // @ 1) Embedded UDP client wait on Poll past FD_SETSIZE
         $Peer = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
         [$host, $port] = explode(':', (string) stream_socket_get_name($Peer, false));

         $TCP = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
         $Connections = $TCP->Connections;
         $Loop = new Poll($Connections);
         $TCP->react($Loop);

         $UDP = new UDP_Client_CLI(UDP_Client_CLI::MODE_EMBEDDED);
         $UDP->react($Loop);
         $UDP->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));
         $UDP->configure(new UDPConfigs(host: $host, port: (int) $port));
         $Socket = $UDP->connect();
         $Flow = $UDP->Connections->Flows[(int) $Socket];
         $Flow->output = 'ping';
         $Flow->writing($Socket);
         stream_socket_recvfrom($Peer, 100, 0, $address);

         $Outcome = null;
         $Fiber = new Fiber(static function () use ($Flow, &$Outcome): void {
            $Outcome = $Flow->receive(2.0);
         });
         $Loop->schedule($Fiber, $Fiber->start());
         $Loop->defer(microtime(true) + 0.05, static function () use ($Peer, $address): void {
            stream_socket_sendto($Peer, 'pong', 0, $address);
         });
         $Loop->defer(microtime(true) + 2.5, static fn () => $Loop->destroy());
         $Loop->repeat(0.01, static function () use (&$Outcome, $Loop): void {
            if ($Outcome !== null) {
               $Loop->destroy();
            }
         });
         $Loop->loop();

         $udpResult = [$Outcome?->name, $Flow->input];
         @fclose($Socket);
         @fclose($Peer);

         yield assert(
            assertion: $Outcome === Outcomes::Received && $Flow->input === 'pong',
            description: 'Embedded UDP client receives reply above FD_SETSIZE on Poll — observed: ' . json_encode($udpResult)
         );

         // @ 2) Embedded TCP client async dial + Pool::check() above FD_SETSIZE
         $Listener = stream_socket_server('tcp://127.0.0.1:0', $code, $message);
         [$tcpHost, $tcpPort] = explode(':', (string) stream_socket_get_name($Listener, false));

         $Accepted = null;
         $Dialed = null;
         $Checked = false;
         $DialClient = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED);
         $DialConnections = $DialClient->Connections;
         $DialLoop = new Poll($DialConnections);
         $DialClient->react($DialLoop);
         $DialClient->schedule(static fn (mixed $value = null): mixed => Fiber::suspend($value));
         $DialClient->configure(new TCPConfigs(host: $tcpHost, port: (int) $tcpPort));

         $DialFiber = new Fiber(static function () use ($DialClient, $Listener, &$Accepted, &$Dialed, &$Checked): void {
            $Sock = $DialClient->connect();
            $Accepted = @stream_socket_accept($Listener, 2);
            if (is_resource($Sock)) {
               $Dialed = $Sock;
               $Conn = $DialClient->Connections->Connections[(int) $Sock] ?? null;
               if ($Conn !== null) {
                  $Checked = (new TCPPool)->check($Conn);
               }
            }
         });
         $DialLoop->schedule($DialFiber, $DialFiber->start());
         $DialLoop->defer(microtime(true) + 2.5, static fn () => $DialLoop->destroy());
         $DialLoop->repeat(0.01, static function () use ($DialFiber, $DialLoop): void {
            if ($DialFiber->isTerminated()) {
               $DialLoop->destroy();
            }
         });
         $DialLoop->loop();

         $dialOk = is_resource($Dialed) && is_resource($Accepted) && $Checked === true;
         if (is_resource($Dialed)) {
            $reads = [$Dialed];
            $writes = [];
            $silent = Selector::poll($reads, $writes, 0, 0);
            fwrite($Accepted, 'hi');
            $reads = [$Dialed];
            $writes = [];
            $ready = Selector::poll($reads, $writes, 0, 50_000);
         }
         else {
            $silent = -1;
            $ready = -1;
         }

         if (is_resource($Dialed)) {
            @fclose($Dialed);
         }
         if (is_resource($Accepted)) {
            @fclose($Accepted);
         }
         @fclose($Listener);

         yield assert(
            assertion: $dialOk && $silent === 0 && $ready === 1,
            description: "Embedded TCP dial + Pool::check() + Selector::poll() succeed above FD_SETSIZE — dialOk=" . var_export($dialOk, true) . ", silent={$silent}, ready={$ready}"
         );

         // @ 3) HTTP_Server_CLI::shed() above FD_SETSIZE (closes silent, keeps readable, ignores stale closed)
         $SavedConns = ServerConnections::$Connections;
         $ShedPairs = [];
         try {
            $makeConn = static function ($Sock): object {
               return new class ($Sock) extends ServerConnection {
                  public bool $closed = false;

                  /** @param resource $Sock */
                  public function __construct (mixed &$Sock)
                  {
                     $this->Socket = $Sock;
                     $this->timers = [];
                     $this->expiration = 15;
                     $this->ip = '127.0.0.1';
                     $this->port = 12345;
                     $this->encrypted = false;
                     $this->handshaking = false;
                     $this->handshakeTimer = 0;
                     $this->status = ServerConnections::STATUS_ESTABLISHED;
                     $this->started = time();
                     $this->used = time();
                     $this->writes = 1;
                     $this->downloading = [];
                     $this->uploading = [];
                  }

                  public function close (): true
                  {
                     $this->closed = true;
                     $this->status = ServerConnections::STATUS_CLOSED;

                     return true;
                  }
               };
            };
            $pSilent = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pReady = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pClosed = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $ShedPairs = [$pSilent, $pReady, $pClosed];
            fwrite($pReady[1], 'GET / HTTP/1.1');
            fclose($pClosed[0]);
            fclose($pClosed[1]);

            $SilentConn = $makeConn($pSilent[0]);
            $ReadyConn = $makeConn($pReady[0]);
            $StaleConn = $makeConn($pClosed[0]);
            ServerConnections::$Connections = [1 => $SilentConn, 2 => $ReadyConn, 3 => $StaleConn];

            $Node = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
            Closure::bind(function (): void {
               $this->shed();
            }, $Node, HTTP_Server_CLI::class)();

            yield assert(
               assertion: $SilentConn->closed === true && $ReadyConn->closed === false,
               description: 'HTTP_Server_CLI::shed() closes silent and keeps readable sockets above FD_SETSIZE even with a stale closed entry'
            );

            // @ 3b) >512 connections spanning 2 chunks: poisoning chunk 1 with an unpollable
            //   php://memory handle must NOT prevent chunk 2's silent sockets from being shed
            $ChunkConns = [];
            $poison = fopen('php://memory', 'r+');
            $ChunkConns[1] = $makeConn($poison);
            $chunkPairs = [];
            for ($k = 2; $k <= 520; $k++) {
               $cp = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               $chunkPairs[] = $cp;
               $ChunkConns[$k] = $makeConn($cp[0]);
            }
            ServerConnections::$Connections = $ChunkConns;
            Closure::bind(function (): void {
               $this->shed();
            }, $Node, HTTP_Server_CLI::class)();
            $chunk2Closed = 0;
            for ($k = 513; $k <= 520; $k++) {
               if ($ChunkConns[$k]->closed === true) {
                  $chunk2Closed++;
               }
            }
            fclose($poison);
            foreach ($chunkPairs as $cp) {
               @fclose($cp[0]);
               @fclose($cp[1]);
            }

            yield assert(
               assertion: $chunk2Closed === 8,
               description: "HTTP_Server_CLI::shed() chunks by 512 and continues past a poisoned chunk — chunk2Closed={$chunk2Closed} of 8"
            );
         }
         finally {
            ServerConnections::$Connections = $SavedConns;
            foreach ($ShedPairs as $sp) {
               foreach ($sp as $end) {
                  if (is_resource($end)) {
                     @fclose($end);
                  }
               }
            }
         }

         // @ 4) ADI\Database\Connection::establish() above FD_SETSIZE
         $dbListener = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
         [$dbHost, $dbPort] = explode(':', (string) stream_socket_get_name($dbListener, false));
         $DBConfig = new DBConfig(['driver' => 'pgsql', 'host' => $dbHost, 'port' => (int) $dbPort, 'database' => 'test', 'username' => 'test', 'secure' => ['mode' => 'disable']]);
         $DBConn = new DBConnection($DBConfig);
         $DBConn->connect();
         $dbPeer = stream_socket_accept($dbListener, 2);
         $established = false;
         for ($i = 0; $i < 50; $i++) {
            $res = $DBConn->establish();
            if ($res === true) {
               $established = true;
               break;
            }
            usleep(2_000);
         }
         $DBConn->disconnect();
         @fclose($dbPeer);
         @fclose($dbListener);

         yield assert(
            assertion: $established === true,
            description: 'ADI\Database\Connection::establish() settles a non-blocking TCP dial above FD_SETSIZE'
         );

         // @ 5) ADI\Database\Pool::wait() above FD_SETSIZE + EINTR retry
         $dbPair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($dbPair === false) {
            throw new RuntimeException('Could not create Pool::wait() socket pair.');
         }
         stream_set_blocking($dbPair[0], false);
         stream_set_blocking($dbPair[1], false);
         $stopPipe = null;
         $WaitPool = new class ($dbPair[0], $dbPair[1], $stopPipe) extends DBPool {
            public int $advances = 0;
            /** @var resource */
            private mixed $sock;
            /** @var resource */
            private mixed $peer;
            /** @var null|resource */
            private mixed $stop;

            /**
             * @param resource $sock
             * @param resource $peer
             * @param null|resource $stop
             */
            public function __construct (mixed $sock, mixed $peer, mixed &$stop)
            {
               $this->sock = $sock;
               $this->peer = $peer;
               $this->stop = &$stop;
            }

            public function advance (DBOperation $Operation): DBOperation
            {
               $this->advances++;
               $data = (string) @fread($this->sock, 16);
               if ($data !== '') {
                  $Operation->state = OperationStates::Finished;
                  Closure::bind(function (): void {
                     $this->finished = true;
                  }, $Operation, DBOperation::class)();

                  return $Operation;
               }
               // @ Deterministic handoff: once EINTR triggered advance #2, stop
               //   the signaler child and write data so advance #3 finishes cleanly
               if ($this->advances === 2) {
                  if (is_resource($this->stop)) {
                     @fclose($this->stop);
                     $this->stop = null;
                  }
                  fwrite($this->peer, 'done');
               }
               $Operation->state = OperationStates::Reading;
               $Readiness = Readiness::read($this->sock, microtime(true) + 2.0);
               Closure::bind(function () use ($Readiness): void {
                  $this->Readiness = $Readiness;
               }, $Operation, DBOperation::class)();

               return $Operation;
            }
         };
         $Op = new DBOperation(null, [], 2.0);
         $Op->Pool = $WaitPool;
         $hasPcntl = function_exists('pcntl_fork') && function_exists('pcntl_signal');
         $priorUsr1 = $hasPcntl ? pcntl_signal_get_handler(SIGUSR1) : null;
         $priorAsync = $hasPcntl ? pcntl_async_signals() : null;
         $waitPid = -1;
         $waitElapsed = 0.0;
         try {
            if ($hasPcntl) {
               $sigPipe = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
               if ($sigPipe === false) {
                  throw new RuntimeException('Could not create EINTR stop pipe.');
               }
               stream_set_blocking($sigPipe[0], false);
               pcntl_async_signals(false);
               pcntl_signal(SIGUSR1, static function (): void {}, false);
               $parentPid = posix_getpid();
               $waitPid = pcntl_fork();
               if ($waitPid === -1) {
                  fclose($sigPipe[0]);
                  fclose($sigPipe[1]);
                  throw new RuntimeException('pcntl_fork() failed in Pool::wait() EINTR test.');
               }
               if ($waitPid === 0) {
                  fclose($sigPipe[1]);
                  pcntl_alarm(3);
                  while (true) {
                     @fread($sigPipe[0], 1);
                     if (@feof($sigPipe[0])) {
                        break;
                     }
                     posix_kill($parentPid, SIGUSR1);
                     usleep(1000);
                  }
                  posix_kill(posix_getpid(), SIGKILL);
                  exit(0);
               }
               fclose($sigPipe[0]);
               $stopPipe = $sigPipe[1];
            }
            else {
               fwrite($dbPair[1], 'done');
            }
            $tWait0 = microtime(true);
            $WaitPool->wait($Op);
            $waitElapsed = microtime(true) - $tWait0;
         }
         finally {
            if (is_resource($stopPipe)) {
               @fclose($stopPipe);
            }
            if ($waitPid > 0) {
               posix_kill($waitPid, SIGKILL);
               pcntl_waitpid($waitPid, $st);
            }
            // ! Drain any pending SIGUSR1 AFTER reaping child and BEFORE restoring prior handler
            if (function_exists('pcntl_signal_dispatch')) {
               pcntl_signal_dispatch();
            }
            if ($priorAsync !== null) {
               pcntl_async_signals($priorAsync);
            }
            if ($priorUsr1 !== null) {
               pcntl_signal(SIGUSR1, $priorUsr1);
            }
            @fclose($dbPair[0]);
            @fclose($dbPair[1]);
         }

         yield assert(
            assertion: $Op->finished === true
               && ($hasPcntl ? ($WaitPool->advances >= 3 && $waitElapsed < 0.5) : $WaitPool->advances >= 1),
            description: sprintf(
               'ADI\Database\Pool::wait() survives EINTR and completes above FD_SETSIZE — advances=%d, elapsed=%.3fs',
               $WaitPool->advances,
               $waitElapsed
            )
         );

         // @ 6) ABI\Resources\Storage\Drivers\S3::pump() above FD_SETSIZE
         if (function_exists('pcntl_fork')) {
            $s3Srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es);
            [$s3Host, $s3Port] = explode(':', (string) stream_socket_get_name($s3Srv, false));
            $s3Pid = pcntl_fork();
            if ($s3Pid === 0) {
               for ($n = 1; $n <= 2; $n++) {
                  $c = @stream_socket_accept($s3Srv, 5);
                  if ($c === false) {
                     break;
                  }
                  stream_set_timeout($c, 2);
                  $buf = '';
                  while (! str_contains($buf, "\r\n\r\n")) {
                     $chunk = fread($c, 4096);
                     if ($chunk === false || $chunk === '') {
                        break;
                     }
                     $buf .= $chunk;
                  }
                  // Drain request body per Content-Length before replying/closing to avoid TCP RST
                  $sep = strpos($buf, "\r\n\r\n");
                  if ($sep !== false) {
                     $head = substr($buf, 0, $sep);
                     $bodyRead = strlen($buf) - ($sep + 4);
                     if (preg_match('/^content-length:\s*(\d+)/im', $head, $cl)) {
                        $need = (int) $cl[1];
                        while ($bodyRead < $need) {
                           $more = fread($c, $need - $bodyRead);
                           if ($more === false || $more === '') {
                              break;
                           }
                           $bodyRead += strlen($more);
                        }
                     }
                  }
                  $etag = "etag{$n}";
                  fwrite($c, "HTTP/1.1 200 OK\r\nETag: \"{$etag}\"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
                  fclose($c);
               }
               fclose($s3Srv);
               posix_kill(posix_getpid(), SIGKILL);
               exit(0);
            }
            fclose($s3Srv);

            $emptySource = fopen('php://temp', 'r+');
            try {
               $S3 = new S3('', [
                  'endpoint' => "http://{$s3Host}:{$s3Port}",
                  'region' => 'us-east-1',
                  'bucket' => 'highfd',
                  'key' => 'AKIAEXAMPLE',
                  'secret' => 'secret',
                  'pathStyle' => true,
                  'insecure' => true,
                  'timeout' => 3.0,
               ]);
               $etags = Closure::bind(function () use ($emptySource): array|false {
                  return $this->pump('/object.bin', $emptySource, 'upload-1', 'part-one', 'part-two');
               }, $S3, S3::class)();
            }
            finally {
               if (is_resource($emptySource)) {
                  fclose($emptySource);
               }
               if ($s3Pid > 0) {
                  @posix_kill($s3Pid, SIGKILL);
                  pcntl_waitpid($s3Pid, $st);
               }
            }

            yield assert(
               assertion: is_array($etags) && count($etags) === 2 && isset($etags[1], $etags[2]),
               description: 'S3::pump() completes pipelined multipart uploads above FD_SETSIZE — observed: ' . json_encode($etags)
            );
         }
      }
      finally {
         foreach ($fillers as $fh) {
            @fclose($fh);
         }
         if ($raised && is_int($soft) && is_int($hard)) {
            @posix_setrlimit(POSIX_RLIMIT_NOFILE, $soft, $hard);
         }
      }
   }
);
