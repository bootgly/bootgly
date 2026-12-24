<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Tests\Unit;


use const PHP_INT_MAX;
use const SIG_IGN;
use const SIGALRM;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;
use const UPLOAD_ERR_CANT_WRITE;
use function array_fill;
use function array_fill_keys;
use function array_filter;
use function array_map;
use function count;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getmypid;
use function hrtime;
use function implode;
use function intdiv;
use function is_file;
use function is_resource;
use function json_encode;
use function max;
use function mkdir;
use function ord;
use function pack;
use function pcntl_alarm;
use function pcntl_signal;
use function pcntl_signal_get_handler;
use function rmdir;
use function str_repeat;
use function str_split;
use function stream_get_contents;
use function stream_set_blocking;
use function stream_socket_pair;
use function strlen;
use function substr;
use function sys_get_temp_dir;
use function unlink;
use function unpack;
use Generator;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Throwable;

use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Bodies;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_Downloading\Downloads;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Decoders\Decoder_HTTP2;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request\Frame as RequestFrame;


/**
 * What a `multipart/form-data` stream costs while it is open, on a real decoder over a socket pair:
 * its octets gathered into batches, no descriptor kept between them, the ceilings of the
 * connection and of the request, and a deadline of its own.
 */
return new Test(
   description: 'An HTTP/2 form stream gathers its octets, keeps no descriptor, and obeys the ceilings and the deadline',
   test: new Assertions(Case: function (): Generator {
      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $OldRequest = isSet(HTTP_Server_CLI::$Request) ? HTTP_Server_CLI::$Request : null;
      $oldWorker = Bodies::$maxWorkerBodySize;
      $oldFile = Request::$maxFileSize;
      $oldBody = Request::$maxBodySize;
      $oldConnection = Decoder_HTTP2::$maxConnectionBodySize;
      $oldWall = Decoder_HTTP2::$maxRequestWallTime;
      $oldStreams = Decoder_HTTP2::$streams;
      $oldIdle = TCP_Server_CLI::$connectionIdleTimeout;
      // ! The timers of the connections arm an alarm this process may not handle
      $oldAlarm = pcntl_alarm(0);
      $OldHandler = pcntl_signal_get_handler(SIGALRM);
      pcntl_signal(SIGALRM, SIG_IGN);
      TCP_Server_CLI::$connectionIdleTimeout = 0;

      $directory = sys_get_temp_dir() . '/bootgly-1.161-' . getmypid();
      // ! The retained-byte ledger is worker-wide, shared with every later suite of this process
      $entered = TCP_Server_CLI::$pendingBytes;
      $Sockets = [];
      /** @var array<int,Connection> $Connections */
      $Connections = [];
      $port = 55900;
      /** @return array{0: Decoder_HTTP2, 1: Connection} */
      $Connect = static function () use (&$Sockets, &$Connections, &$port): array {
         $Pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
         if ($Pair === false) {
            throw new RuntimeException('stream_socket_pair failed');
         }
         stream_set_blocking($Pair[0], false);
         stream_set_blocking($Pair[1], false);
         $Sockets[] = $Pair[1];
         $Connections[] = $Connection = new Connection($Pair[0], '127.0.0.1', ++$port);
         $Decoder = new Decoder_HTTP2;
         $wire = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0);
         $Decoder->decode($Connection, $wire, strlen($wire));

         return [$Decoder, $Connection];
      };
      $Head = static fn (int $stream, null|int $length = null, string $type = 'multipart/form-data; boundary=XB'): string => Frame::pack(
         HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $stream, HPACK::encode([
            [':method', 'POST'],
            [':scheme', 'http'],
            [':path', '/form'],
            [':authority', 'localhost'],
            ['content-type', $type],
            ...($length === null ? [] : [['content-length', (string) $length]]),
         ])
      );
      /** Feeds a body frame by frame; the last state. */
      $Feed = static function (Decoder_HTTP2 $Decoder, Connection $Connection, int $stream, string $bytes, int $slice, bool $end = false): States {
         $State = States::Incomplete;
         $parts = str_split($bytes, $slice);
         foreach ($parts as $index => $part) {
            $frame = Frame::pack(
               HTTP2::FRAME_DATA, $end && isSet($parts[$index + 1]) === false ? HTTP2::FLAG_END_STREAM : 0, $stream, $part
            );
            $State = $Decoder->decode($Connection, $frame, strlen($frame));
         }

         return $State;
      };
      /** The answers in what the decoder wrote or still holds: each `:status`, `RST <code>` and `GOAWAY <code>`. */
      $Status = static function (Decoder_HTTP2 $Decoder, int $socket) use (&$Sockets): string {
         $wire = stream_get_contents($Sockets[$socket]) . $Decoder->outbox;
         $answers = [];
         while (strlen($wire) >= 9) {
            $size = unpack('N', "\0" . substr($wire, 0, 3))[1];
            $payload = substr($wire, 9, $size);
            if (ord($wire[3]) === HTTP2::FRAME_HEADERS) {
               $answers[] = (new HPACK)->decode($payload, PHP_INT_MAX)[0][1] ?? '';
            }
            if (ord($wire[3]) === HTTP2::FRAME_RST_STREAM) {
               $answers[] = 'RST ' . unpack('N', $payload)[1];
            }
            if (ord($wire[3]) === HTTP2::FRAME_GOAWAY) {
               $answers[] = 'GOAWAY ' . unpack('N', $payload, 4)[1];
            }
            $wire = substr($wire, 9 + $size);
         }

         return implode(' ', $answers);
      };
      $part = "--XB\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.bin\"\r\n\r\n";
      $Handler = new ReflectionProperty(Decoder_Downloading::class, 'fileHandler');
      $Files = new ReflectionProperty(Decoder_Downloading::class, 'files');
      $Aborts = new ReflectionProperty(Decoder_HTTP2::class, 'incompleteAborts');

      $boundaries = array_map(RequestFrame::delimit(...), [
         'multipart/form-data; boundary=XB',
         'multipart/form-data; boundary="XB"',
         'multipart/form-data; boundary=' . str_repeat('b', 70),
         'multipart/form-data; boundary=' . str_repeat('b', 71),
         'multipart/form-data; boundary=X{B',
         'multipart/form-data; boundary=""',
         'multipart/form-data',
      ]);
      yield new Assertion(
         description: 'The boundary is read bare or quoted, and refused when it is missing, too long or malformed',
         fallback: json_encode($boundaries)
      )
         ->expect($boundaries)
         ->to->be(['--XB', '--XB', '--' . str_repeat('b', 70), '', '', '', ''])
         ->assert();

      try {
         $WPI->Server = (new ReflectionClass(HTTP_Server_CLI::class))->newInstanceWithoutConstructor();
         // ! The shared counter of upload octets: without one no octet is written
         mkdir($directory, 0o700);
         Downloads::init("{$directory}/counter");

         // # Gathered, then written, the file closed in between
         [$Decoder, $Connection] = $Connect();
         $head = $Head(1);
         $Decoder->decode($Connection, $head, strlen($head));
         $Stream = $Decoder->Streams[1];
         $Downloading = $Stream->Downloading;
         $body = $part . str_repeat('0123456789abcdef', 8_192);
         $Feed($Decoder, $Connection, 1, substr($body, 0, 65_000), 100);
         $gathered = [strlen($Stream->body), $Decoder->Bodies->retained, $Files->getValue($Downloading) === []];
         $Feed($Decoder, $Connection, 1, substr($body, 65_000, 600), 100);
         $file = $Files->getValue($Downloading)[0]['tmp_name'] ?? '';
         $written = [strlen($Stream->body), $Decoder->Bodies->retained, $Handler->getValue($Downloading), is_file($file)];
         yield new Assertion(
            description: 'Small frames are gathered up to 64 KiB, charged to the connection, then handed over at once, and the file is closed',
            fallback: json_encode([$gathered, $written])
         )
            ->expect([$gathered, $written])
            ->to->be([[65_000, 65_000, true], [0, 0, null, true]])
            ->assert();

         // # Opened again where it stopped
         $rest = substr($body, 65_600) . "\r\n--XB--\r\n";
         $State = $Feed($Decoder, $Connection, 1, $rest, 16_384, true);
         $Request = HTTP_Server_CLI::$Request;
         $got = $Request->files['file'] ?? [];
         $same = @file_get_contents($got['tmp_name'] ?? '') === substr($body, strlen($part));
         $length = $Request->Body->length;
         $Request->clean();
         yield new Assertion(
            description: 'The file goes on where it stopped, and the Request owns it whole',
            fallback: json_encode([$State->name, $got, $same, $length])
         )
            ->expect([$State, $got['error'] ?? null, $same, $length, is_file($file), $Stream->Downloading])
            ->to->be([States::Complete, 0, true, strlen($body) + 10, false, null])
            ->assert();

         // # A file that went away, or was cut, meanwhile is an error of that file, never a shorter file
         $errors = [];
         foreach ([3 => unlink(...), 5 => static fn (string $path): false|int => file_put_contents($path, 'cut')] as $stream => $Spoil) {
            $head = $Head($stream);
            $Decoder->decode($Connection, $head, strlen($head));
            $Feed($Decoder, $Connection, $stream, substr($body, 0, 65_600), 16_000);
            $Spoil($Files->getValue($Decoder->Streams[$stream]->Downloading)[0]['tmp_name']);
            $State = $Feed($Decoder, $Connection, $stream, $rest, 16_384, true);
            $errors[] = [$State->name, HTTP_Server_CLI::$Request->files['file']['error'] ?? null];
            HTTP_Server_CLI::$Request->clean();
         }
         yield new Assertion(
            description: 'A file that is gone or cut when its next bytes come reaches the handler as not written, and a form that ended counts no more',
            fallback: json_encode($errors)
         )
            ->expect([$errors, $Decoder->Bodies->retained, $Decoder->Bodies->parsed])
            ->to->be([[['Complete', UPLOAD_ERR_CANT_WRITE], ['Complete', UPLOAD_ERR_CANT_WRITE]], 0, 0])
            ->assert();
         $Decoder->disconnect();

         // # A stream that ends early takes its file with it, even while something still holds the parser
         [$Decoder, $Connection] = $Connect();
         $head = $Head(1);
         $Decoder->decode($Connection, $head, strlen($head));
         $Feed($Decoder, $Connection, 1, substr($body, 0, 65_600), 16_000);
         $Downloading = $Decoder->Streams[1]->Downloading;
         $file = $Files->getValue($Downloading)[0]['tmp_name'];
         $held = is_file($file);
         $reset = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, 1, pack('N', 8));
         $Decoder->decode($Connection, $reset, strlen($reset));
         yield new Assertion(
            description: 'The file of a stream that is reset goes away at once',
            fallback: json_encode([$held, is_file($file)])
         )
            ->expect([$held, is_file($file)])
            ->to->be([true, false])
            ->assert();
         $Decoder->disconnect();

         // # A form that ends when the peer is already gone: the answer to its PING cannot be written
         $gone = [];
         $trailer = HPACK::encode([['x-sum', '1']]);
         $end = "\r\n--XB--\r\n";
         foreach ([
            'data' => Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $end),
            'trailers' => Frame::pack(HTTP2::FRAME_DATA, 0, 1, $end)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, $trailer),
            'trailers in two frames' => Frame::pack(HTTP2::FRAME_DATA, 0, 1, $end)
               . Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_STREAM, 1, substr($trailer, 0, 2))
               . Frame::pack(HTTP2::FRAME_CONTINUATION, HTTP2::FLAG_END_HEADERS, 1, substr($trailer, 2)),
         ] as $name => $last) {
            foreach (['alive', 'gone'] as $peer) {
               [$Decoder, $Connection] = $Connect();
               $head = $Head(1);
               $Decoder->decode($Connection, $head, strlen($head));
               $Feed($Decoder, $Connection, 1, substr($body, 0, 65_600), 16_000);
               $file = $Files->getValue($Decoder->Streams[1]->Downloading)[0]['tmp_name'];
               $peer === 'gone' && fclose($Sockets[count($Sockets) - 1]);
               $wire = Frame::pack(HTTP2::FRAME_PING, 0, 0, 'multipar') . $last;
               $State = $Decoder->decode($Connection, $wire, strlen($wire));
               $gone["{$name}, {$peer}"] = [$State->name, is_file($file)];
               $peer === 'alive' && HTTP_Server_CLI::$Request->clean();
               $Decoder->disconnect();
            }
         }
         yield new Assertion(
            description: 'The file of a form that no handler will get goes away with the lost connection, however the form ends',
            fallback: json_encode($gone)
         )
            ->expect($gone)
            ->to->be([
               'data, alive' => ['Complete', true],
               'data, gone' => ['Rejected', false],
               'trailers, alive' => ['Complete', true],
               'trailers, gone' => ['Rejected', false],
               'trailers in two frames, alive' => ['Complete', true],
               'trailers in two frames, gone' => ['Rejected', false],
            ])
            ->assert();

         // # What only the parser refuses, answered by the stream with the status of HTTP/1.1. One at
         //   the end of the stream also counts among the aborts that close an abusive connection
         $statuses = [];
         $small = "{$part}x\r\n";
         $text = "--XB\r\nContent-Disposition: form-data; name=\"text\"\r\n\r\n" . str_repeat('t', 40_000) . "\r\n";
         foreach (['one name twice' => $small . $small, 'past the deadline' => $small, 'past the budget' => $text . $text, 'past it at the end' => $text] as $name => $parts) {
            [$Decoder, $Connection] = $Connect();
            $head = $Head(1);
            $Decoder->decode($Connection, $head, strlen($head));
            $Stream = $Decoder->Streams[1];
            if ($name === 'past the deadline') {
               (new ReflectionProperty(Decoder_Downloading::class, 'decoded'))->setValue($Stream->Downloading, 1);
            }
            if ($name === 'past the budget') {
               Bodies::$maxWorkerBodySize = 90_000;
            }
            // ! The text fits while it is received, not once more to be parsed
            if ($name === 'past it at the end') {
               Bodies::$maxWorkerBodySize = 70_000;
            }
            $State = $Feed($Decoder, $Connection, 1, "{$parts}--XB--\r\n", 16_000, true);
            Bodies::$maxWorkerBodySize = $oldWorker;
            $statuses[$name] = [$State->name, $Status($Decoder, count($Sockets) - 1), isSet($Decoder->Streams[1]), $Aborts->getValue($Decoder) >= 2];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'A refusal of the parser reaches the client with its own status, and only that stream ends',
            fallback: json_encode($statuses)
         )
            ->expect($statuses)
            ->to->be([
               'one name twice' => ['Incomplete', '400', false, true],
               'past the deadline' => ['Incomplete', '408', false, true],
               'past the budget' => ['Incomplete', '503 RST 0', false, true],
               'past it at the end' => ['Incomplete', '503', false, true],
            ])
            ->assert();

         // # The ceilings
         // ! maxFileSize bounds the whole form, declared or not; maxBodySize does not
         Request::$maxBodySize = 1_000;
         Request::$maxFileSize = 100_000;
         $statuses = [];
         foreach ([
            'under' => [null, 99_000],
            'over, not declared' => [null, 101_000],
            'over, declared' => [100_001, 0],
            'under, declared' => [100_000, 99_000],
            'all of it' => [null, 100_000],
         ] as $name => [$declared, $sent]) {
            [$Decoder, $Connection] = $Connect();
            $head = $Head(1, $declared);
            $Decoder->decode($Connection, $head, strlen($head));
            $sent > 0 && $Feed($Decoder, $Connection, 1, substr($body, 0, $sent), 9_000);
            $statuses[$name] = $Status($Decoder, count($Sockets) - 1);
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'maxFileSize bounds a form as a whole, declared or counted, and maxBodySize does not',
            fallback: json_encode($statuses)
         )
            ->expect($statuses)
            ->to->be(['under' => '', 'over, not declared' => '413 RST 0', 'over, declared' => '413 RST 0', 'under, declared' => '', 'all of it' => ''])
            ->assert();
         // ! The third identical head is answered from the memo of the decoder
         [$Decoder, $Connection] = $Connect();
         $open = [];
         foreach ([1, 3, 5, 7] as $stream) {
            $head = $Head($stream, 99_000);
            $Decoder->decode($Connection, $head, strlen($head));
            $open[] = isSet($Decoder->Streams[$stream]->Downloading);
         }
         Request::$maxFileSize = 98_000;
         $head = $Head(9, 99_000);
         $Decoder->decode($Connection, $head, strlen($head));
         $open[] = isSet($Decoder->Streams[9]);
         // ! Also when any other body of that size would fit
         Request::$maxBodySize = 200_000;
         $head = $Head(11, 99_000);
         $Decoder->decode($Connection, $head, strlen($head));
         $open[] = isSet($Decoder->Streams[11]);
         $open[] = $Status($Decoder, count($Sockets) - 1);
         $Decoder->disconnect();
         foreach (['multipart/form-data; boundary=XB', 'text/plain'] as $type) {
            [$Decoder, $Connection] = $Connect();
            $head = $Head(1, 99_000, $type);
            $Decoder->decode($Connection, $head, strlen($head));
            $open[] = isSet($Decoder->Streams[1]);
            $open[] = $Status($Decoder, count($Sockets) - 1);
            if ($type === 'text/plain') {
               foreach ([3, 5, 7] as $stream) {
                  $head = $Head($stream, 99_000, $type);
                  $Decoder->decode($Connection, $head, strlen($head));
               }
               $open[] = isSet($Decoder->Streams[3], $Decoder->Streams[5], $Decoder->Streams[7]);
            }
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'A form declared over maxFileSize is refused at its head, seen before or not, under maxBodySize too',
            fallback: json_encode($open)
         )
            ->expect($open)
            ->to->be([true, true, true, true, false, false, '413 RST 0 413 RST 0', false, '413 RST 0', true, '', true])
            ->assert();
         Request::$maxBodySize = $oldBody;
         Request::$maxFileSize = $oldFile;

         // ! What the forms of one connection hold in memory, its raw bodies with it, stays within
         //   three times its ceiling: values, names and file records, at the price the worker is charged
         Decoder_HTTP2::$maxConnectionBodySize = 300_000;
         $open = static fn (string $name): string => "--XB\r\nContent-Disposition: form-data; name=\"{$name}\"";
         $loads = [
            'values' => ['multipart/form-data; boundary=XB', $open('text') . "\r\n\r\n" . str_repeat('t', 140_000)],
            'names' => ['multipart/form-data; boundary=XB', str_repeat($open(str_repeat('n', 4_000)) . "\r\n\r\n\r\n", 40)],
            'files' => ['multipart/form-data; boundary=XB', str_repeat('p', 60_000) . "\r\n" . str_repeat($open('file') . "; filename=\"\"\r\n\r\n\r\n", 100)],
            'more files' => ['multipart/form-data; boundary=XB', str_repeat('p', 50_000) . "\r\n" . str_repeat($open('file') . "; filename=\"\"\r\n\r\n\r\n", 430)],
            'raw' => ['text/plain', str_repeat('r', 140_000)],
         ];
         $kinds = [
            'values' => ['values', 'values', 'values', 'values', 'values', 'values'],
            'names' => ['names', 'names', 'names', 'names', 'names', 'names'],
            'files' => ['files', 'files', 'files', 'files', 'files', 'files'],
            'raw, then values' => ['raw', 'values', 'values', 'values', 'values', 'values'],
            'raw, then files' => ['raw', 'more files'],
            'files alone' => ['more files'],
            'files, then raw' => ['more files', 'raw'],
         ];
         $ceiling = [];
         foreach ($kinds as $kind => $streams) {
            [$Decoder, $Connection] = $Connect();
            foreach ($streams as $index => $load) {
               [$type, $bytes] = $loads[$load];
               $stream = 2 * $index + 1;
               $head = $Head($stream, null, $type);
               $Decoder->decode($Connection, $head, strlen($head));
               $Feed($Decoder, $Connection, $stream, $bytes, 16_000);
               if (isSet($Decoder->Streams[$stream]) === false) {
                  break;
               }
            }
            $held = 0;
            foreach ($Decoder->Streams as $Stream) {
               $held += $Stream->Downloading->Bodies->retained ?? 0;
            }
            $status = substr($Status($Decoder, count($Sockets) - 1), 0, 9);
            $counted = $Decoder->Bodies->parsed === $held;
            // ! What a stream held goes back when it ends early
            foreach ($Decoder->Streams as $stream => $Stream) {
               $reset = Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', 8));
               $Decoder->decode($Connection, $reset, strlen($reset));
            }
            $ceiling[$kind] = [$index, $status, $counted, $Decoder->Bodies->parsed, $Decoder->Bodies->retained];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'What every open form holds in memory counts, with the raw bodies, against the ceiling of the connection, and goes back',
            fallback: json_encode($ceiling)
         )
            ->expect($ceiling)
            ->to->be([
               'values' => [4, '413 RST 0', true, 0, 0],
               'names' => [4, '413 RST 0', true, 0, 0],
               'files' => [4, '413 RST 0', true, 0, 0],
               'raw, then values' => [3, '413 RST 0', true, 0, 0],
               'raw, then files' => [1, '413 RST 0', true, 0, 0],
               'files alone' => [0, '', true, 0, 0],
               'files, then raw' => [1, '413 RST 0', true, 0, 0],
            ])
            ->assert();
         // ! That price is up to three times the octets: what fits the ceiling by its octets is taken
         $taken = [];
         foreach ([
            'one form of twelve long values' => [10 * 1024 * 1024, [['multipart/form-data; boundary=XB', str_repeat($open('text') . "\r\n\r\n" . str_repeat('t', 700_000) . "\r\n", 12)]]],
            'fourteen raw bodies beside a form' => [10 * 1024 * 1024, [['multipart/form-data; boundary=XB', substr($body, 0, 70_000)], ...array_fill(0, 14, ['text/plain', str_repeat('r', 700 * 1024)])]],
            // ! With no form open, the footprint is the worker's concern alone
            'a hundred raw octets, each on its stream' => [1_000, array_fill(0, 100, ['text/plain', 'r'])],
         ] as $name => [$limit, $streams]) {
            Decoder_HTTP2::$maxConnectionBodySize = $limit;
            [$Decoder, $Connection] = $Connect();
            foreach ($streams as $index => [$type, $bytes]) {
               $head = $Head(2 * $index + 1, null, $type);
               $Decoder->decode($Connection, $head, strlen($head));
               $Feed($Decoder, $Connection, 2 * $index + 1, $bytes, 16_000);
            }
            $taken[$name] = [count($Decoder->Streams), $Status($Decoder, count($Sockets) - 1)];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'Bodies whose octets fit the ceiling of the connection are taken, with a form beside them or not',
            fallback: json_encode($taken)
         )
            ->expect($taken)
            ->to->be([
               'one form of twelve long values' => [1, ''],
               'fourteen raw bodies beside a form' => [15, ''],
               'a hundred raw octets, each on its stream' => [100, ''],
            ])
            ->assert();
         Decoder_HTTP2::$maxConnectionBodySize = $oldConnection;

         // # The credit of a form: enough for a distant peer, on its stream and once on the connection
         [$Decoder, $Connection] = $Connect();
         $Granted = static function () use (&$Sockets, &$Decoder): array {
            $wire = stream_get_contents($Sockets[count($Sockets) - 1]) . $Decoder->outbox;
            $Decoder->outbox = '';
            $grants = [];
            while (strlen($wire) >= 9) {
               $size = unpack('N', "\0" . substr($wire, 0, 3))[1];
               if (ord($wire[3]) === HTTP2::FRAME_WINDOW_UPDATE) {
                  $grants[] = [unpack('N', substr($wire, 5, 4))[1], unpack('N', substr($wire, 9, 4))[1]];
               }
               $wire = substr($wire, 9 + $size);
            }

            return $grants;
         };
         $credit = 512 * 1024;
         $grants = [];
         foreach ([1 => [65_535, 'multipart/form-data; boundary=XB'], 3 => [null, 'text/plain'], 5 => [65_536, 'multipart/form-data; boundary=XB'], 7 => [null, 'multipart/form-data; boundary=XB']] as $stream => [$length, $type]) {
            $head = $Head($stream, $length, $type);
            $Decoder->decode($Connection, $head, strlen($head));
            $grants[$stream] = [$Granted(), $Decoder->Streams[$stream]->supply, $Decoder->supply];
         }
         yield new Assertion(
            description: 'A form that may pass the default window gets 512 KiB more; the connection gets it once, and no other body does',
            fallback: json_encode($grants)
         )
            ->expect($grants)
            ->to->be([
               1 => [[], 65_535, 65_535],
               3 => [[], 65_535, 65_535],
               5 => [[[5, $credit], [0, $credit]], 65_535 + $credit, 65_535 + $credit],
               7 => [[[7, $credit]], 65_535 + $credit, 65_535 + $credit],
            ])
            ->assert();
         // ! All of it in flight, on the one connection: what waits in memory is one batch, never the credit
         $Decoder->outbox = '';
         $top = 0;
         foreach (str_split(substr($part . str_repeat('x', 65_535 + $credit), 0, 65_535 + $credit), 16_384) as $bytes) {
            $frame = Frame::pack(HTTP2::FRAME_DATA, 0, 7, $bytes);
            $Decoder->decode($Connection, $frame, strlen($frame));
            $top = max($top, $Decoder->Bodies->retained);
         }
         $sizes = [$top < 65_536 + 16_384, $Decoder->Streams[7]->received, $Decoder->Bodies->parsed < 65_536, $Decoder->supply + $Decoder->pending];
         $head = $Head(9);
         $Decoder->decode($Connection, $head, strlen($head));
         $again = array_filter($Granted(), static fn (array $grant): bool => $grant === [0, $credit]);
         $Decoder->disconnect();
         yield new Assertion(
            description: 'The credit does not grow what the server keeps in memory, and a spent one is not granted twice',
            fallback: json_encode([$sizes, $again])
         )
            ->expect([$sizes, $again])
            ->to->be([[true, 65_535 + $credit, true, 65_535 + $credit], []])
            ->assert();

         // # What is still on its way when the server ends a stream
         $Churn = new ReflectionProperty(Decoder_HTTP2::class, 'churn');
         $bad = "--XB\r\nContent-Disposition: nonsense\r\n\r\n";
         // ! The whole window in small frames, for two forms refused at their first batch
         [$Decoder, $Connection] = $Connect();
         $Count = count($Sockets) - 1;
         $discarded = [];
         $open = $Head(1, 200);
         $Decoder->decode($Connection, $open, strlen($open));
         foreach ([3, 5] as $stream) {
            $head = $Head($stream);
            $Decoder->decode($Connection, $head, strlen($head));
            $Feed($Decoder, $Connection, $stream, $bad . str_repeat('x', 65_536 - strlen($bad)), 16_384);
            $late = $Decoder->Bodies->late;
            $within = $late > $credit - 32_768 && $late <= $Decoder->supply;
            $Feed($Decoder, $Connection, $stream, str_repeat('x', $late), 500);
            $discarded[$stream] = [$within, $Status($Decoder, $Count), $Decoder->Bodies->late, $Churn->getValue($Decoder)];
         }
         // ! Past what they had the credit to send, each frame is answered and counted, as before
         $Feed($Decoder, $Connection, 5, 'xx', 1);
         $discarded['past it'] = [$Status($Decoder, $Count), $Churn->getValue($Decoder), isSet($Decoder->Streams[1])];
         $Decoder->disconnect();
         yield new Assertion(
            description: 'The octets in flight when a stream is refused are discarded, not counted as churn, and nothing past them is',
            fallback: json_encode($discarded)
         )
            ->expect($discarded)
            ->to->be([
               3 => [true, '400 RST 0', 0, 1],
               5 => [true, '400 RST 0', 0, 2],
               'past it' => ['RST 5 RST 5', 4, true],
            ])
            ->assert();
         // ! How each stream ends: what is expected of it, never more than the connection may still send
         $late = [];
         $reset = static fn (int $stream): string => Frame::pack(HTTP2::FRAME_RST_STREAM, 0, $stream, pack('N', 8));
         $Malformed = static fn (int $stream, int $flags): string => Frame::pack(
            HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | $flags, $stream, HPACK::encode([
               [':method', 'POST'], [':scheme', 'http'], [':path', '/form'], [':authority', 'localhost'], ['connection', 'close'],
            ])
         );
         foreach ([
            'refused at the head' => [$Head(1, 600 * 1024 * 1024)],
            'refused at the head, without a body' => [Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM, 1, substr($Head(1, 600 * 1024 * 1024), 9))],
            'refused at five heads' => array_map(static fn (int $stream): string => $Head($stream, 600 * 1024 * 1024), [1, 3, 5, 7, 9]),
            'refused at two heads, with the credit for both' => [$Head(1), $Head(3, 600 * 1024 * 1024), $Head(5, 600 * 1024 * 1024)],
            'malformed, at the head' => [$Malformed(1, 0)],
            'malformed, without a body' => [$Malformed(1, HTTP2::FLAG_END_STREAM)],
            'malformed at five heads' => array_map(static fn (int $stream): string => $Malformed($stream, 0), [1, 3, 5, 7, 9]),
            'malformed, then an error on it' => [$Head(1), $Malformed(3, 0), $Head(5, 100, 'text/plain'), Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 3, pack('N', 0))],
            'over the streams' => [$Head(1, 0, 'text/plain'), $Head(3, 100, 'text/plain')],
            'reset by the server' => [$Head(1, 100, 'text/plain'), Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('x', 50)), Frame::pack(HTTP2::FRAME_WINDOW_UPDATE, 0, 1, pack('N', 0))],
            'past its deadline' => [$Head(1, 100, 'text/plain'), Frame::pack(HTTP2::FRAME_DATA, 0, 1, str_repeat('x', 50)), null, Frame::pack(HTTP2::FRAME_PING, 0, 0, 'deadline')],
            'reset by the peer' => [$Head(1, 100, 'text/plain'), $reset(1)],
            'going on past its own end' => [$Head(1, 600 * 1024 * 1024), $Head(3, 1, 'text/plain'), Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 3, 'x'), Frame::pack(HTTP2::FRAME_DATA, 0, 3, 'x')],
            'ended by the peer' => [$Head(1, 100, 'text/plain'), Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, str_repeat('x', 50))],
         ] as $name => $frames) {
            Decoder_HTTP2::$streams = $name === 'over the streams' ? 1 : $oldStreams;
            [$Decoder, $Connection] = $Connect();
            foreach ($frames as $frame) {
               if ($frame === null) {
                  $Decoder->Streams[1]->deadline = hrtime(true);
                  continue;
               }
               $Decoder->decode($Connection, $frame, strlen($frame));
            }
            Decoder_HTTP2::$streams = $oldStreams;
            $late[$name] = [$Status($Decoder, count($Sockets) - 1), $Decoder->Bodies->late];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'Only a stream the server ends before its body is expected to go on, up to the credit it had, and a refusal at the head resets it',
            fallback: json_encode($late)
         )
            ->expect($late)
            ->to->be([
               'refused at the head' => ['413 RST 0', 65_535],
               'refused at the head, without a body' => ['413', 0],
               'refused at five heads' => ['413 RST 0 413 RST 0 413 RST 0 413 RST 0 413 RST 0', 65_535],
               'refused at two heads, with the credit for both' => ['413 RST 0 413 RST 0', 131_070],
               'malformed, at the head' => ['RST 1', 65_535],
               'malformed, without a body' => ['RST 1', 0],
               'malformed at five heads' => ['RST 1 RST 1 RST 1 RST 1 RST 1', 65_535],
               'malformed, then an error on it' => ['RST 1 RST 1', 65_535],
               'over the streams' => ['RST 7', 65_535],
               'reset by the server' => ['RST 1', 65_485],
               'past its deadline' => ['RST 11', 65_485],
               'reset by the peer' => ['', 0],
               'going on past its own end' => ['413 RST 0 RST 5', 65_535],
               'ended by the peer' => ['RST 1', 0],
            ])
            ->assert();
         // ! What the churn limit is for still ends the connection at the 65th
         $floods = [];
         foreach ([
            'refusals' => static fn (int $index): string => $Head(2 * $index + 3, 600 * 1024 * 1024),
            'empty frames after a refusal' => static fn (int $index): string => Frame::pack(HTTP2::FRAME_DATA, 0, 1, ''),
            'frames on a stream the peer reset' => static fn (int $index): string => Frame::pack(HTTP2::FRAME_DATA, 0, 3, 'x'),
         ] as $name => $Flood) {
            [$Decoder, $Connection] = $Connect();
            $first = $name === 'frames on a stream the peer reset'
               ? $Head(3, 100, 'text/plain') . $reset(3)
               : $Head(1, 600 * 1024 * 1024);
            $Decoder->decode($Connection, $first, strlen($first));
            for ($index = 0; $index < 100 && $Decoder->closing === false; $index++) {
               $frame = $Flood($index);
               $Decoder->decode($Connection, $frame, strlen($frame));
            }
            $floods[$name] = [$index, substr($Status($Decoder, count($Sockets) - 1), -9)];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'Refusals, empty frames and frames on a stream the peer ended count as churn as before',
            fallback: json_encode($floods)
         )
            ->expect($floods)
            ->to->be(array_fill_keys(['refusals', 'empty frames after a refusal', 'frames on a stream the peer reset'], [64, 'GOAWAY 11']))
            ->assert();

         // # The deadline: the parser's when it comes first; any other body, the wall time
         $deadlines = [];
         $answers = [];
         foreach ([[300, 'multipart/form-data; boundary=XB'], [10, 'multipart/form-data; boundary=XB'], [300, 'text/plain']] as $index => [$wall, $type]) {
            Decoder_HTTP2::$maxRequestWallTime = $wall;
            [$Decoder, $Connection] = $Connect();
            $head = $Head(1, null, $type);
            $now = hrtime(true);
            $Decoder->decode($Connection, $head, strlen($head));
            $Stream = $Decoder->Streams[1];
            $deadlines[$index] = intdiv($Stream->deadline - $now, 1_000_000_000);
            // ! Past it, with the peer silent: any other frame makes the decoder look at its clocks
            $Stream->deadline = $now;
            $ping = Frame::pack(HTTP2::FRAME_PING, 0, 0, 'deadline');
            $Decoder->decode($Connection, $ping, strlen($ping));
            $answers[$index] = [$Status($Decoder, count($Sockets) - 1), isSet($Decoder->Streams[1])];
            $Decoder->disconnect();
         }
         yield new Assertion(
            description: 'A form ends at the deadline of its parser when that comes first, and is answered 408',
            fallback: json_encode([$deadlines, $answers])
         )
            ->expect([$deadlines, $answers])
            ->to->be([[Decoder_Downloading::BODY_DEADLINE, 10, 300], [['408 RST 0', false], ['408 RST 0', false], ['RST 11', false]]])
            ->assert();

         // # Nothing of all this stays charged once the connections close: what a peer never read included
         foreach ($Connections as $Connection) {
            $Connection->close();
         }
         $left = TCP_Server_CLI::$pendingBytes - $entered;
         yield new Assertion(
            description: 'The worker ledger is back where it was',
            fallback: "It is {$left} bytes above"
         )
            ->expect($left)
            ->to->be(0)
            ->assert();
      }
      finally {
         foreach ($Connections as $Connection) {
            try {
               $Connection->close();
            }
            catch (Throwable) {
               // Teardown only.
            }
         }
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         Bodies::$maxWorkerBodySize = $oldWorker;
         Request::$maxFileSize = $oldFile;
         Request::$maxBodySize = $oldBody;
         Decoder_HTTP2::$maxConnectionBodySize = $oldConnection;
         Decoder_HTTP2::$maxRequestWallTime = $oldWall;
         Decoder_HTTP2::$streams = $oldStreams;
         TCP_Server_CLI::$connectionIdleTimeout = $oldIdle;
         pcntl_alarm(0);
         pcntl_signal(SIGALRM, $OldHandler);
         if ($oldAlarm > 0) {
            pcntl_alarm($oldAlarm);
         }
         Downloads::destroy();
         @unlink("{$directory}/counter");
         @rmdir($directory);
         array_map(static fn ($Socket) => is_resource($Socket) && fclose($Socket), $Sockets);
         if ($OldRequest !== null) {
            HTTP_Server_CLI::$Request = $OldRequest;
         }
      }
   })
);
