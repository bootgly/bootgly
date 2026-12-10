<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */


use const Bootgly\WPI;
use Bootgly\ACI\Tests\Assertion;
use Bootgly\ACI\Tests\Assertions;
use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\WPI\Endpoints\Servers\Decoder\States;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Connections\Connection;
use Bootgly\WPI\Interfaces\TCP_Server_CLI\Packages as TCPPackages;
use Bootgly\WPI\Nodes\HTTP_Server_CLI as Server;
use Bootgly\WPI\Nodes\HTTP_Server_CLI\Request;


/**
 * C-DEC-1 & MAL-CHUNK-SIZE-OVERFLOW — `Decoder_Chunked` must reject bare LF in
 * chunk-size, chunk-data termination, and trailer termination immediately with
 * `400 Bad Request` (instead of waiting until idle timeout), and answer `400`
 * on 64-bit integer overflow in `chunk-size` (> 0x7FFFFFFFFFFFFFFF) while
 * keeping `413` for valid non-overflowing chunks over `maxBodySize`.
 */
return new Test(
   description: 'C-DEC-1: Decoder_Chunked rejects bare LF immediately with 400 and distinguishes 64-bit chunk-size overflow (400) from oversize (413)',
   test: new Assertions(Case: function (): Generator {
      $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
      if ($pair === false) {
         throw new RuntimeException('stream_socket_pair failed');
      }

      $Connection = new Connection($pair[0], '127.0.0.1', 51002);
      $Connection->encrypted = false;

      $Package = new class($Connection) extends TCPPackages {
         public string $rejection = '';

         public function reject (string $raw): void
         {
            $this->rejected = true;
            $this->rejection = $raw;
         }
      };

      $WPI = WPI;
      $OldServer = $WPI->Server ?? null;
      $Server = new Server;
      pcntl_alarm(0);
      $WPI->Server = $Server;

      $head = "POST /spec HTTP/1.1\r\nHost: 127.0.0.1:8080\r\nTransfer-Encoding: chunked\r\n\r\n";

      $Decode = static function (string $body) use ($Package, $head): array {
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->Decoder = null;
         $Request = new Request;
         $wire = "{$head}{$body}";
         $state = $Request->decode($Package, $wire, strlen($wire));

         return [
            'state' => $state,
            'rejection' => $Package->rejection,
            'body' => $Request->Body->raw,
            'waiting' => $Request->Body->waiting,
         ];
      };

      $r400 = "HTTP/1.1 400 Bad Request\r\n\r\n";
      $r413 = "HTTP/1.1 413 Request Entity Too Large\r\n\r\n";

      try {
         // @ Immediate 400 on bare LF (no hang / Incomplete)
         yield new Assertion(
            description: 'Bare LF in chunk trailer, chunk data, trailer field, and chunk-size line all reject immediately with 400',
         )
            ->expect([
               'lf_trailer' => $Decode("5\r\nhello\r\n0\r\n\n")['rejection'],
               'lf_trailer_double' => $Decode("5\r\nhello\r\n0\r\n\n\n")['rejection'],
               'cr_garbage_trailer' => $Decode("5\r\nhello\r\n0\r\n\rX")['rejection'],
               'lf_data' => $Decode("5\r\nhello\n")['rejection'],
               'lf_trailer_field' => $Decode("5\r\nhello\r\n0\r\nX-A: b\n\r\n")['rejection'],
               'lf_size_line' => $Decode("5\nhello\r\n0\r\n\r\n")['rejection'],
            ])
            ->to->be([
               'lf_trailer' => $r400,
               'lf_trailer_double' => $r400,
               'cr_garbage_trailer' => $r400,
               'lf_data' => $r400,
               'lf_trailer_field' => $r400,
               'lf_size_line' => $r400,
            ])
            ->assert();

         // @ 64-bit chunk-size overflow → 400; valid non-overflowing oversize → 413; leading zeros → OK
         $okPadded = $Decode("000000000000000000005\r\nhello\r\n0\r\n\r\n");
         yield new Assertion(
            description: '64-bit chunk-size overflows answer 400; <= PHP_INT_MAX oversize stays 413; leading zeros succeed',
         )
            ->expect([
               'overflow_17hex' => $Decode("FFFFFFFFFFFFFFFF0\r\nhello\r\n0\r\n\r\n")['rejection'],
               'overflow_2_64' => $Decode("10000000000000000\r\nhello\r\n0\r\n\r\n")['rejection'],
               'overflow_u64_max' => $Decode("FFFFFFFFFFFFFFFF\r\nhello\r\n0\r\n\r\n")['rejection'],
               'overflow_2_63' => $Decode("8000000000000000\r\nhello\r\n0\r\n\r\n")['rejection'],
               'oversize_i64_max' => $Decode("7FFFFFFFFFFFFFFF\r\nhello\r\n0\r\n\r\n")['rejection'],
               'oversize_15hex' => $Decode("FFFFFFFFFFFFFFF\r\nhello\r\n0\r\n\r\n")['rejection'],
               'padded_valid_state' => $okPadded['state'],
               'padded_valid_body' => $okPadded['body'],
            ])
            ->to->be([
               'overflow_17hex' => $r400,
               'overflow_2_64' => $r400,
               'overflow_u64_max' => $r400,
               'overflow_2_63' => $r400,
               'oversize_i64_max' => $r413,
               'oversize_15hex' => $r413,
               'padded_valid_state' => States::Complete,
               'padded_valid_body' => 'hello',
            ])
            ->assert();

         // @ Fragmented valid CRLF across two reads still completes cleanly
         $Package->rejected = false;
         $Package->rejection = '';
         $Package->Decoder = null;
         $Request = new Request;
         $part1 = "{$head}5\r\nhello\r\n0\r\n\r";
         $s1 = $Request->decode($Package, $part1, strlen($part1));
         $Decoder = $Package->Decoder;
         $s2 = $Decoder !== null ? $Decoder->decode($Package, "\n", 1) : States::Rejected;
         yield new Assertion(
            description: 'Valid terminal CRLF split across two reads still completes cleanly',
         )
            ->expect([$s1, $s2, $Request->Body->raw, $Request->Body->waiting])
            ->to->be([States::Complete, States::Complete, 'hello', false])
            ->assert();
      }
      finally {
         if ($OldServer !== null) {
            $WPI->Server = $OldServer;
         }
         fclose($pair[0]);
         fclose($pair[1]);
      }
   })
);
