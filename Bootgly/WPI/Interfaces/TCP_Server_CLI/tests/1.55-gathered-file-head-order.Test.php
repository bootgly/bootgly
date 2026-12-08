<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Interfaces\TCP_Server_CLI;


use function assert;
use function fclose;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_array;
use function is_dir;
use function is_file;
use function json_encode;
use function realpath;
use function rewind;
use function rmdir;
use function stat;
use function str_repeat;
use function unlink;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\ACI\Tests\Temporaries;
use Bootgly\WPI\Interfaces\TCP_Server_CLI as TCPServer;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Responder;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Wire;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\tests\Workbench;


require_once __DIR__ . '/Workbench.php';


/**
 * Gathered write — a file response's head keeps its file: the responses
 * held before it leave in front of the head, never between the head and the
 * file bytes it frames.
 *
 * The second response of a pipelined read is a file response — its head
 * returned by the encoder, its file installed on the transport's upload
 * queue as the HTTP encoder installs it — while the first is held:
 *
 * - a socket with room: the wire is the first response, the head, the file
 *   bytes, then the third response;
 * - a socket that refuses the first write: the same wire once it drains;
 * - the transport's own `upload()`, called by the second encode: the held
 *   response leaves before the file bytes it writes;
 * - a file response the ordered writer refuses to admit (its reservation
 *   past the connection's ceiling): the connection aborts, and the held
 *   response still leaves, as on any close.
 */
return new Test(
   description: 'TCP_Server_CLI: responses held before a file response leave in front of its head',
   test: function () {
      $Bench = new Workbench;
      $show = static fn (mixed $value): string => (string) json_encode($value);

      $directory = Temporaries::reserve('tcp-gathered-file-head');
      $path = "{$directory}/body.bin";
      file_put_contents($path, 'FILEBYTES');
      $file = realpath($path);
      $state = stat($path);
      if ($file === false || is_array($state) === false) {
         throw new RuntimeException('1.55 could not prepare its file.');
      }
      // ! The queue record the HTTP encoder installs for a whole-file response
      $record = [
         'file' => $file,
         'identity' => [
            'device' => $state['dev'],
            'inode' => $state['ino'],
            'mode' => $state['mode'],
            'size' => $state['size'],
            'modified' => $state['mtime'],
            'changed' => $state['ctime'],
         ],
         'parts' => [['offset' => 0, 'length' => $state['size']]],
         'pads' => [],
         'close' => false,
      ];

      /**
       * Read three pipelined requests over a socket that accepts the writes
       * as `$script` says, the second response a file response.
       *
       * @param array<int,null|int> $script
       */
      $read = static function (array $script) use ($Bench, $record): string {
         $Connection = $Bench->connect('REQ1REQ2REQ3', $script);
         $Socket = $Connection->Socket;
         Responder::$Hooks[2] = static function (Packages $Package) use ($record): string {
            // ! As the HTTP encoder does: the first file response of an idle
            //   writer owns the active queue, a later one is staged
            if (
               $Package->pendingBuffer === ''
               && $Package->uploading === []
               && $Package->pendingResponses === []
               && $Package->stagedUploading === []
               && $Package->uploadAwaiting === false
            ) {
               $Package->uploading = [$record];
               $Package->uploadAwaiting = true;
            }
            else {
               $Package->stagedUploading = [$record];
            }

            return 'H2';
         };

         // @
         $Connection->reading($Socket);
         // @ The event loop signals the socket writable, if it stalled
         if ($Connection->pendingBuffer !== '') {
            $Connection->writing($Socket);
         }

         // :
         return Wire::$written;
      };

      try {
         // # A socket with room
         $whole = $read([]);

         yield assert(
            assertion: $whole === 'R1H2FILEBYTESR3',
            description: "a socket with room: the held response, the head, its file, the next response (got: {$show($whole)})"
         );

         // # A socket that refuses the first write
         $stalled = $read([0]);

         yield assert(
            assertion: $stalled === 'R1H2FILEBYTESR3',
            description: "a stalled socket: the same order once it drains (got: {$show($stalled)})"
         );

         // # The transport's own upload()
         $Connection = $Bench->connect('REQ1REQ2REQ3');
         $Socket = $Connection->Socket;
         Responder::$Hooks[2] = static function (Packages $Package): string {
            $Handler = fopen('php://memory', 'w+');
            if ($Handler === false) {
               throw new RuntimeException('1.55 could not open its upload handle.');
            }
            fwrite($Handler, 'FILEBYTES');
            rewind($Handler);
            $Target = $Package->Connection->Socket;

            try {
               $Package->upload($Target, $Handler, 1024, 9);
            }
            finally {
               fclose($Handler);
            }

            return 'H2';
         };
         $Connection->reading($Socket);

         yield assert(
            assertion: Wire::$written === 'R1FILEBYTESH2R3',
            description: "upload(): the held response leaves before the file bytes (got: {$show(Wire::$written)})"
         );

         // # A file response the ordered writer refuses to admit
         $ceiling = TCPServer::$maxPendingBytes;
         try {
            TCPServer::$maxPendingBytes = Buffers::weigh(2);
            $Connection = $Bench->connect('REQ1REQ2REQ3');
            $Socket = $Connection->Socket;
            Responder::$Hooks[2] = static function (Packages $Package) use ($record): string {
               $Package->uploading = [['pads' => [['prepend' => str_repeat('-', 64), 'append' => '']]] + $record];
               $Package->uploadAwaiting = true;

               return 'H2';
            };
            $Connection->reading($Socket);
            $refused = [Wire::$written, $Connection->status === Connections::STATUS_CLOSED];
         }
         finally {
            TCPServer::$maxPendingBytes = $ceiling;
         }

         yield assert(
            assertion: $refused === ['R1', true],
            description: "a refused admission: the connection aborts, and the held response still leaves (got: {$show($refused)})"
         );
      }
      finally {
         $Bench->restore();

         if (is_file($path)) {
            unlink($path);
         }
         if (is_dir($directory)) {
            rmdir($directory);
         }
      }
   }
);
