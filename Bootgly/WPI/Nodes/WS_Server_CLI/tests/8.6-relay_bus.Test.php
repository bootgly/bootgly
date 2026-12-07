<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Logs\Data\Display;
use Bootgly\ACI\Logs\Handlers\Memory;
use Bootgly\ACI\Logs\Logger;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections;
use Bootgly\WPI\Events\Select;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI;
use Bootgly\WPI\Nodes\WS_Server_CLI\Relay;


/**
 * The cross-worker bus a node builds before the fork, and a worker's Relay
 * on it.
 *
 * - The transport's pair helper builds datagram pairs too (`SOCK_DGRAM`
 *   ends, where ext-sockets can tell), close-on-exec
 *   where ext-sockets offers `SOCK_CLOEXEC`: a process a worker starts
 *   inherits none of the bus ends (a plain `stream_socket_pair()`, the
 *   control, is inherited); one envelope of 60 KB crosses as one datagram.
 * - A peer whose mailbox is full drops the envelope at once: `relay()` never
 *   waits on it (each call well under 50 ms) and counts the drops.
 * - An envelope over `Relay::$maxDatagram` (a 70 KiB broadcast) reaches no
 *   peer: it is counted as dropped for each one, and the worker logs one
 *   warning, however many such broadcasts follow.
 * - `wire()` joins a worker once per process: it reads the mailbox on the
 *   worker loop, a second call keeps the same Relay and one registration,
 *   `detach()` unregisters it, and a later `wire()` in the same process does
 *   nothing — while a forked process wires its own.
 * - The dedicated server's orderly stop (`conclude()`) closes every end of the
 *   bus its master built: a master that lives on (Test mode) keeps none; so
 *   does a reload (`unload()`), for a bus the exec would not close itself.
 */
return new Test(
   description: 'The cross-worker relay bus: close-on-exec datagram pairs, a full peer never blocks, one wiring per process',
   test: function () {
      $Pair = Closure::bind(static function (int $type): array|false {
         return TCP_Server_CLI::pair($type);
      }, null, TCP_Server_CLI::class);
      $Wired = new ReflectionProperty(Relay::class, 'wired');
      $Warned = new ReflectionProperty(Relay::class, 'warned');
      $Reads = new ReflectionProperty(Select::class, 'reads');

      $Ends = [];
      $OldEvent = isset(TCP_Server_CLI::$Event) ? TCP_Server_CLI::$Event : null;
      $OldInstance = Relay::$Instance;
      $oldWired = $Wired->getValue();
      $oldWarned = $Warned->getValue();
      $previousSegments = Display::$segments;
      $PreviousTap = Logger::$Tap;
      $Select = null;
      $Evidence = ['error' => ''];

      // ! A bus of `$workers` datagram pairs from the helper
      $Bus = static function (int $workers) use ($Pair, &$Ends): array {
         $Pairs = [];
         for ($worker = 0; $worker < $workers; $worker++) {
            $Built = $Pair(STREAM_SOCK_DGRAM);
            if ($Built === false) {
               throw new RuntimeException('U86 could not build a datagram pair.');
            }
            foreach ($Built as $End) {
               $Ends[] = $End;
            }
            $Pairs[$worker] = $Built;
         }

         return $Pairs;
      };
      // ! Worker #0's view of a 2-worker bus whose peer receive end stays
      //   open here (the constructor closes the peers' receive ends; a decoy
      //   takes that place, as the peer process keeps its own)
      $Worker = static function () use ($Bus, $Pair, &$Ends): array {
         $Pairs = $Bus(2);
         $Decoy = $Pair(STREAM_SOCK_DGRAM);
         if ($Decoy === false) {
            throw new RuntimeException('U86 could not build a decoy pair.');
         }
         $Ends[] = $Decoy[0];
         $Ends[] = $Decoy[1];
         $Mailbox = $Pairs[1][0];
         $Pairs[1][0] = $Decoy[0];

         return [$Pairs, $Mailbox];
      };
      // ! The inodes of the sockets a process started now holds open
      $Inherited = static function (array $Sockets): array {
         $Pipes = [];
         $Process = proc_open(['/bin/sh', '-c', 'ls -l /proc/self/fd 2>/dev/null'], [1 => ['pipe', 'w']], $Pipes);
         if (is_resource($Process) === false) {
            return ['unavailable'];
         }
         $listing = (string) stream_get_contents($Pipes[1]);
         fclose($Pipes[1]);
         proc_close($Process);

         $found = [];
         foreach ($Sockets as $label => $Socket) {
            $Stat = fstat($Socket);
            $inode = is_array($Stat) ? $Stat['ino'] : -1;
            $found[$label] = str_contains($listing, "socket:[{$inode}]");
         }

         return $found;
      };

      try {
         $Peers = new class implements Connections {
            public function connect (): bool
            {
               return false;
            }
         };
         $Select = new Select($Peers);
         TCP_Server_CLI::$Event = $Select;

         // @ Close-on-exec: the helper's ends are not inherited, a plain pair's are
         $Plain = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_DGRAM, STREAM_IPPROTO_IP);
         if ($Plain === false) {
            throw new RuntimeException('U86 could not build the control pair.');
         }
         $Ends[] = $Plain[0];
         $Ends[] = $Plain[1];
         $Helper = $Bus(1)[0];
         $cloexec = defined('SOCK_CLOEXEC') && function_exists('socket_create_pair');
         $types = [];
         if (function_exists('socket_import_stream')) {
            foreach ($Helper as $End) {
               $Socket = socket_import_stream($End);
               $types[] = $Socket === false ? null : socket_get_option($Socket, SOL_SOCKET, SO_TYPE) === SOCK_DGRAM;
            }
         }
         $Evidence['cloexec'] = [
            $cloexec,
            $Inherited(['helper send' => $Helper[1], 'helper mailbox' => $Helper[0], 'plain' => $Plain[0]]),
            $types,
         ];

         // @ One 60 KB envelope crosses as one datagram
         [$Pairs, $Mailbox] = $Worker();
         $Relay = new Relay($Pairs, 0, 2);
         $frame = str_repeat('F', 60_000);
         $Relay->relay('lobby', $frame);
         stream_set_blocking($Mailbox, false);
         stream_set_chunk_size($Mailbox, Relay::$maxDatagram);
         $datagram = (string) fread($Mailbox, Relay::$maxDatagram);
         $header = pack('N', 5);
         $Evidence['whole'] = [strlen($datagram), $datagram === "{$header}lobby{$frame}", $Relay->dropped];

         // @ A full peer: never waited on, the drops counted. A blocking
         //   end would wait `default_socket_timeout` per call: 1 s here, and
         //   the first slow call ends the leg
         $timeout = (string) ini_get('default_socket_timeout');
         ini_set('default_socket_timeout', '1');
         [$Pairs, $Mailbox] = $Worker();
         ini_set('default_socket_timeout', $timeout);
         $Relay = new Relay($Pairs, 0, 2);
         $slowest = 0.0;
         $calls = 2_000;
         for ($call = 0; $call < $calls; $call++) {
            $started = hrtime(true);
            $Relay->relay('lobby', str_repeat('P', 1_000));
            $slowest = max($slowest, (hrtime(true) - $started) / 1e9);
            if ($slowest >= 0.050) {
               break;
            }
         }
         stream_set_blocking($Mailbox, false);
         stream_set_chunk_size($Mailbox, Relay::$maxDatagram);
         $delivered = 0;
         while (($datagram = fread($Mailbox, Relay::$maxDatagram)) !== false && $datagram !== '') {
            $delivered++;
         }
         $Evidence['full'] = [
            $slowest < 0.050,
            $Relay->dropped > 0,
            $delivered + $Relay->dropped === $calls,
            $delivered > 0,
         ];

         // @ Over the cap: no peer gets it, each counts a drop, one warning
         //   per worker however many follow
         Display::$segments = Display::NONE;
         $Tap = new Memory;
         Logger::$Tap = $Tap;
         $Warned->setValue(null, 0);
         [$Pairs, $Mailbox] = $Worker();
         $Relay = new Relay($Pairs, 0, 2);
         $Relay->relay('lobby', str_repeat('O', 70 * 1024));
         $Relay->relay('lobby', str_repeat('O', 70 * 1024));
         // ! A 3-worker bus: worker #0 has two peers, one drop each
         $Wide = new Relay($Bus(3), 0, 3);
         $Wide->relay('lobby', str_repeat('O', 70 * 1024));
         $Wide->relay('lobby', str_repeat('O', 70 * 1024));
         stream_set_blocking($Mailbox, false);
         stream_set_chunk_size($Mailbox, Relay::$maxDatagram);
         $Evidence['over'] = [
            fread($Mailbox, Relay::$maxDatagram),
            $Relay->dropped,
            $Wide->dropped,
            count($Tap->Records),
            $Tap->Records[0]->Level->name ?? null,
            str_contains($Tap->Records[0]->message ?? '', 'datagram cap'),
         ];
         Display::$segments = $previousSegments;
         Logger::$Tap = $PreviousTap;

         // @ One wiring per process
         $Wired->setValue(null, 0);
         Relay::$Instance = null;
         [$Pairs, $Mailbox] = $Worker();
         $before = count($Reads->getValue($Select));
         Relay::wire($Pairs, 0, 2);
         $First = Relay::$Instance;
         $registered = $First !== null && isset($Reads->getValue($Select)[(int) $First->Socket]);
         Relay::wire($Pairs, 0, 2);
         $again = [Relay::$Instance === $First, count($Reads->getValue($Select)) - $before];
         Relay::detach();
         $detached = [Relay::$Instance, $First !== null && isset($Reads->getValue($Select)[(int) $First->Socket])];
         [$Others] = $Worker();
         Relay::wire($Others, 0, 2);
         $rewired = Relay::$Instance;
         Relay::wire([], 0, 2);
         $Evidence['wire'] = [$registered, $again, $detached, $rewired];

         // @ A forked process wires its own
         $forked = 'skipped';
         if (function_exists('pcntl_fork') && function_exists('posix_kill')) {
            $Channel = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            [$Fork] = $Worker();
            $PID = $Channel === false ? -1 : pcntl_fork();
            if ($PID === 0 && $Channel !== false) {
               // ! The child: wire, report, and die without running the
               //   runner's shutdown
               Relay::wire($Fork, 0, 2);
               fwrite($Channel[1], Relay::$Instance === null ? 'none' : 'wired');
               posix_kill(posix_getpid(), SIGKILL);
            }
            if ($PID > 0 && $Channel !== false) {
               fclose($Channel[1]);
               stream_set_timeout($Channel[0], 5);
               $forked = (string) fread($Channel[0], 16);
               fclose($Channel[0]);
               pcntl_waitpid($PID, $status);
            }
         }
         $Evidence['fork'] = $forked;

         // @ The master's orderly stop closes the bus it built
         $Node = new ReflectionClass(WS_Server_CLI::class)->newInstanceWithoutConstructor();
         new ReflectionProperty(TCP_Server_CLI::class, 'workers')->setValue($Node, 2);
         $Booting = Closure::bind(function (): array {
            $this->booting();

            return $this->buses;
         }, $Node, WS_Server_CLI::class);
         $Concluding = Closure::bind(function (): array {
            $this->conclude();

            return $this->buses;
         }, $Node, WS_Server_CLI::class);
         $Unloading = Closure::bind(function (): array {
            $this->unload();

            return $this->buses;
         }, $Node, WS_Server_CLI::class);
         $Released = static function (callable $Release) use ($Booting, &$Ends): array {
            $Built = $Booting();
            $Members = [];
            foreach ($Built as $Pair) {
               foreach ($Pair as $End) {
                  $Ends[] = $End;
                  $Members[] = $End;
               }
            }
            $Left = $Release();
            $open = 0;
            foreach ($Members as $End) {
               if (is_resource($End)) {
                  $open++;
               }
            }

            return [count($Built), count($Members), $open, $Left];
         };
         $Evidence['reload'] = $Released($Unloading);
         $Built = $Booting();
         $Stopped = [];
         foreach ($Built as $Members) {
            foreach ($Members as $End) {
               $Ends[] = $End;
               $Stopped[] = $End;
            }
         }
         $Left = $Concluding();
         $open = 0;
         foreach ($Stopped as $End) {
            if (is_resource($End)) {
               $open++;
            }
         }
         $Evidence['stop'] = [count($Built), count($Stopped), $open, $Left];
      }
      catch (Throwable $Throwable) {
         $Evidence['error'] = $Throwable::class . ": {$Throwable->getMessage()} @ {$Throwable->getFile()}:{$Throwable->getLine()}";
      }
      finally {
         Relay::$Instance = $OldInstance;
         $Wired->setValue(null, $oldWired);
         $Warned->setValue(null, $oldWarned);
         Display::$segments = $previousSegments;
         Logger::$Tap = $PreviousTap;
         if ($OldEvent !== null) {
            TCP_Server_CLI::$Event = $OldEvent;
         }
         if ($Select !== null) {
            try {
               $Select->destroy();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         foreach ($Ends as $End) {
            if (is_resource($End)) {
               fclose($End);
            }
         }
      }

      yield assert(
         assertion: $Evidence['error'] === '',
         description: "the fixture runs: {$Evidence['error']}"
      );
      $cloexec = $Evidence['cloexec'][0] ?? false;
      yield assert(
         assertion: ($Evidence['cloexec'][1] ?? null) === [
            'helper send' => $cloexec === false,
            'helper mailbox' => $cloexec === false,
            'plain' => true,
         ]
            && in_array($Evidence['cloexec'][2] ?? null, [[], [true, true]], true),
         description: 'the helper builds datagram ends a spawned process does not inherit (close-on-exec); a plain pair is inherited: '
            . json_encode($Evidence['cloexec'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['whole'] ?? null) === [4 + 5 + 60_000, true, 0],
         description: 'a 60 KB envelope crosses the bus as one whole datagram: ' . json_encode($Evidence['whole'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['full'] ?? null) === [true, true, true, true],
         description: 'a full peer mailbox never stops relay() (each call under 50 ms): the envelope is dropped and counted: '
            . json_encode($Evidence['full'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['over'] ?? null) === ['', 2, 4, 1, 'Warning', true],
         description: 'a 70 KiB broadcast reaches no peer: each peer counts a drop (two peers, two per envelope), and the worker warns once: '
            . json_encode($Evidence['over'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['wire'] ?? null) === [true, [true, 1], [null, false], null],
         description: 'wire() reads the mailbox on the worker loop once per process; detach() unregisters it and a later wire() in the process does nothing: '
            . json_encode($Evidence['wire'] ?? null)
      );
      yield assert(
         assertion: in_array($Evidence['fork'] ?? null, ['wired', 'skipped'], true),
         description: 'a forked process wires its own Relay: ' . json_encode($Evidence['fork'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['reload'] ?? null) === [2, 4, 0, []],
         description: 'the dedicated server\'s reload closes every end of the bus before the exec: '
            . json_encode($Evidence['reload'] ?? null)
      );
      yield assert(
         assertion: ($Evidence['stop'] ?? null) === [2, 4, 0, []],
         description: 'the dedicated server\'s orderly stop closes every end of the bus its master built: '
            . json_encode($Evidence['stop'] ?? null)
      );
   }
);
