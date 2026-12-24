<?php
/*
 * A scripted origin that keeps every connection it accepts, for the cases about the queue
 * and the pool of the client (8.7, 11.5, 14.1).
 *
 * Returns a closure: `(array $script, int $streams = 1, bool $h2 = true, string $PEM = '')
 * => array{port:int,Pipe:resource,PID:int}` that forks one origin on a free port of
 * `127.0.0.1` — HTTP/2 allowing `$streams` streams on each connection, or HTTP/1.1; over TLS
 * when `$PEM` names a certificate file. It writes to the pipe one line for each request it
 * reads, `connection:body`, and `connection:closed` for each connection it closes.
 *
 * `$script` maps the body of a request to what follows it, as `[delay in seconds, act...]`
 * steps; without a script it is answered at once. The acts:
 *
 * - `answer`, or `answer:body` for an earlier request that waits;
 * - `streams=N`, `goaway` (naming the last request of the connection), `close` — on the
 *   connection of the request, or on the one numbered after an `@` (`streams=0@1`).
 *
 * The caller kills and reaps it; it ends by itself after 20 s.
 */


return static function (array $script, int $streams = 1, bool $h2 = true, string $PEM = ''): array {
   $Listener = stream_socket_server(
      'tcp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
      stream_context_create($PEM === '' ? [] : ['ssl' => ['local_cert' => $PEM]])
   );
   $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
   if ($Listener === false || $Pair === false) {
      throw new RuntimeException('could not create the scripted origin');
   }
   $port = (int) substr((string) strrchr((string) stream_socket_get_name($Listener, false), ':'), 1);

   $PID = pcntl_fork();
   if ($PID === -1) {
      throw new RuntimeException('could not fork the scripted origin');
   }
   // @ Parent
   if ($PID > 0) {
      fclose($Listener);
      fclose($Pair[1]);
      stream_set_blocking($Pair[0], false);

      return [$port, $Pair[0], $PID];
   }

   // @ Child: the origin
   $Frame = static fn (int $type, int $flags, int $stream, string $payload = ''): string
      => substr(pack('N', strlen($payload)), 1) . chr($type) . chr($flags) . pack('N', $stream) . $payload;
   /** @var array<int,resource> $Peers */
   $Peers = [];
   $buffers = [];
   $last = [];
   $accepted = 0;
   /** @var array<string,array{int,int}> $Waiting The connection and the stream of each request. */
   $Waiting = [];
   /** @var array<int,array{float,int,string,array<int,string>}> $steps */
   $steps = [];
   $end = microtime(true) + 20;

   // @@ Serve until the caller kills it
   while (microtime(true) < $end) {
      // # Steps that are due: what one step sends on a connection is one write
      foreach ($steps as $index => [$at, $number, $body, $acts]) {
         if (microtime(true) < $at) {
            continue;
         }
         unset($steps[$index]);

         $wires = [];
         $closes = [];
         foreach ($acts as $act) {
            [$act, $target] = explode('@', "{$act}@{$number}");
            [$act, $argument] = preg_split('/[:=]/', "{$act}:");
            if ($act === 'answer') {
               [$target, $stream] = $Waiting[$argument === '' ? $body : $argument];
            }
            if ($act === 'close') {
               $closes[] = (int) $target;

               continue;
            }
            $wires[(int) $target] = ($wires[(int) $target] ?? '') . match ($act) {
               'answer' => $h2
                  ? $Frame(1, 0x5, $stream, "\x88")
                  : "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok",
               'streams' => $Frame(4, 0, 0, pack('nN', 3, (int) $argument)),
               'goaway' => $Frame(7, 0, 0, pack('NN', $last[(int) $target], 0))
            };
         }

         foreach ($wires as $target => $wire) {
            if (isset($Peers[$target])) {
               @fwrite($Peers[$target], $wire);
            }
         }
         foreach ($closes as $target) {
            if (isset($Peers[$target])) {
               fclose($Peers[$target]);
               unset($Peers[$target]);
               fwrite($Pair[1], "{$target}:closed\n");
            }
         }
      }

      $read = [$Listener, ...$Peers];
      $write = $except = null;
      if ((int) @stream_select($read, $write, $except, 0, 5_000) === 0) {
         continue;
      }

      foreach ($read as $Socket) {
         // # Accept
         if ($Socket === $Listener) {
            $Peer = stream_socket_accept($Listener);
            if (
               $Peer === false
               || ($PEM !== '' && @stream_socket_enable_crypto($Peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER) !== true)
            ) {
               continue;
            }
            $Peers[++$accepted] = $Peer;
            $buffers[$accepted] = '';
            if ($h2) {
               fwrite($Peer, $Frame(4, 0, 0, pack('nN', 3, $streams)));
            }

            continue;
         }

         // # Read
         $number = array_search($Socket, $Peers, true);
         $chunk = @fread($Socket, 65_536);
         if ($chunk === '' || $chunk === false) {
            if (feof($Socket)) {
               fclose($Socket);
               unset($Peers[$number]);
            }

            continue;
         }
         $buffers[$number] .= $chunk;

         // # Parse: every request has a body, in one frame over HTTP/2
         $Requests = [];
         if ($h2 === false) {
            [$head, $body] = explode("\r\n\r\n", "{$buffers[$number]}\r\n\r\n");
            if (preg_match('/^content-length: (\d+)/im', $head, $matches) === 1 && strlen($body) >= (int) $matches[1]) {
               $Requests[] = [0, $body];
               $buffers[$number] = '';
            }
         }
         else if (str_starts_with($buffers[$number], 'PRI')) {
            $buffers[$number] = substr($buffers[$number], 24);
         }
         while ($h2 && strlen($buffers[$number]) >= 9) {
            $length = unpack('N', "\0" . substr($buffers[$number], 0, 3))[1];
            if (strlen($buffers[$number]) < 9 + $length) {
               break;
            }
            $type = ord($buffers[$number][3]);
            $flags = ord($buffers[$number][4]);
            $stream = unpack('N', substr($buffers[$number], 5, 4))[1];
            $payload = substr($buffers[$number], 9, $length);
            $buffers[$number] = substr($buffers[$number], 9 + $length);
            if ($type === 4 && ($flags & 0x1) === 0) {
               fwrite($Socket, $Frame(4, 0x1, 0));
            }
            if ($type === 0) {
               $Requests[] = [$stream, $payload];
            }
         }

         foreach ($Requests as [$stream, $body]) {
            fwrite($Pair[1], "{$number}:{$body}\n");
            $Waiting[$body] = [$number, $stream];
            $last[$number] = $stream;
            foreach ($script[$body] ?? [[0, 'answer']] as $step) {
               $steps[] = [microtime(true) + $step[0], $number, $body, array_slice($step, 1)];
            }
         }
      }
   }

   posix_kill(posix_getpid(), SIGKILL);
   exit;
};
