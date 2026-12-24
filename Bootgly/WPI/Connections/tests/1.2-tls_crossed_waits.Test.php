<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertion\Auxiliaries\Op;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Connections\tests\Bare;
use Bootgly\WPI\Connections\tests\Handmade;
use Bootgly\WPI\Connections\TLS;
use Bootgly\WPI\Interfaces\TCP_Client_CLI;


require_once __DIR__ . '/Bare.php';
require_once __DIR__ . '/Handmade.php';


/**
 * What a TLS session waits for, on real sessions of both roles, with a peer that
 * can ask for a key update in return:
 *
 * - `TLS::probe()`: an empty read waits to write only while the socket is full
 *   and an answer is due. Nothing to read, part of a record and a session that
 *   ended are no such wait, and bytes that one more read brings are not lost;
 * - `TLS->diagnose()`: a write that moved nothing waits for room on a full
 *   socket, for the peer behind a part of a key update, and for nothing once a
 *   fatal alert ended the session. Before PHP 8.6 the last two are guesses: they
 *   take a run of such writes, and the end of the session takes time as well;
 * - `TLS->defer()`: before PHP 8.6, such a write is tried again after a while,
 *   once however often it is asked for, after waits that grow up to a limit. One
 *   that was cancelled leaves room for the next, also in a loop that was destroyed.
 */
return new Test(
   description: 'It should tell what a TLS session waits for after a read or a write that moved nothing',
   skip: extension_loaded('openssl') === false || extension_loaded('sockets') === false,
   test: new Assertions(Case: function (): Generator {
      $Results = [];
      foreach (['server', 'client'] as $role) {
         $Streams = [];
         // ! One session: PHP's end and the handmade one
         $connect = static function () use ($role, &$Streams): array {
            $options = ['ssl' => [
               'local_cert' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
               'local_pk' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.key.pem',
               'verify_peer' => false,
               'verify_peer_name' => false,
               'allow_self_signed' => true,
            ]];
            $Listener = stream_socket_server('tcp://127.0.0.1:0', context: stream_context_create($options));
            $Client = stream_socket_client('tcp://' . stream_socket_get_name($Listener, false), context: stream_context_create($options));
            $Accepted = stream_socket_accept($Listener, 2);
            array_push($Streams, $Listener, $Client, $Accepted);
            foreach ([$Client, $Accepted] as $Stream) {
               stream_set_blocking($Stream, false);
               stream_set_read_buffer($Stream, 0);
               Handmade::shrink($Stream);
            }
            [$Socket, $Raw] = $role === 'server' ? [$Accepted, $Client] : [$Client, $Accepted];
            $settled = 0;
            $advance = static function () use ($Socket, $role, &$settled): void {
               if ($settled === 0) {
                  $settled = @stream_socket_enable_crypto($Socket, true, $role === 'server' ? STREAM_CRYPTO_METHOD_TLSv1_3_SERVER : STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT);
               }
            };
            $Peer = new Handmade($Raw);
            $role === 'server' ? $Peer->connect($advance) : $Peer->accept($advance);
            $deadline = hrtime(true) + 2_000_000_000;
            while ($settled === 0 && hrtime(true) < $deadline) {
               usleep(200);
               $advance();
            }
            if ($settled !== true) {
               throw new RuntimeException("1.2: the handshake of the {$role} did not end.");
            }

            return [$Socket, $Raw, $Peer];
         };
         // ! Hand bytes to PHP's end, whose kernel then holds them
         $deliver = static function ($Raw, $Socket, string $bytes): void {
            $before = strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK));
            fwrite($Raw, $bytes);
            $deadline = hrtime(true) + 2_000_000_000;
            while (strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) < $before + strlen($bytes)) {
               if (hrtime(true) > $deadline) {
                  throw new RuntimeException('1.2: the bytes did not arrive.');
               }
               usleep(100);
            }
         };
         $read = static function ($Socket): array {
            $buffer = @fread($Socket, 65_536);
            $waits = $buffer === '' && TLS::probe($Socket, $buffer, 65_536);

            return [$buffer, $waits];
         };

         // ! Write until it tells: what the session waits for, how many writes and
         //   whether time that took
         $settle = static function ($Socket, string $data): array {
            $TLS = new TLS;
            $writes = 0;
            $started = hrtime(true);
            do {
               $written = (int) @fwrite($Socket, $data);
               $waited = $TLS->diagnose($Socket);
               $writes++;
            }
            while ($written === 0 && $waited === TLS::WRITE && hrtime(true) - $started < 2_000_000_000);

            return [$written, $waited, $writes >= TLS::ATTEMPTS, hrtime(true) - $started >= TLS::PATIENCE];
         };

         try {
            // @ Nothing, then a record in two parts
            [$Socket, $Raw, $Peer] = $connect();
            $Results[$role]['nothing'] = $read($Socket);
            $record = $Peer->seal('whole');
            $deliver($Raw, $Socket, substr($record, 0, 10));
            $Results[$role]['part of a record'] = $read($Socket);
            $deliver($Raw, $Socket, substr($record, 10));
            $Results[$role]['the rest'] = $read($Socket);

            // @ A record that arrives after the empty read, in two parts
            $buffer = @fread($Socket, 65_536);
            $record = $Peer->seal('late');
            $deliver($Raw, $Socket, substr($record, 0, 10));
            $Results[$role]['late part'] = [TLS::probe($Socket, $buffer, 65_536), $buffer];
            $buffer = @fread($Socket, 65_536);
            $deliver($Raw, $Socket, substr($record, 10));
            $waits = TLS::probe($Socket, $buffer, 65_536);
            $Results[$role]['late'] = [$buffer . @fread($Socket, 65_536), $waits];

            // @ Two key updates to answer on a full socket, which then has room
            Handmade::fill($Socket);
            $deliver($Raw, $Socket, $Peer->renew() . $Peer->renew() . $Peer->seal('behind'));
            $first = $read($Socket);
            $second = $read($Socket);
            $left = strlen((string) @stream_socket_recvfrom($Socket, 65_536, STREAM_PEEK)) > 0;
            $written = @fwrite($Socket, 'answer');
            $waited = new TLS()->diagnose($Socket);
            $Results[$role]['full'] = [$first, $second, $left, $written, $waited];
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               while ((string) @fread($Raw, 1_048_576) !== '');
               $last = $read($Socket);
               usleep(100);
            }
            while ($last[0] === '' && hrtime(true) < $deadline);
            $Results[$role]['room'] = $last;

            // @ A part of a key update, while a record of ours is on its way: the rest of
            //   that one waits for the rest of the update, also when the socket has room
            $data = str_repeat('x', 16_384);
            for ($write = 0; $write < 99 && @fwrite($Socket, $data) !== 0; $write++);
            [$head, $rest] = $Peer->halve();
            $deliver($Raw, $Socket, $head);
            $first = $read($Socket);
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               while ((string) @fread($Raw, 1_048_576) !== '');
               @fwrite($Socket, $data);
               usleep(1_000);
               $reads = null;
               $writes = [$Socket];
               $except = null;
            }
            while (@stream_select($reads, $writes, $except, 0) !== 1 && hrtime(true) < $deadline);
            [$written, $waited, $counted] = $settle($Socket, $data);
            $Results[$role]['part of a key update'] = [$first, $written, $waited, $counted];
            // ! A write that moved something starts the count over
            $TLS = new TLS;
            $verdicts = [];
            for ($write = 1; $write < 2 * TLS::ATTEMPTS - 1; $write++) {
               if ($write === TLS::ATTEMPTS) {
                  $TLS->clear();
               }
               @fwrite($Socket, $data);
               $verdicts[$TLS->diagnose($Socket)] = true;
            }
            $Results[$role]['cleared'] = array_keys($verdicts);
            $deliver($Raw, $Socket, $rest);
            $read($Socket);
            $deadline = hrtime(true) + 2_000_000_000;
            do {
               while ((string) @fread($Raw, 1_048_576) !== '');
               $written = @fwrite($Socket, $data);
            }
            while ($written === 0 && hrtime(true) < $deadline);
            $Results[$role]['the rest of it'] = $written;
            // ! The next write, of anything else, needs the socket to itself
            for ($pass = 0; $pass < 20; $pass++) {
               while ((string) @fread($Raw, 1_048_576) !== '');
               usleep(1_000);
            }

            // @ A fatal alert, and bytes behind it that no read will take
            $deliver($Raw, $Socket, $Peer->seal("\x02\x50", 21) . $Peer->seal('never'));
            [$buffer, $waits] = $read($Socket);
            $again = $read($Socket)[1];
            $Results[$role]['ended'] = [(string) $buffer, $waits, $again, ...$settle($Socket, 'answer')];
         }
         finally {
            foreach ($Streams as $Stream) {
               is_resource($Stream) && fclose($Stream);
            }
         }
      }

      // @ A try later: one, although it is asked for twice, and another one after it
      $Loop = new TCP_Client_CLI(TCP_Client_CLI::MODE_EMBEDDED)->Event;
      $TLS = new TLS;
      $tries = 0;
      $started = hrtime(true);
      $first = 0;
      $Retry = static function () use (&$Retry, &$tries, &$first, $TLS, $Loop): void {
         $first = $first === 0 ? hrtime(true) : $first;
         if (++$tries < 2) {
            $TLS->defer($Loop, $Retry);
         }
      };
      $TLS->defer($Loop, $Retry);
      $TLS->defer($Loop, $Retry);
      $Loop->defer((int) hrtime(true) + 200_000_000, static function () use ($Loop): void {
         $Loop->loop = false;
      });
      $Loop->loop();

      $exact = function_exists('stream_socket_get_crypto_status');
      yield new Assertion(description: 'A write that was given up on a guess is tried again, not at once')
         ->expect([$tries, $exact || ($first - $started >= TLS::PATIENCE)], Op::Identical, [$exact ? 0 : 2, true])
         ->assert();

      // @ A wait that ended by itself takes its try along, and the loop may be destroyed since
      $TLS = new TLS;
      $called = [];
      $TLS->defer($Loop, static function () use (&$called): void {
         $called[] = 'first';
      });
      $TLS->cancel($Loop);
      $Loop->destroy();
      $TLS->defer($Loop, static function () use (&$called, $Loop): void {
         $called[] = 'second';
         $Loop->loop = false;
      });
      $Loop->defer((int) hrtime(true) + 200_000_000, static function () use ($Loop): void {
         $Loop->loop = false;
      });
      $Loop->loop = true;
      $Loop->loop();
      yield new Assertion(description: 'A try that was given up leaves room for the next one')
         ->expect($called, Op::Identical, $exact ? [] : ['second'])
         ->assert();

      // @ How long each try waits: as long as nothing moved, within the limits
      if ($exact === false) {
         $Bare = new Bare($Loop);
         $waits = [];
         foreach (['no write yet' => [0, 0], 'a while' => [TLS::ATTEMPTS, 300_000_000], 'long' => [TLS::ATTEMPTS, 5_000_000_000]] as $case => [$attempts, $elapsed]) {
            $TLS = new TLS;
            $before = (int) hrtime(true);
            new ReflectionProperty(TLS::class, 'attempts')->setValue($TLS, $attempts);
            new ReflectionProperty(TLS::class, 'since')->setValue($TLS, $before - $elapsed);
            $TLS->defer($Bare, static function (): void {});
            $spent = (int) hrtime(true) - $before;
            $deadlines = $Bare->deadlines;
            $wait = end($deadlines) - $before;
            $expected = min(max($elapsed, TLS::PATIENCE), TLS::PAUSE);
            $waits[$case] = $wait >= $expected && $wait <= $expected + 2 * $spent;
            $TLS->cancel($Bare);
         }
         yield new Assertion(description: 'The waits grow with the time nothing moved, from the first one to the longest')
            ->expect($waits, Op::Identical, ['no write yet' => true, 'a while' => true, 'long' => true])
            ->assert();
      }

      // @ How the guess counts: the socket is all it asks, and no session is needed
      if ($exact === false) {
         [$Socket, $Peer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
         stream_set_blocking($Socket, false);
         stream_set_blocking($Peer, false);
         // ! The writes that moved nothing until it tells, that one included
         $count = static function (TLS $TLS, int $limit = 1_000_000) use ($Socket): array {
            $writes = 0;
            do {
               $waited = $TLS->diagnose($Socket);
               $writes++;
            }
            while ($waited === TLS::WRITE && $writes < $limit);

            return [$waited, $writes];
         };
         $results = [];

         $TLS = new TLS;
         $results['room'] = $count($TLS);
         $TLS->defer($Loop, static function () use ($Loop): void {
            $Loop->loop = false;
         });
         $Loop->loop = true;
         $Loop->loop();
         $results['room, later'] = $count($TLS);

         $TLS = new TLS;
         $count($TLS, TLS::ATTEMPTS - 1);
         while ((int) @fwrite($Socket, str_repeat('x', 65_536)) > 0);
         $TLS->diagnose($Socket);
         while ((string) fread($Peer, 1_048_576) !== '');
         $results['full, then room'] = $count($TLS);

         stream_socket_shutdown($Peer, STREAM_SHUT_WR);
         fread($Socket, 1);
         $started = hrtime(true);
         [$waited, $writes] = $count($TLS);
         $results['the peer ends its half'] = [$waited, $writes >= TLS::ATTEMPTS, hrtime(true) - $started >= TLS::PATIENCE];
         fclose($Socket);
         fclose($Peer);

         yield new Assertion(description: 'A guess counts writes in a row, and starts over with a full socket and with the end of the peer')
            ->expect($results, Op::Identical, [
               'room' => [TLS::READ, TLS::ATTEMPTS],
               'room, later' => [TLS::READ, TLS::RETRIES],
               'full, then room' => [TLS::READ, TLS::ATTEMPTS],
               'the peer ends its half' => [TLS::NONE, true, true],
            ])
            ->assert();
      }
      $Loop->destroy();

      foreach ($Results as $role => $Result) {
         yield new Assertion(description: "A {$role} session waits to write only for the answer a full socket does not take, and loses no byte")
            ->expect($Result, Op::Identical, [
               'nothing' => ['', false],
               'part of a record' => ['', false],
               'the rest' => ['whole', false],
               'late part' => [false, ''],
               'late' => ['late', false],
               'full' => [['', true], ['', true], true, 0, TLS::WRITE],
               'room' => ['behind', false],
               'part of a key update' => [['', false], 0, TLS::READ, $exact === false],
               'cleared' => [$exact ? TLS::READ : TLS::WRITE],
               'the rest of it' => 16_384,
               'ended' => ['', false, false, 0, TLS::NONE, $exact === false, $exact === false],
            ])
            ->assert();
      }
   })
);
