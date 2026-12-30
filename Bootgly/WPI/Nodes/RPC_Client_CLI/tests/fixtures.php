<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\WPI\Nodes\RPC_Client_CLI\Tests;


use const BOOTGLY_ROOT_DIR;
use function fclose;
use function feof;
use function fread;
use function fwrite;
use function is_array;
use function json_decode;
use function json_encode;
use function microtime;
use function stream_set_timeout;
use function stream_socket_client;
use function strlen;
use function strpos;
use function substr;
use function usleep;
use Closure;

use Bootgly\ABI\Data\Protobuf\Field;
use Bootgly\ABI\Data\Protobuf\Field\Types;
use Bootgly\ABI\Data\Protobuf\Message;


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

   #[Field(4, Types::Int32)]
   public int $errorCode = 0;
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
 * Shared test harness constants and HTTP control helpers for Suite 150.
 */
final class Harness
{
   public const int PORT_H2C = 8120;
   public const int PORT_TLS = 8121;
   public const string URL_H2C = 'http://127.0.0.1:8120';
   public const string URL_TLS = 'https://127.0.0.1:8121';

   /**
    * Client TLS options trusting the local test self-signed certificate.
    *
    * @return array<string,mixed>
    */
   public static function secure (): array
   {
      return [
         'verify_peer' => false,
         'verify_peer_name' => false,
         'allow_self_signed' => true,
         'cafile' => BOOTGLY_ROOT_DIR . '@/certificates/localhost.cert.pem',
      ];
   }

   /**
    * Send one HTTP/1.1 request to the test control server on port 8120.
    *
    * @return array{0:int,1:string}
    */
   public static function request (
      string $method,
      string $path,
      string $body = '',
      float $timeout = 5.0,
   ): array
   {
      $Socket = @stream_socket_client('tcp://127.0.0.1:' . self::PORT_H2C, $errno, $errstr, $timeout);
      if ($Socket === false) {
         return [0, ''];
      }
      stream_set_timeout($Socket, (int) $timeout, (int) (($timeout - (int) $timeout) * 1_000_000));

      $len = strlen($body);
      $req = "{$method} {$path} HTTP/1.1\r\nHost: 127.0.0.1:" . self::PORT_H2C . "\r\nConnection: close\r\nContent-Length: {$len}\r\n\r\n{$body}";
      @fwrite($Socket, $req);

      $raw = '';
      while (! feof($Socket)) {
         $chunk = @fread($Socket, 8192);
         if ($chunk === '' || $chunk === false) {
            break;
         }
         $raw .= $chunk;
      }
      @fclose($Socket);

      $sep = strpos($raw, "\r\n\r\n");
      if ($sep === false) {
         return [0, ''];
      }
      $head = substr($raw, 0, $sep);
      $payload = substr($raw, $sep + 4);
      $space = strpos($head, ' ');
      $code = $space !== false ? (int) substr($head, $space + 1, 3) : 0;

      // :
      return [$code, $payload];
   }

   /**
    * Fetch `/test/metrics` as an associative array.
    *
    * @return array<string,mixed>
    */
   public static function measure (): array
   {
      [, $json] = self::request('GET', '/test/metrics');
      $decoded = json_decode($json, true);

      // :
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Post JSON to a control endpoint (`/test/health`, `/test/reset`, etc.).
    *
    * @param array<string,mixed> $payload
    *
    * @return array<string,mixed>
    */
   public static function control (string $path, array $payload = []): array
   {
      [, $json] = self::request('POST', $path, (string) json_encode($payload));
      $decoded = json_decode($json, true);

      // :
      return is_array($decoded) ? $decoded : [];
   }

   /**
    * Poll a predicate with bounded timeout instead of fixed sleeps.
    *
    * @template TResult
    *
    * @param Closure():TResult $Check
    * @param Closure(TResult):bool $Match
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
