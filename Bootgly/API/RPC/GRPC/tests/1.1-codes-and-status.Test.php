<?php
/*
 * --------------------------------------------------------------------------
 * Bootgly PHP Framework
 * Developed by Rodrigo Vieira (@rodrigoslayertech)
 * Copyright (c) 2023-present Bootgly and contributors
 * Licensed under MIT
 * --------------------------------------------------------------------------
 */

namespace Bootgly\API\RPC\GRPC\Tests;


use function assert;
use function chr;
use function count;
use function sprintf;
use function strlen;
use function strspn;
use RuntimeException;

use Bootgly\ACI\Tests\Suite\Test;
use Bootgly\API\RPC\GRPC\Codes;
use Bootgly\API\RPC\GRPC\Metadata;
use Bootgly\API\RPC\GRPC\Status;


return new Test(
   description: 'gRPC status Codes (0-16, strict parse, HTTP fallback) and Status percent-encoding, export & import',
   test: function () {
      // # All 17 canonical gRPC status codes (0..16)
      $expectedCodes = [
         0 => Codes::Ok,
         1 => Codes::Cancelled,
         2 => Codes::Unknown,
         3 => Codes::InvalidArgument,
         4 => Codes::DeadlineExceeded,
         5 => Codes::NotFound,
         6 => Codes::AlreadyExists,
         7 => Codes::PermissionDenied,
         8 => Codes::ResourceExhausted,
         9 => Codes::FailedPrecondition,
         10 => Codes::Aborted,
         11 => Codes::OutOfRange,
         12 => Codes::Unimplemented,
         13 => Codes::Internal,
         14 => Codes::Unavailable,
         15 => Codes::DataLoss,
         16 => Codes::Unauthenticated,
      ];
      $codesOk = count(Codes::cases()) === 17;
      foreach ($expectedCodes as $value => $Case) {
         if ($Case->value !== $value || Codes::parse((string) $value) !== $Case) {
            $codesOk = false;
            break;
         }
      }
      yield assert(
         assertion: $codesOk === true,
         description: 'All 17 canonical gRPC Codes (0..16) exist and parse strictly from ASCII digits'
      );

      // # Strict Codes::parse() rejections
      $invalidRaw = [
         '',
         ' ',
         ' 0',
         '0 ',
         '00',
         '01',
         '+0',
         '+1',
         '-0',
         '-1',
         '17',
         '999',
         'Ok',
         '0x0',
         "0\x00",
         "0\n",
      ];
      $parseRejectOk = true;
      foreach ($invalidRaw as $bad) {
         if (Codes::parse($bad) !== null) {
            $parseRejectOk = false;
            break;
         }
      }
      yield assert(
         assertion: $parseRejectOk === true,
         description: 'Codes::parse() rejects whitespace, signs, leading zeros, out-of-range and junk'
      );

      // # Official HTTP-to-gRPC fallback mapping table
      $httpMap = [
         200 => Codes::Unknown,
         201 => Codes::Unknown,
         301 => Codes::Unknown,
         400 => Codes::Internal,
         401 => Codes::Unauthenticated,
         403 => Codes::PermissionDenied,
         404 => Codes::Unimplemented,
         405 => Codes::Unknown,
         413 => Codes::Unknown,
         415 => Codes::Unknown,
         429 => Codes::Unavailable,
         500 => Codes::Unknown,
         501 => Codes::Unknown,
         502 => Codes::Unavailable,
         503 => Codes::Unavailable,
         504 => Codes::Unavailable,
      ];
      $mapOk = true;
      foreach ($httpMap as $http => $Expected) {
         if (Codes::map($http) !== $Expected) {
            $mapOk = false;
            break;
         }
      }
      yield assert(
         assertion: $mapOk === true,
         description: 'Codes::map() matches the official gRPC HTTP-to-gRPC fallback table'
      );

      // # Status exception contract
      $Cause = new RuntimeException('disk failure');
      $Trailers = new Metadata;
      $Trailers->add('x-trace', 'abc-123');
      $Status = new Status(Codes::Internal, 'storage error', $Trailers, $Cause);
      $DefaultStatus = new Status;
      yield assert(
         assertion: $Status instanceof RuntimeException
            && $Status->Code === Codes::Internal
            && $Status->detail === 'storage error'
            && $Status->getCode() === 13
            && $Status->getMessage() === 'storage error'
            && $Status->getPrevious() === $Cause
            && $Status->Trailers->get('x-trace') === 'abc-123'
            && $DefaultStatus->Code === Codes::Ok
            && $DefaultStatus->detail === ''
            && $DefaultStatus->getMessage() === 'Ok'
            && $DefaultStatus->Trailers->empty === true,
         description: 'Status extends RuntimeException and exposes Code, detail, Trailers and cause'
      );

      // # grpc-message percent-encoding (printable ASCII except %; outer spaces -> %20 for RFC 9113 §8.2.1)
      $safeNoOuterSpace = '!"#$&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
      $utf8Msg = "Olá 🚀 café 100%\r\n\t\x00\x1F\x7F日本語";
      $encodedUtf8 = Status::encode($utf8Msg);
      yield assert(
         assertion: Status::encode('') === ''
            && Status::encode($safeNoOuterSpace) === $safeNoOuterSpace
            && Status::encode('hello world') === 'hello world'
            && Status::encode(' ') === '%20'
            && Status::encode('  ') === '%20%20'
            && Status::encode('   ') === '%20 %20'
            && Status::encode(' a') === '%20a'
            && Status::encode('a ') === 'a%20'
            && Status::encode(' a b ') === '%20a b%20'
            && Status::encode(" \n") === '%20%0A'
            && Status::encode("\n ") === '%0A%20'
            && Status::encode('100% ok') === '100%25 ok'
            && Status::encode("a\rb\nc\x00\x7F") === 'a%0Db%0Ac%00%7F'
            && Status::encode('café') === 'caf%C3%A9'
            && Status::decode($encodedUtf8) === $utf8Msg,
         description: 'Status::encode()/decode() encode outer spaces as %20, preserve inner spaces, and handle %/controls/UTF-8'
      );

      // # Exhaustive 256-byte parity (0x00..0xFF), RFC 9113 no-outer-OWS invariant on export(), and + preservation
      $printableAscii = ' !"#$%&\'()*+,-./0123456789:;<=>?@ABCDEFGHIJKLMNOPQRSTUVWXYZ[\\]^_`abcdefghijklmnopqrstuvwxyz{|}~';
      $allBytesOk = true;
      for ($b = 0; $b < 256; $b++) {
         $ch = chr($b);
         $enc = Status::encode($ch);
         $exportedMsg = (new Status(Codes::Internal, $ch))->export()['grpc-message'] ?? '';
         if (
            $exportedMsg !== $enc
            || Status::decode($enc) !== $ch
            || Status::decode(sprintf('%%%02x', $b)) !== $ch
            || $enc === ''
            || $enc[0] === ' '
            || $enc[0] === "\t"
            || $enc[strlen($enc) - 1] === ' '
            || $enc[strlen($enc) - 1] === "\t"
            || strspn($enc, $printableAscii) !== strlen($enc)
         ) {
            $allBytesOk = false;
            break;
         }
      }
      yield assert(
         assertion: $allBytesOk === true
            && Status::encode('a+b') === 'a+b'
            && Status::decode('a+b%20c+d') === 'a+b c+d',
         description: 'Status::encode()/decode() satisfy 256-byte round-trip, RFC 9113 no-outer-OWS and literal + parity'
      );

      // # Status::decode() case-insensitivity and malformed-% resilience
      yield assert(
         assertion: Status::decode('') === ''
            && Status::decode('plain message') === 'plain message'
            && Status::decode('caf%c3%a9%20%2f%2F') === 'café //'
            && Status::decode('%') === '%'
            && Status::decode('%2') === '%2'
            && Status::decode('%ZZ') === '%ZZ'
            && Status::decode('%2G%G2') === '%2G%G2'
            && Status::decode('100% done%') === '100% done%'
            && Status::decode('%%20') === '% ',
         description: 'Status::decode() decodes lowercase hex and preserves truncated or malformed % safely'
      );

      // # Status::export() fast path, detail encoding, trailers, and reserved-header anti-spoofing
      $Ok = new Status;
      $NotFound = new Status(
         Codes::NotFound,
         ' user 100% missing ',
         (new Metadata)->add('x-region', 'sa-east-1')->add('detail-bin', "\x01\x02\x03"),
      );
      $SpoofedMeta = Metadata::import([
         'grpc-status' => '13',
         'grpc-message' => 'spoofed',
         'x-safe' => 'yes',
      ], reserved: true);
      $Protected = new Status(Codes::Ok, '', $SpoofedMeta);

      yield assert(
         assertion: $Ok->export() === ['grpc-status' => '0']
            && $NotFound->export() === [
               'grpc-status' => '5',
               'grpc-message' => '%20user 100%25 missing%20',
               'x-region' => 'sa-east-1',
               'detail-bin' => 'AQID',
            ]
            && $Protected->export() === [
               'grpc-status' => '0',
               'x-safe' => 'yes',
            ],
         description: 'Status::export() returns fast OK trailers, encodes detail/metadata safely, and blocks trailer spoofing'
      );

      // # Status::import() full wire parsing, mixed-case proxy HTTP fallback and multi-value grpc-message
      $Imported = Status::import([
         ':status' => '200',
         'GRPC-Status' => '7',
         'Grpc-Message' => ['denied%20%C3%A9', 'retry%20later'],
         'grpc-status-details-bin' => 'CAc',
         'X-Req' => 'req-9',
      ]);
      $Proxy502 = Status::import([
         'Content-Type' => 'text/html',
         'X-Bad/Proxy' => "bad\nheader",
         'X-Invalid-Utf8' => 'café',
         'X-Proxy-Id' => 'edge-1',
      ], httpStatus: 502);
      $Fallback200 = Status::import([], httpStatus: 200);
      $BadCode = Status::import(['grpc-status' => '99']);
      $DupCode = Status::import(['grpc-status' => ['0', '13']]);

      yield assert(
         assertion: $Imported->Code === Codes::PermissionDenied
            && $Imported->detail === 'denied é, retry later'
            && $Imported->Trailers->get('x-req') === 'req-9'
            && $Imported->Trailers->get('grpc-status-details-bin') === "\x08\x07"
            && $Proxy502->Code === Codes::Unavailable
            && $Proxy502->Trailers->get('content-type') === 'text/html'
            && $Proxy502->Trailers->get('x-proxy-id') === 'edge-1'
            && $Fallback200->Code === Codes::Unknown
            && $BadCode->Code === Codes::Unknown
            && $BadCode->detail !== ''
            && $DupCode->Code === Codes::Unknown,
         description: 'Status::import() normalizes mixed-case headers, joins multi-value grpc-message, and tolerates proxy headers on HTTP fallback'
      );
   }
);
