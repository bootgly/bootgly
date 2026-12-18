<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\ABI\Resources\Storage;


use const INF;
use const NAN;
use const STREAM_CLIENT_ASYNC_CONNECT;
use const STREAM_CLIENT_CONNECT;
use const STREAM_SERVER_BIND;
use const STREAM_SERVER_LISTEN;
use const T_COMMENT;
use const T_DOC_COMMENT;
use const T_WHITESPACE;
use function array_column;
use function array_count_values;
use function assert;
use function fake_skip;
use function fclose;
use function file_get_contents;
use function fopen;
use function in_array;
use function is_array;
use function microtime;
use function source;
use function str_contains;
use function str_repeat;
use function stream_context_create;
use function stream_socket_client;
use function stream_socket_get_name;
use function stream_socket_server;
use function token_get_all;
use function usleep;
use function wipe;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionClassConstant;

use Bootgly\ABI\Resources\Storage\Drivers\S3;
use Bootgly\ABI\Resources\Storage\Drivers\S3\Failure\Kinds;
use Bootgly\ABI\Resources\Storage\tests\fixtures\S3 as Fake;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;


require_once __DIR__ . '/disk.php';
require_once __DIR__ . '/fixtures/S3.php';


/**
 * The `timeout` disk option — the seconds the disk waits to connect and for each read or write
 * of a socket — against the local fake: it is refused by name when it is not a number of
 * seconds from 0.001 to 2147483647, it bounds a connection, a plain request and the multipart
 * pump, a fraction of a second counts, and the answer of a `CompleteMultipartUpload` or a
 * `CopyObject` waits at least 120 s whatever it says (the store answers once its work is done),
 * while its connection waits the timeout.
 */
return new Test(
   description: 'Storage(S3) fake: the timeout option bounds every wait, and a completion waits at least 120 s',
   skip: fake_skip(),
   test: function () {
      $base = Temporaries::reserve('storage-s3-timeout');
      $Fake = Fake::start($base);

      try {
         // # A wait that is not a number of seconds above 0 is refused by name
         $refused = [];
         foreach ([0, 0.0, -1, 1e-7, 0.0005, INF, NAN, '120', true, 2_147_483_648] as $timeout) {
            try {
               new S3('', $Fake->configure(['timeout' => $timeout]));
               $refused[] = false;
            }
            catch (InvalidArgumentException $Exception) {
               $refused[] = $Exception->getMessage() === "S3 disk: the 'timeout' option is a number of seconds from 0.001 to 2147483647.";
            }
         }
         yield assert(
            assertion: $refused === [true, true, true, true, true, true, true, true, true, true],
            description: 'a timeout of 0, under a millisecond, negative, infinite or NaN, a string, a bool or past 2^31 - 1 seconds is refused by name'
         );
         $accepted = [];
         foreach ([0.001, 2_147_483_647, 30] as $timeout) {
            try {
               new S3('', $Fake->configure(['timeout' => $timeout]));
               $accepted[] = true;
            }
            catch (InvalidArgumentException) {
               $accepted[] = false;
            }
         }
         yield assert(
            assertion: $accepted === [true, true, true]
               && (new ReflectionClassConstant(S3::class, 'COMPLETION'))->getValue() === 120,
            description: 'a timeout of 0.001 and of 2^31 - 1 seconds is taken, and the floor of a completion is 120 s'
         );

         // # The answer of a floored request waits the longer of the timeout and the floor: a
         //   timeout past 120 s cannot be waited out here, so the source is pinned (tokens, no
         //   whitespace or comments)
         $code = '';
         foreach (token_get_all((string) file_get_contents((string) (new ReflectionClass(S3::class))->getFileName())) as $Token) {
            if (is_array($Token) && in_array($Token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
               continue;
            }
            $code .= is_array($Token) ? $Token[1] : $Token;
         }
         yield assert(
            assertion: str_contains($code, '$wait=max($this->timeout,$this->floor);stream_set_timeout($socket,(int)$wait,(int)(fmod($wait,1)*1_000_000));'),
            description: 'each read or write of a socket waits max(timeout, floor): a timeout above 120 s is kept on a completion or a copy'
         );

         // # A connection: a listener whose accept queue is full never accepts it
         $Listener = stream_socket_server(
            'tcp://127.0.0.1:0',
            $errno,
            $error,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            stream_context_create(['socket' => ['backlog' => 0]])
         );
         $Queue = [];
         $connected = null;
         $took = 0.0;
         $copied = null;
         $copying = 0.0;
         if ($Listener !== false) {
            $address = (string) stream_socket_get_name($Listener, false);
            // @@ Fill the accept queue (nothing accepts)
            for ($i = 0; $i < 8; $i++) {
               $Queue[] = @stream_socket_client("tcp://{$address}", $errno, $error, 0.2, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            }
            usleep(100_000);
            $S3 = new S3('', $Fake->configure(['endpoint' => "http://{$address}", 'timeout' => 0.15]));
            $started = microtime(true);
            $connected = $S3->check('a.txt');
            $took = microtime(true) - $started;
            $Failure = $S3->Failure;
            // ! The floor of a copy is its answer's: its connection waits the timeout
            $started = microtime(true);
            $copied = $S3->copy('a.txt', 'b.txt');
            $copying = microtime(true) - $started;
            foreach ($Queue as $Socket) {
               if ($Socket !== false) {
                  fclose($Socket);
               }
            }
            fclose($Listener);
         }
         yield assert(
            assertion: $connected === false
               && $Failure?->status === 0
               && $Failure->kind === Kinds::Transport
               && $took >= 0.12
               && $took < 5.0,
            description: 'a connection waits the timeout (0.15 s), not 30 s: a listener that never accepts fails it as Transport'
         );
         yield assert(
            assertion: $copied === false
               && $S3->Failure?->kind === Kinds::Transport
               && $copying >= 0.12
               && $copying < 5.0,
            description: 'the connection of a copy waits the timeout (0.15 s), not the 120 s floor of its answer'
         );

         // # A plain request: an answer held back past the wait fails it as Transport
         $Fake->seed('a.txt', 'alpha');
         $S3 = new S3('', $Fake->configure(['timeout' => 0.15]));
         $Fake->delay('GetObject', 0.45);
         $Sink = fopen('php://memory', 'r+');
         $started = microtime(true);
         $read = $S3->read('a.txt', $Sink);
         $took = microtime(true) - $started;
         yield assert(
            assertion: $read === false
               && $S3->Failure?->status === 0
               && $S3->Failure->kind === Kinds::Transport
               && $took < 5.0,
            description: 'a read waits the timeout (0.15 s), not 30 s: an answer held back 0.45 s fails it as Transport'
         );

         // # A fraction of a second counts: 1.5 s outwaits an answer held back 1.15 s
         $S3 = new S3('', $Fake->configure(['timeout' => 1.5]));
         $Fake->delay('GetObject', 1.15);
         $Sink = fopen('php://memory', 'r+');
         yield assert(
            assertion: $S3->read('a.txt', $Sink) === true && $S3->Failure === null,
            description: 'a fractional timeout keeps its fraction (1.5 s outwaits an answer held back 1.15 s)'
         );

         // # The multipart pump waits the timeout for its parts
         // ! 16 MiB part transfers take ~100 ms locally (more under Xdebug/overlayfs):
         //   use 0.45 s timeout with 0.90 s delay for >4x headroom above normal RTT.
         $S3 = new S3('', $Fake->configure(['timeout' => 0.45]));
         $part = 16 * 1024 * 1024;
         $Fake->delay('UploadPart', 0.90);
         $started = microtime(true);
         $written = $S3->write('big/slow-part.bin', source(str_repeat('p', $part + 5)));
         $took = microtime(true) - $started;
         yield assert(
            assertion: $written === false
               && $S3->error === 'S3 multipart: socket timeout'
               && $S3->Failure?->kind === Kinds::Transport
               && $took < 5.0,
            description: 'a multipart write waits the timeout (0.45 s) for a part: a part answered 0.90 s later fails it as Transport'
         );

         // # A fraction of a second counts in the multipart pump too
         $S3 = new S3('', $Fake->configure(['timeout' => 1.5]));
         $Fake->delay('UploadPart', 1.15);
         yield assert(
            assertion: $S3->write('big/fraction.bin', source(str_repeat('f', $part + 5))) === true
               && $S3->Failure === null,
            description: 'the multipart pump keeps the fraction (1.5 s outwaits a part answered 1.15 s later)'
         );
         $S3 = new S3('', $Fake->configure(['timeout' => 0.45]));

         // # The completion waits at least 120 s, whatever the timeout says
         $Fake->delay('CompleteMultipartUpload', 0.75);
         $written = $S3->write('big/slow-join.bin', source(str_repeat('j', $part + 5)));
         yield assert(
            assertion: $written === true
               && $S3->Failure === null
               && $Fake->fetch('big/slow-join.bin') !== null,
            description: 'a multipart write outwaits a completion answered 0.75 s later on a 0.45 s timeout'
         );

         $S3 = new S3('', $Fake->configure(['timeout' => 0.15]));
         $id = $S3->Uploads->create('big/handle.bin');
         $ETag = $id === false ? false : $S3->Uploads->put('big/handle.bin', $id, 1, 'only part');
         $Fake->delay('CompleteMultipartUpload', 0.35);
         $completed = $id !== false && $ETag !== false
            && $S3->Uploads->complete('big/handle.bin', $id, [1 => ['etag' => $ETag]]);
         yield assert(
            assertion: $completed === true
               && $S3->Failure === null
               && $Fake->fetch('big/handle.bin') === 'only part',
            description: '$Uploads->complete() outwaits a completion answered 0.35 s later on a 0.15 s timeout'
         );

         // # A server-side copy waits at least 120 s too: the store copies before it answers
         $Fake->delay('CopyObject', 0.35);
         $copied = $S3->copy('a.txt', 'b.txt');
         $Fake->delay('CopyObject', 0.35);
         $moved = $S3->move('b.txt', 'c.txt');
         yield assert(
            assertion: $copied === true
               && $moved === true
               && $Fake->fetch('b.txt') === null
               && $Fake->fetch('c.txt') === 'alpha',
            description: 'copy() and move() outwait a copy answered 0.35 s later on a 0.15 s timeout'
         );

         // # The floor is the completion's alone: the request after it waits the timeout again
         $Fake->delay('GetObject', 0.45);
         $Sink = fopen('php://memory', 'r+');
         yield assert(
            assertion: $S3->read('a.txt', $Sink) === false
               && $S3->Failure?->kind === Kinds::Transport
               && array_count_values(array_column($Fake->log(), 'operation'))['CompleteMultipartUpload'] === 3,
            description: 'after a completion, a read waits the timeout (0.15 s) again'
         );
      }
      finally {
         $Fake->stop();
         wipe($base);
      }
   }
);
