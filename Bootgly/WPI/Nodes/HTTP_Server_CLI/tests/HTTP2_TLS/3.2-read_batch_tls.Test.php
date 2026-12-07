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
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


/**
 * Sixteen h2 streams in one client write over TLS-ALPN.
 *
 * The write fits one TLS record (at most 16,384 octets), so the server
 * reads every stream in one read and answers them all before its next one.
 * Every response arrives whole — HEADERS `:status 200`, then one DATA with
 * END_STREAM carrying the body its stream's handler wrote — and in stream
 * order, with nothing else on the wire and no partial frame left over. The
 * second batch pads each path to 990 octets: the request still fits one
 * record (16 frames of 1,021 octets), while its 16 DATA frames alone add up
 * to 16,688 octets, so the answers of one read span more than one record.
 */
return new Test(
   description: 'It should answer 16 h2 streams read from one TLS write whole and in stream order',
   test: new Assertions(Case: function (): Generator {
      $context = [
         'ssl' => [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'alpn_protocols' => 'h2,http/1.1',
         ],
      ];
      $open = static fn (int $stream, string $path): string => Frame::pack(
         HTTP2::FRAME_HEADERS,
         HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
         $stream,
         HPACK::encode([
            [':method', 'GET'],
            [':scheme', 'https'],
            [':path', $path],
            [':authority', 'localhost:8086']
         ])
      );
      // ! The body each stream's handler writes, by stream id
      $bodies = [];
      // ! One line per frame: type, stream, flags, the `:status` of a header
      //   block, and whether a body is exactly the one its stream expects
      $describe = static function (array $frame) use (&$bodies): string {
         $type = $frame['type'];
         $stream = $frame['stream'];
         $flags = sprintf('0x%02x', $frame['flags']);
         $payload = $frame['payload'];
         $size = strlen($payload);

         switch ($type) {
            case HTTP2::FRAME_SETTINGS:
               // :
               return ($frame['flags'] & HTTP2::FLAG_ACK) !== 0
                  ? "SETTINGS #{$stream} {$flags} size={$size}"
                  : "SETTINGS #{$stream} {$flags}";
            case HTTP2::FRAME_HEADERS:
               $fields = (new HPACK)->decode($payload, PHP_INT_MAX);
               if ($fields === null) {
                  // :
                  return "HEADERS #{$stream} {$flags} undecodable";
               }
               $pinned = '';
               foreach ($fields as [$name, $value]) {
                  if ($name === ':status') {
                     $pinned .= " {$name}={$value}";
                  }
               }

               // :
               return "HEADERS #{$stream} {$flags}{$pinned}";
            case HTTP2::FRAME_DATA:
               $state = ($bodies[$stream] ?? null) === $payload
                  ? 'intact'
                  : "altered size={$size}";

               // :
               return "DATA #{$stream} {$flags} {$state}";
            default:
               // :
               return "TYPE{$type} #{$stream} {$flags} size={$size}";
         }
      };
      // ! Every frame until `$count` arrived, then whatever follows within
      //   `$quiet` seconds: a late, extra or duplicated frame joins the list
      $collect = static function (Client $Client, int $count, float $quiet = 0.3) use ($describe): array {
         $frames = [];
         $deadline = microtime(true) + 3.0;

         // @@ The expected frames
         while (count($frames) < $count) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
               break;
            }
            $frame = $Client->frame($left);
            if ($frame === null) {
               break;
            }
            $frames[] = $describe($frame);
         }
         // @@ Anything past them
         while (($frame = $Client->frame($quiet)) !== null) {
            $frames[] = $describe($frame);
         }

         // :
         return $frames;
      };
      // ! A path of `$size` octets: `$prefix`, then 8-octet blocks that spell
      //   their own offset in hex
      $pad = static function (string $prefix, int $size): string {
         $path = $prefix;
         for ($offset = strlen($prefix); strlen($path) < $size; $offset += 8) {
            $path .= sprintf('%08x', $offset);
         }

         // :
         return substr($path, 0, $size);
      };
      // ! The whole batch in one call: the socket is nonblocking, so a short
      //   write is finished here instead of losing the tail
      $write = static function (Client $Client, string $raw): void {
         $deadline = microtime(true) + 2.0;

         // @@
         while ($raw !== '' && microtime(true) < $deadline) {
            $written = @fwrite($Client->Socket, $raw);
            if ($written === false) {
               break;
            }
            if ($written > 0) {
               $raw = substr($raw, $written);
               continue;
            }
            usleep(1000);
         }
      };

      // @ ALPN negotiates h2
      $Client = new Client('ssl://127.0.0.1:8086', $context);
      $meta = stream_get_meta_data($Client->Socket);
      yield new Assertion(
         description: 'The client negotiated h2 through ALPN',
      )
         ->expect($meta['crypto']['alpn_protocol'] ?? '')
         ->to->be('h2')
         ->assert();

      // --- One write opens the connection

      // @ PREFACE + SETTINGS + HEADERS(1, 3, …, 31), in ONE write (one record)
      $batch = HTTP2::PREFACE . Frame::pack(HTTP2::FRAME_SETTINGS, 0, 0);
      $expected = ['SETTINGS #0 0x00', 'SETTINGS #0 0x01 size=0'];
      for ($stream = 1; $stream <= 31; $stream += 2) {
         $path = "/batch/{$stream}";
         $bodies[$stream] = "method=GET;uri={$path};protocol=HTTP/2;scheme=https";
         $batch .= $open($stream, $path);
         $expected[] = "HEADERS #{$stream} 0x04 :status=200";
         $expected[] = "DATA #{$stream} 0x01 intact";
      }
      $write($Client, $batch);
      $frames = $collect($Client, 34);
      yield new Assertion(
         description: '16 streams in one TLS write → 16 whole responses in stream order',
      )
         ->expect($frames)
         ->to->be($expected)
         ->assert();
      yield new Assertion(
         description: '...and the byte stream parses into whole frames, no partial frame left over',
      )
         ->expect($Client->buffer)
         ->to->be('')
         ->assert();

      // --- One write on the open connection, answers past one record

      // @ HEADERS(33, 35, …, 63) with 990-octet paths, in ONE write (still
      //   one record: 16 frames of 1,021 octets)
      $batch = '';
      $expected = [];
      for ($stream = 33; $stream <= 63; $stream += 2) {
         $path = $pad("/batch/{$stream}/", 990);
         $bodies[$stream] = "method=GET;uri={$path};protocol=HTTP/2;scheme=https";
         $batch .= $open($stream, $path);
         $expected[] = "HEADERS #{$stream} 0x04 :status=200";
         $expected[] = "DATA #{$stream} 0x01 intact";
      }
      $write($Client, $batch);
      $frames = $collect($Client, 32);
      yield new Assertion(
         description: '16 padded streams in one TLS write → 16 whole responses in stream order',
      )
         ->expect($frames)
         ->to->be($expected)
         ->assert();
      yield new Assertion(
         description: '...and again no partial frame is left over',
      )
         ->expect($Client->buffer)
         ->to->be('')
         ->assert();

      $Client->close();
   })
);
