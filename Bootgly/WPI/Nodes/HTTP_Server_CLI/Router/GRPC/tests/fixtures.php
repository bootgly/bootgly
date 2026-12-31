<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\HTTP_Server_CLI\Router\GRPC\Tests;


use const PHP_INT_MAX;
use function array_key_exists;
use function count;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function microtime;
use function strlen;
use function substr;
use function unpack;
use function usleep;
use Closure;

use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;
use Bootgly\WPI\Modules\HTTP2;
use Bootgly\WPI\Modules\HTTP2\Frame;
use Bootgly\WPI\Modules\HTTP2\HPACK;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\tests\HTTP2\Client;


final class SumRequest extends Message
{
   #[Field(1, Types::Int32)]
   public int $a = 0;

   #[Field(2, Types::Int32)]
   public int $b = 0;
}

final class SumReply extends Message
{
   #[Field(1, Types::Int32)]
   public int $result = 0;
}

final class EchoRequest extends Message
{
   #[Field(1, Types::String)]
   public string $text = '';

   #[Field(2, Types::Int32)]
   public int $count = 0;

   #[Field(3, Types::Int32)]
   public int $delay = 0;
}

final class EchoReply extends Message
{
   #[Field(1, Types::String)]
   public string $text = '';

   #[Field(2, Types::Int32)]
   public int $index = 0;
}

final class ChunkRequest extends Message
{
   #[Field(1, Types::Bytes)]
   public string $data = '';

   #[Field(2, Types::Int32)]
   public int $seq = 0;
}

final class ChunkSummary extends Message
{
   #[Field(1, Types::Int32)]
   public int $count = 0;

   #[Field(2, Types::Int64)]
   public int $bytes = 0;

   #[Field(3, Types::String)]
   public string $digest = '';
}


/**
 * Shared HTTP/2 gRPC test client helpers for Suite 149.
 */
final class Harness
{
   public const int PORT_AUTO = 8117;
   public const int PORT_TLS = 8118;
   public const int PORT_H2_ONLY = 8119;

   /** @var array<string,array<string,mixed>> */
   public const array TLS_CONTEXT = [
      'ssl' => [
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
         'alpn_protocols' => 'h2,http/1.1',
      ],
   ];


   /**
    * Open an HTTP/2 client connection (cleartext or TLS ALPN h2) and complete
    * the connection preface / initial SETTINGS exchange.
    */
   public static function connect (int $port = self::PORT_AUTO, bool $TLS = false, string $settings = ''): Client
   {
      $Client = $TLS
         ? new Client("ssl://127.0.0.1:{$port}", self::TLS_CONTEXT)
         : new Client("tcp://127.0.0.1:{$port}");

      $Client->preface($settings);
      $Client->expect(HTTP2::FRAME_SETTINGS);
      // @ Acknowledge server SETTINGS
      $Client->send(Frame::pack(HTTP2::FRAME_SETTINGS, HTTP2::FLAG_ACK, 0, ''));

      // :
      return $Client;
   }

   /**
    * Map decoded HPACK `[name, value]` entries (or decode a stateless block)
    * into a lowercase name => value|list map.
    *
    * When `$hasFields === true`, `$entries === null` represents a decode error
    * and returns `[]` instead of silently re-decoding statelessly.
    *
    * @param null|array<int, array{0: string, 1: string}> $entries
    *
    * @return array<string,string|array<int,string>>
    */
   public static function decode (string $block, null|array $entries = null, bool $hasFields = false): array
   {
      $map = [];
      if ($hasFields === false) {
         $entries ??= (new HPACK)->decode($block, PHP_INT_MAX) ?? [];
      }
      else {
         $entries ??= [];
      }
      foreach ($entries as [$name, $value]) {
         if (isSet($map[$name])) {
            if (is_array($map[$name]) === false) {
               $map[$name] = [$map[$name]];
            }
            $map[$name][] = $value;
         }
         else {
            $map[$name] = $value;
         }
      }

      // :
      return $map;
   }

   /**
    * Collect all frames on one HTTP/2 stream until `END_STREAM` or `RST_STREAM`.
    *
    * @return array{
    *    headers: array<string,string|array<int,string>>,
    *    data: string,
    *    trailers: array<string,string|array<int,string>>,
    *    headerFrames: int,
    *    dataFrames: int,
    *    rst: null|int,
    *    goaway: bool
    * }
    */
   public static function collect (Client $Client, int $stream, float $timeout = 4.0): array
   {
      $headers = [];
      $trailers = [];
      $data = '';
      $headerFrames = 0;
      $dataFrames = 0;
      $rst = null;
      $goaway = false;
      $pendingBlock = '';
      $pendingEnd = false;
      $deadline = microtime(true) + $timeout;

      while (microtime(true) < $deadline) {
         $frame = $Client->frame($deadline - microtime(true));
         if ($frame === null) {
            break;
         }
         if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
            $goaway = true;
            break;
         }
         if ($frame['stream'] !== $stream) {
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $pendingBlock = $frame['payload'];
            $pendingEnd = ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0;

            if (($frame['flags'] & HTTP2::FLAG_END_HEADERS) !== 0) {
               $decoded = self::decode($pendingBlock, $frame['fields'] ?? null, array_key_exists('fields', $frame));
               $headerFrames++;
               if ($headerFrames === 1) {
                  $headers = $decoded;
               }
               else {
                  $trailers = $decoded;
               }
               $pendingBlock = '';
               if ($pendingEnd) {
                  break;
               }
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_CONTINUATION) {
            $pendingBlock .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_HEADERS) !== 0) {
               $decoded = self::decode($pendingBlock, $frame['fields'] ?? null, array_key_exists('fields', $frame));
               $headerFrames++;
               if ($headerFrames === 1) {
                  $headers = $decoded;
               }
               else {
                  $trailers = $decoded;
               }
               $pendingBlock = '';
               if ($pendingEnd) {
                  break;
               }
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_DATA) {
            $dataFrames++;
            $data .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               break;
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
            $rst = strlen($frame['payload']) >= 4
               ? (int) ((unpack('N', substr($frame['payload'], 0, 4))[1] ?? 0))
               : -1;
            break;
         }
      }

      // :
      return [
         'headers' => $headers,
         'data' => $data,
         'trailers' => $trailers,
         'headerFrames' => $headerFrames,
         'dataFrames' => $dataFrames,
         'rst' => $rst,
         'goaway' => $goaway,
      ];
   }

   /**
    * Collect frames for multiple simultaneous HTTP/2 streams until every
    * listed stream reaches `END_STREAM` or `RST_STREAM` (or timeout).
    *
    * @param array<int,int> $streams
    *
    * @return array<int,array{
    *    headers: array<string,string|array<int,string>>,
    *    data: string,
    *    trailers: array<string,string|array<int,string>>,
    *    headerFrames: int,
    *    dataFrames: int,
    *    rst: null|int,
    *    goaway: bool
    * }>
    */
   public static function gather (Client $Client, array $streams, float $timeout = 4.0): array
   {
      $results = [];
      $pending = [];
      $pendingEnd = [];
      $done = [];
      foreach ($streams as $sid) {
         $results[$sid] = [
            'headers' => [],
            'data' => '',
            'trailers' => [],
            'headerFrames' => 0,
            'dataFrames' => 0,
            'rst' => null,
            'goaway' => false,
         ];
         $pending[$sid] = '';
         $pendingEnd[$sid] = false;
      }

      $expected = count($results);
      $deadline = microtime(true) + $timeout;

      while (count($done) < $expected && microtime(true) < $deadline) {
         $frame = $Client->frame($deadline - microtime(true));
         if ($frame === null) {
            break;
         }
         if ($frame['type'] === HTTP2::FRAME_GOAWAY) {
            foreach ($results as $sid => $_) {
               $results[$sid]['goaway'] = true;
            }
            break;
         }
         $sid = $frame['stream'];
         if (isSet($results[$sid]) === false || isSet($done[$sid])) {
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_HEADERS) {
            $pending[$sid] = $frame['payload'];
            $pendingEnd[$sid] = ($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0;
            if (($frame['flags'] & HTTP2::FLAG_END_HEADERS) !== 0) {
               $decoded = self::decode($pending[$sid], $frame['fields'] ?? null, array_key_exists('fields', $frame));
               $results[$sid]['headerFrames']++;
               if ($results[$sid]['headerFrames'] === 1) {
                  $results[$sid]['headers'] = $decoded;
               }
               else {
                  $results[$sid]['trailers'] = $decoded;
               }
               $pending[$sid] = '';
               if ($pendingEnd[$sid]) {
                  $done[$sid] = true;
               }
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_CONTINUATION) {
            $pending[$sid] .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_HEADERS) !== 0) {
               $decoded = self::decode($pending[$sid], $frame['fields'] ?? null, array_key_exists('fields', $frame));
               $results[$sid]['headerFrames']++;
               if ($results[$sid]['headerFrames'] === 1) {
                  $results[$sid]['headers'] = $decoded;
               }
               else {
                  $results[$sid]['trailers'] = $decoded;
               }
               $pending[$sid] = '';
               if ($pendingEnd[$sid]) {
                  $done[$sid] = true;
               }
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_DATA) {
            $results[$sid]['dataFrames']++;
            $results[$sid]['data'] .= $frame['payload'];
            if (($frame['flags'] & HTTP2::FLAG_END_STREAM) !== 0) {
               $done[$sid] = true;
            }
            continue;
         }

         if ($frame['type'] === HTTP2::FRAME_RST_STREAM) {
            $results[$sid]['rst'] = strlen($frame['payload']) >= 4
               ? (int) ((unpack('N', substr($frame['payload'], 0, 4))[1] ?? 0))
               : -1;
            $done[$sid] = true;
         }
      }

      // :
      return $results;
   }

   /**
    * Perform a single-request unary gRPC call on an open HTTP/2 connection.
    *
    * @param array<int,array{0:string,1:string}> $extraHeaders
    *
    * @return array{
    *    headers: array<string,string|array<int,string>>,
    *    data: string,
    *    trailers: array<string,string|array<int,string>>,
    *    headerFrames: int,
    *    dataFrames: int,
    *    rst: null|int,
    *    goaway: bool
    * }
    */
   public static function call (
      Client $Client,
      int $stream,
      string $path,
      string $body = '',
      array $extraHeaders = [],
      string $scheme = 'http',
      string $authority = 'localhost:8117',
      string $contentType = 'application/grpc',
      string $method = 'POST',
      float $timeout = 4.0,
   ): array
   {
      $pairs = [
         [':method', $method],
         [':scheme', $scheme],
         [':path', $path],
         [':authority', $authority],
         ['content-type', $contentType],
         ['te', 'trailers'],
      ];
      foreach ($extraHeaders as $pair) {
         $pairs[] = $pair;
      }

      if ($body === '') {
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode($pairs)
         ));
      }
      else {
         $Client->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, $stream, HPACK::encode($pairs))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, $stream, $body)
         );
      }

      // :
      return self::collect($Client, $stream, $timeout);
   }

   /**
    * Perform an HTTP/2 GET/POST REST call on the test server and return [status, body].
    *
    * @return array{0:string,1:string}
    */
   public static function fetch (
      string $path,
      string $method = 'GET',
      string $body = '',
      int $port = self::PORT_AUTO,
      bool $TLS = false,
   ): array
   {
      $Client = self::connect($port, $TLS);
      $pairs = [
         [':method', $method],
         [':scheme', $TLS ? 'https' : 'http'],
         [':path', $path],
         [':authority', "localhost:{$port}"],
      ];
      if ($body === '') {
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            1,
            HPACK::encode($pairs)
         ));
      }
      else {
         $Client->send(
            Frame::pack(HTTP2::FRAME_HEADERS, HTTP2::FLAG_END_HEADERS, 1, HPACK::encode($pairs))
            . Frame::pack(HTTP2::FRAME_DATA, HTTP2::FLAG_END_STREAM, 1, $body)
         );
      }

      $result = self::collect($Client, 1);
      $Client->close();
      $status = is_string($result['headers'][':status'] ?? null)
         ? $result['headers'][':status']
         : '';

      // :
      return [$status, $result['data']];
   }

   /**
    * Fetch `/test/metrics` as a decoded associative array on a fresh connection
    * or on a new stream over an existing open HTTP/2 `Client`.
    *
    * @return array<string,mixed>
    */
   public static function measure (
      null|Client $Client = null,
      int $stream = 1,
      int $port = self::PORT_AUTO,
      bool $TLS = false,
   ): array
   {
      if ($Client !== null) {
         $Client->send(Frame::pack(
            HTTP2::FRAME_HEADERS,
            HTTP2::FLAG_END_HEADERS | HTTP2::FLAG_END_STREAM,
            $stream,
            HPACK::encode([
               [':method', 'GET'],
               [':scheme', $TLS ? 'https' : 'http'],
               [':path', '/test/metrics'],
               [':authority', "localhost:{$port}"],
            ])
         ));
         $result = self::collect($Client, $stream);
         $decoded = json_decode($result['data'], true);

         return is_array($decoded) ? $decoded : [];
      }

      [, $json] = self::fetch('/test/metrics', 'GET', '', $port, $TLS);
      $decoded = json_decode($json, true);

      // :
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Post a runtime configuration update to `/test/config` inside the worker.
    *
    * @param array<string,mixed> $payload
    *
    * @return array<string,mixed>
    */
   public static function configure (array $payload): array
   {
      [, $json] = self::fetch('/test/config', 'POST', (string) json_encode($payload));
      $decoded = json_decode($json, true);

      // :
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Poll a predicate with a bounded timeout instead of fixed `usleep()` waits.
    *
    * @template TResult
    *
    * @param Closure(): TResult $Check
    * @param Closure(TResult): bool $Match
    *
    * @return TResult
    */
   public static function poll (Closure $Check, Closure $Match, float $timeout = 3.0, int $stepUs = 15_000): mixed
   {
      $deadline = microtime(true) + $timeout;
      $last = $Check();
      while ($Match($last) === false && microtime(true) < $deadline) {
         usleep($stepUs);
         $last = $Check();
      }

      // :
      return $last;
   }
}
